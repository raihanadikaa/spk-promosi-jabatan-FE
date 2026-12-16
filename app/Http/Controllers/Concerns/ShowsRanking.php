<?php

namespace App\Http\Controllers\Concerns;

use App\Queries\PromotionData;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Halaman ranking, detail kandidat, dan unduhan CSV yang dipakai bersama HRD, atasan, dan direktur.
 */
trait ShowsRanking
{
    protected function noPeriodView(): View
    {
        return view('shared.no-period');
    }

    /**
     * FR-PRD-07: periode yang dilihat. Bawaannya periode berjalan; ?periode={id} membuka ranking periode lain
     * (berjalan atau sudah ditutup; periode draft belum punya ranking).
     */
    protected function selectedPeriod(): ?array
    {
        $id = request()->integer('periode');
        $period = $id ? (PromotionData::periods()[$id] ?? null) : null;

        return $period && $period['status'] !== \App\Models\AssessmentPeriod::DRAFT ? $period : PromotionData::currentPeriod();
    }

    /** Parameter periode yang dibawa ke tautan lain (kosong bila yang dilihat periode berjalan). */
    protected function periodQuery(array $period): array
    {
        return $period['id'] === PromotionData::currentPeriod()['id'] ? [] : ['periode' => $period['id']];
    }

    /** Pilihan periode untuk pemilih: semua periode yang sudah dimulai, terbaru dulu. */
    protected function periodOptions(): array
    {
        return collect(PromotionData::periods())->reject(fn ($p) => $p['status'] === \App\Models\AssessmentPeriod::DRAFT)
            ->map(fn ($p) => $p['name'])->all();
    }

    /** Validasi parameter pencarian/filter ranking dari query string. */
    protected function rankingFilters(Request $request): array
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:recommended,pending,approved,rejected,not_recommended'],
        ]);

        return ['q' => $v['q'] ?? null, 'department_id' => isset($v['department']) ? (int) $v['department'] : null, 'status' => $v['status'] ?? null];
    }

    protected function rankingView(Request $request, ?string $detailRoute, string $scope, ?array $employeeIds = null, ?string $exportRoute = null): View
    {
        $period = $this->selectedPeriod();
        if (! $period) {
            return $this->noPeriodView();
        }

        $filters = $this->rankingFilters($request);
        if ($employeeIds !== null) {
            $filters['employee_ids'] = $employeeIds;
        }

        return view('shared.ranking', [
            'ranking' => PromotionData::rankingPage($period, $filters),
            'hasAny' => PromotionData::rankingCount($period) > 0,
            // Statistik seluruh karyawan; tidak ditampilkan di ranking tim atasan (hanya bawahannya).
            'stats' => $scope === 'team' ? null : PromotionData::rankingStats($period),
            'filters' => $filters,
            'departments' => PromotionData::departments(),
            'period' => $period,
            'detailRoute' => $detailRoute,
            'exportRoute' => $exportRoute,
            'scope' => $scope,
            // Peringatan "ranking usang" hanya relevan untuk periode yang masih berjalan.
            'stale' => PromotionData::isOpen($period) ? PromotionData::staleReasons($period) : [],
            'periodQuery' => $this->periodQuery($period),
            'periodOptions' => $this->periodOptions(),
        ]);
    }

    protected function candidateView(int $employeeId, array $back, bool $canDecide): View
    {
        $period = $this->selectedPeriod() ?? abort(404);
        $row = PromotionData::rankingRow($period, $employeeId) ?? abort(404);
        if ($query = $this->periodQuery($period)) {
            $back['url'] .= (str_contains($back['url'], '?') ? '&' : '?') . http_build_query($query);
        }

        return view('shared.candidate', [
            'row' => $row,
            'criteria' => PromotionData::criteria($period['id']),
            'period' => $period,
            'total' => PromotionData::rankingCount($period),
            'bounds' => PromotionData::bounds($period),
            'back' => $back,
            'canDecide' => $canDecide && $row['approval_status'] === 'pending' && PromotionData::isOpen($period),
            'history' => PromotionData::scoreHistory($employeeId),
        ]);
    }

    /** Laporan ranking lengkap siap cetak (disimpan sebagai PDF lewat dialog cetak browser). */
    protected function reportView(string $backRoute): View
    {
        $period = $this->selectedPeriod() ?? abort(404);
        // Cakupan cetak: semua peserta (bawaan) atau hanya kandidat yang direkomendasikan —
        // dengan ribuan karyawan, laporan "semua" bisa ratusan halaman.
        $scope = request()->query('cakupan') === 'rekomendasi' ? 'rekomendasi' : 'semua';

        return view('shared.report', [
            'period' => $period,
            'criteria' => PromotionData::criteria($period['id']),
            'rows' => PromotionData::ranking($period, $scope === 'rekomendasi' ? ['status' => 'recommended'] : []),
            'total' => PromotionData::rankingCount($period),
            'scope' => $scope,
            'back' => route($backRoute, $this->periodQuery($period)),
            'periodQuery' => $this->periodQuery($period),
        ]);
    }

    /** CSV seluruh ranking; dibaca per 200 baris supaya memori tetap kecil walau datanya banyak. */
    protected function exportCsv(): StreamedResponse
    {
        $period = $this->selectedPeriod() ?? abort(404);
        $criteria = PromotionData::criteria($period['id']);
        $filename = 'ranking-' . str($period['name'])->slug() . '.csv';
        $safe = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v; // cegah formula injection di Excel
        $labels = ['pending' => 'Menunggu keputusan', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'revision' => 'Review ulang HRD'];

        return response()->streamDownload(function () use ($period, $criteria, $safe, $labels) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM supaya Excel membaca UTF-8
            fputcsv($out, array_merge(
                ['Peringkat', 'Nama', 'NIK', 'Departemen', 'Jabatan'],
                array_map(fn ($c) => $c['name'] . ' (kontribusi)', $criteria),
                ['Skor akhir', 'Status rekomendasi'],
            ), ';');

            PromotionData::rankingQuery($period)->chunk(200, function ($results) use ($out, $period, $criteria, $safe, $labels) {
                foreach (PromotionData::rankingRows($results, $period) as $row) {
                    fputcsv($out, array_map($safe, array_merge(
                        [$row['rank'], $row['name'], $row['nik'], $row['department'], $row['position']],
                        array_map(fn ($c) => number_format($row['contributions'][$c['code']] ?? 0, 4, ',', ''), $criteria),
                        [number_format($row['score'], 4, ',', ''), $labels[$row['approval_status']] ?? 'Tidak direkomendasikan'],
                    )), ';');
                }
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
