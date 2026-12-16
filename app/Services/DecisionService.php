<?php

namespace App\Services;

use App\Models\RankingResult;
use App\Models\User;
use App\Notifications\DecisionMade;
use App\Notifications\RevisionRequested;
use App\Queries\PromotionData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Direktur menyetujui, menolak, atau meminta review ulang rekomendasi promosi.
 */
class DecisionService
{
    public const APPROVE = 'approve';
    public const REJECT = 'reject';
    public const REVISION = 'revision';

    public function decide(User $director, RankingResult $result, string $decision, ?string $note): void
    {
        $status = match ($decision) {
            self::APPROVE => RankingResult::APPROVED,
            self::REJECT => RankingResult::REJECTED,
            self::REVISION => RankingResult::REVISION,
            default => throw ValidationException::withMessages(['decision' => __('Keputusan tidak dikenal.')]),
        };

        if ($decision === self::REJECT && blank($note)) {
            throw ValidationException::withMessages(['note' => __('Tulis alasan penolakan supaya HRD dan karyawan bisa menindaklanjuti.')]);
        }
        if ($decision === self::REVISION && blank($note)) {
            throw ValidationException::withMessages(['note' => __('Tulis apa yang perlu ditinjau ulang oleh HRD.')]);
        }

        $result = DB::transaction(function () use ($director, $result, $status, $note) {
            $result = RankingResult::whereKey($result->id)->with('period')->lockForUpdate()->firstOrFail();

            if (! $result->period->isOngoing()) {
                throw ValidationException::withMessages(['note' => __('Periode sudah ditutup; keputusan tidak bisa diubah.')]);
            }
            if (PromotionData::freshStaleReasons($result->period)) {
                throw ValidationException::withMessages(['note' => __('Ranking belum sesuai data terbaru. Tunggu HRD menghitung ulang sebelum memutuskan.')]);
            }
            if (! $result->is_recommended) {
                throw ValidationException::withMessages(['note' => __('Karyawan ini tidak termasuk rekomendasi promosi pada ranking terbaru.')]);
            }
            if ($result->approval_status !== RankingResult::PENDING) {
                throw ValidationException::withMessages(['note' => $result->approval_status === RankingResult::REVISION
                    ? __('Rekomendasi ini sedang ditinjau ulang HRD. Tunggu ranking dihitung ulang.')
                    : __('Rekomendasi ini sudah diputuskan.')]);
            }

            $result->update([
                'approval_status' => $status,
                'approval_note' => $note,
                'approved_by' => $director->id,
                'approved_at' => now(),
            ]);

            return $result;
        });

        $hrd = User::with('role')->where('is_active', true)->whereHas('role', fn ($r) => $r->where('role_name', 'hrd'))->get();
        $result->load('employee:id,name,supervisor_id', 'employee.supervisor.role');
        if ($status === RankingResult::REVISION) {
            Notification::send($hrd, new RevisionRequested($result, $director->name));

            return;
        }

        // FR-APR-07: hasil keputusan dikirim ke HRD dan atasan langsung kandidat (bila akunnya aktif).
        $supervisor = $result->employee->supervisor;
        $recipients = $supervisor?->is_active ? $hrd->push($supervisor)->unique('id') : $hrd;
        Notification::send($recipients, new DecisionMade($result, $director->name));
    }
}
