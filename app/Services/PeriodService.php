<?php

namespace App\Services;

use App\Models\AssessmentPeriod;
use App\Models\CriteriaWeight;
use App\Models\Criterion;
use App\Models\RankingResult;
use App\Queries\PromotionData;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Siklus periode: draft → berlangsung → ditutup. Hanya satu periode yang boleh berlangsung.
 */
class PeriodService
{
    private function assertNoOverlap(array $data, ?int $ignoreId = null): void
    {
        $overlap = AssessmentPeriod::where('start_date', '<=', $data['end_date'])
            ->where('end_date', '>=', $data['start_date'])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['start_date' => __('Rentang tanggal bertumpuk dengan periode lain.')]);
        }
    }

    /** Hanya periode draft yang boleh diubah: setelah dimulai, tanggal sudah jadi acuan masa kerja & batas penilaian. */
    public function update(AssessmentPeriod $period, array $data): AssessmentPeriod
    {
        if ($period->status !== AssessmentPeriod::DRAFT) {
            throw ValidationException::withMessages(['period' => __('Hanya periode berstatus draft yang bisa diubah.')]);
        }
        $this->assertNoOverlap($data, $period->id);
        $period->update($data);

        return $period;
    }

    /** Hapus periode draft yang belum punya penilaian (bobotnya ikut terhapus lewat cascade). */
    public function delete(AssessmentPeriod $period): void
    {
        DB::transaction(function () use ($period) {
            $period = AssessmentPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            if ($period->status !== AssessmentPeriod::DRAFT) {
                throw ValidationException::withMessages(['period' => __('Periode yang sudah dimulai atau ditutup tidak bisa dihapus.')]);
            }
            if ($period->assessments()->exists()) {
                throw ValidationException::withMessages(['period' => __('Periode ini sudah punya penilaian, jadi tidak bisa dihapus.')]);
            }
            $period->delete();
        });
    }

    public function create(array $data): AssessmentPeriod
    {
        $this->assertNoOverlap($data);

        return DB::transaction(function () use ($data) {
            $source = AssessmentPeriod::orderByDesc('start_date')->first();

            $period = AssessmentPeriod::create([
                'period_name' => $data['period_name'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'assessment_deadline' => $data['assessment_deadline'],
                'status' => AssessmentPeriod::DRAFT,
            ]);

            // Bobot disalin dari periode terakhir; jika belum ada, dibagi rata lalu sisa ke kriteria pertama.
            $previous = $source ? $source->weights()->pluck('weight_value', 'criteria_id') : collect();
            $criteria = Criterion::orderBy('sort_order')->get(['id', 'attribute_type'])->values();
            $even = intdiv(100, max(1, $criteria->count()));
            foreach ($criteria as $i => $c) {
                CriteriaWeight::create([
                    'period_id' => $period->id,
                    'criteria_id' => $c->id,
                    'weight_value' => $previous[$c->id] ?? ($even + ($i === 0 ? 100 - $even * $criteria->count() : 0)),
                    'attribute_type' => $c->attribute_type, // jenis bawaan terkini
                ]);
            }

            return $period;
        });
    }

    public function activate(AssessmentPeriod $period): void
    {
        DB::transaction(function () use ($period) {
            // Dibaca ulang dengan kunci: dua klik "Mulai" bersamaan tidak boleh sama-sama lolos.
            $period = AssessmentPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            if ($period->status !== AssessmentPeriod::DRAFT) {
                throw ValidationException::withMessages(['period' => __('Hanya periode berstatus draft yang bisa dimulai.')]);
            }
            if (AssessmentPeriod::ongoing()->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['period' => __('Masih ada periode yang berlangsung. Tutup periode itu dulu.')]);
            }
            // FR-PRD-04 / BR-03: periode hanya bisa dimulai bila setiap kriteria punya bobot dan totalnya tepat 100%
            // (mis. setelah kriteria ditambah/dihapus, bobot periode draft perlu diatur ulang dulu).
            $weights = $period->weights()->pluck('weight_value', 'criteria_id');
            $total = (int) $weights->sum();
            if ($total !== 100 || $weights->count() !== Criterion::count()) {
                throw ValidationException::withMessages(['period' => __('Total bobot kriteria periode ini masih :total%. Atur bobot sampai tepat 100% sebelum periode dimulai.', ['total' => $total])]);
            }

            $period->update(['status' => AssessmentPeriod::ONGOING]);
        });
    }

    public function close(AssessmentPeriod $period): void
    {
        DB::transaction(function () use ($period) {
            $period = AssessmentPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();

            if (! $period->isOngoing()) {
                throw ValidationException::withMessages(['period' => __('Periode ini tidak sedang berlangsung.')]);
            }
            if (! $period->calculated_at) {
                throw ValidationException::withMessages(['period' => __('Ranking belum dihitung. Hitung ranking dulu sebelum menutup periode.')]);
            }
            if ($stale = PromotionData::freshStaleReasons($period)) {
                throw ValidationException::withMessages(['period' => __('Ranking belum sesuai data terbaru. Hitung ulang ranking dulu sebelum menutup periode.') . ' ' . implode(' ', $stale)]);
            }

            $undecided = RankingResult::where('period_id', $period->id)
                ->whereIn('approval_status', [RankingResult::PENDING, RankingResult::REVISION])
                ->count();
            if ($undecided > 0) {
                throw ValidationException::withMessages(['period' => __('Masih ada :undecided rekomendasi yang belum diputuskan direktur.', ['undecided' => $undecided])]);
            }

            $period->update(['status' => AssessmentPeriod::CLOSED]);
        });
    }
}
