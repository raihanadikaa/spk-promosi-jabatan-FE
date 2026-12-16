<?php

namespace App\Notifications;

use App\Models\RankingResult;
use Illuminate\Notifications\Notification;

/** FR-APR-07: Direktur menyetujui/menolak rekomendasi → HRD dan atasan langsung kandidat diberi tahu. */
class DecisionMade extends Notification
{
    public function __construct(private RankingResult $result, private string $director) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $approved = $this->result->approval_status === RankingResult::APPROVED;
        $title = $approved ? 'Promosi disetujui' : 'Promosi ditolak';
        $body = $approved ? ':director menyetujui promosi :employee.' : ':director menolak promosi :employee: :note';
        $params = ['director' => $this->director, 'employee' => $this->result->employee->name, 'note' => (string) $this->result->approval_note];

        return [
            'title' => $title,
            'body' => strtr($body, [':director' => $params['director'], ':employee' => $params['employee'], ':note' => $params['note']]),
            'i18n' => ['title' => $title, 'body' => $body, 'params' => $params],
            // HRD membuka detail kandidat; atasan membuka halaman ranking bawahannya.
            'url' => $notifiable->roleName() === 'hrd'
                ? route('hrd.ranking.show', $this->result->employee_id, false)
                : route('manager.ranking', [], false),
        ];
    }
}
