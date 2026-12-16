<?php

namespace App\Queries;

use App\Models\Assessment;
use App\Models\AssessmentDetail;
use App\Models\AssessmentPeriod;
use App\Models\CriteriaWeight;
use App\Models\Criterion;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use App\Models\RankingResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lapisan baca untuk view: mengubah data Eloquent menjadi array siap tampil.
 *
 * - Daftar besar (karyawan, ranking) difilter dan dipaginasi di database, bukan di PHP.
 * - Relasi di-eager-load; tidak ada query per baris (anti N+1).
 * - Data referensi (kriteria, periode) di-memo per request karena dipanggil berulang oleh komponen.
 * - Bentuk array dijaga stabil supaya tampilan bisa diganti tanpa menyentuh query.
 */
class PromotionData
{
    /** Jumlah kandidat teratas yang direkomendasikan untuk promosi. */
    /** Bawaan jumlah peringkat teratas yang direkomendasikan; nilai efektif dari config('app.recommended_count'). */
    public const RECOMMENDED_COUNT = 3;

    /** Jumlah peringkat teratas yang direkomendasikan (diatur lewat TALENTRANK_RECOMMENDED_COUNT di .env). */
    public static function recommendedCount(): int
    {
        return max(1, (int) config('app.recommended_count', self::RECOMMENDED_COUNT));
    }

    public const PER_PAGE = 15;

    private static array $memo = [];

    public static function flush(): void
    {
        self::$memo = [];
    }

    private static function memo(string $key, callable $fn): mixed
    {
        return array_key_exists($key, self::$memo) ? self::$memo[$key] : (self::$memo[$key] = $fn());
    }

    /** Escape karakter wildcard LIKE supaya input "%" atau "_" dicari apa adanya. */
    private static function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }

    /* ================= Referensi ================= */

    public static function roleLabels(): array
    {
        return [
            'admin' => 'Admin',
            'hrd' => 'HRD',
            'manager' => 'Atasan',
            'direktur' => 'Direktur',
            'karyawan' => 'Karyawan',
        ];
    }

    /** @return array<int, string> [id => nama] */
    public static function departments(): array
    {
        return self::memo('departments', fn () => Department::orderBy('department_name')->pluck('department_name', 'id')->all());
    }

    public static function positions(): array
    {
        return self::memo('positions', fn () => Position::orderBy('level')->get(['id', 'position_name', 'level'])
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->position_name, 'level' => $p->level])->all());
    }

    /** @return Collection<int, Criterion> */
    private static function criteriaModels(): Collection
    {
        return self::memo('criteria.models', fn () => Criterion::orderBy('sort_order')->get());
    }

    /** @return array<int, string> [id => kode] */
    private static function criteriaCodes(): array
    {
        return self::criteriaModels()->pluck('code', 'id')->all();
    }

    /** Peta kode kriteria → nama, untuk label bar skor. */
    public static function criteriaNames(): array
    {
        return self::criteriaModels()->pluck('criteria_name', 'code')->all();
    }

    /**
     * Kriteria + bobot periode (tanpa periode: bobot 0).
     *
     * @return list<array{id:int, code:string, name:string, weight:int, type:string, input:string, unit:string, min:?int, max:?int, help:string}>
     */
    public static function criteria(?int $periodId = null): array
    {
        $periodId ??= self::currentPeriodModel()?->id;

        return self::memo("criteria.$periodId", function () use ($periodId) {
            $rows = $periodId ? CriteriaWeight::where('period_id', $periodId)->get(['criteria_id', 'weight_value', 'attribute_type'])->keyBy('criteria_id') : collect();

            return self::criteriaModels()->map(fn (Criterion $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->criteria_name,
                'weight' => (int) ($rows[$c->id]->weight_value ?? 0),
                // Jenis per periode; kriteria tanpa baris bobot memakai jenis bawaannya.
                'type' => $rows[$c->id]->attribute_type ?? $c->attribute_type,
                'input' => $c->input_type,
                'unit' => $c->unit,
                'min' => $c->min_value,
                'max' => $c->max_value,
                'help' => $c->description,
            ])->all();
        });
    }

    public static function weightTotal(?int $periodId = null): int
    {
        return array_sum(array_column(self::criteria($periodId), 'weight'));
    }

    /* ================= Periode ================= */

    public static function periodArray(AssessmentPeriod $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->period_name,
            'start' => $p->start_date->toDateString(),
            'end' => $p->end_date->toDateString(),
            'deadline' => $p->assessment_deadline->toDateString(),
            'status' => $p->status,
            'calculated_at' => $p->calculated_at?->format('Y-m-d H:i'),
            'calculated_at_raw' => $p->calculated_at?->toDateTimeString(),
        ];
    }

    public static function currentPeriodModel(): ?AssessmentPeriod
    {
        return self::memo('current.model', fn () => AssessmentPeriod::current());
    }

    /** Periode berjalan sebagai array, atau null jika belum ada periode sama sekali. */
    public static function currentPeriod(): ?array
    {
        $p = self::currentPeriodModel();

        return $p ? self::periodArray($p) : null;
    }

    /**
     * Periode yang bobotnya sedang diatur HRD: yang berlangsung, atau draft terbaru
     * (supaya bobot bisa disiapkan sebelum periode dimulai), atau periode terakhir.
     */
    public static function weightsPeriodModel(): ?AssessmentPeriod
    {
        return self::memo('weights.model', fn () => AssessmentPeriod::ongoing()->first()
            ?? AssessmentPeriod::where('status', AssessmentPeriod::DRAFT)->orderByDesc('start_date')->first()
            ?? self::currentPeriodModel());
    }

    public static function periods(): array
    {
        return self::memo('periods', fn () => AssessmentPeriod::orderByDesc('start_date')->get()
            ->map(fn ($p) => self::periodArray($p))->keyBy('id')->all());
    }

    public static function isOpen(?array $period = null): bool
    {
        return (($period ?? self::currentPeriod())['status'] ?? null) === AssessmentPeriod::ONGOING;
    }

    private static function previousPeriodId(array $period): ?int
    {
        return self::memo("previous.{$period['id']}", fn () => AssessmentPeriod::query()
            ->where('start_date', '<', $period['start'])
            ->where('status', '!=', AssessmentPeriod::DRAFT)
            ->orderByDesc('start_date')
            ->value('id'));
    }

    /* ================= Karyawan & penilaian ================= */

    /**
     * Query karyawan + status penilaian di satu periode.
     *
     * @param  array{q?:?string, department_id?:?int, status?:?string, supervisor_id?:?int, with_inactive?:bool}  $filters
     */
    public static function employeeQuery(?array $period, array $filters = []): Builder
    {
        $periodId = $period['id'] ?? 0;

        return Employee::query()
            ->when(empty($filters['with_inactive']), fn ($q) => $q->where('is_active', true))
            ->when($filters['supervisor_id'] ?? null, fn ($q, $id) => $q->where('supervisor_id', $id))
            ->when($filters['department_id'] ?? null, fn ($q, $id) => $q->where('department_id', $id))
            ->when(filled($filters['q'] ?? null), fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', self::like($filters['q']))
                ->orWhere('nik', 'like', self::like($filters['q']))))
            ->when($filters['status'] ?? null, fn ($q, $status) => match ($status) {
                'pending' => $q->whereDoesntHave('assessments', fn ($a) => $a->where('period_id', $periodId)),
                // belum selesai = belum dinilai atau masih draft
                'unfinished' => $q->whereDoesntHave('assessments', fn ($a) => $a->where('period_id', $periodId)->where('status', Assessment::SUBMITTED)),
                default => $q->whereHas('assessments', fn ($a) => $a->where('period_id', $periodId)->where('status', $status)),
            })
            ->with([
                'department:id,department_name',
                'position:id,position_name,level',
                'supervisor:id,name,is_active,role_id',
                'assessments' => fn ($q) => $q->where('period_id', $periodId)->with('details:id,assessment_id,criteria_id,raw_score'),
            ])
            ->orderBy('name')
            ->orderBy('id');
    }

    public static function employeeArray(Employee $e, ?array $period): array
    {
        $codes = self::criteriaCodes();
        $end = $period ? CarbonImmutable::parse($period['end']) : now()->toImmutable();
        $a = $e->assessments->first();
        $raw = $a ? $a->details->mapWithKeys(fn ($d) => [$codes[$d->criteria_id] => $d->raw_score])->sortKeys()->all() : null;

        return [
            'id' => $e->id,
            'name' => $e->name,
            'nik' => $e->nik,
            'department' => $e->department->department_name,
            'department_id' => $e->department_id,
            'position' => $e->position->position_name,
            'position_id' => $e->position_id,
            'level' => $e->position->level,
            'join_date' => $e->join_date->toDateString(),
            'tenure' => $e->tenureAt($end),
            'assessor' => match (true) {
                ! $e->supervisor => __('Belum ditentukan'),
                ! self::isValidSupervisor($e->supervisor) => $e->supervisor->name . ' (tidak aktif sebagai atasan)',
                default => $e->supervisor->name,
            },
            'supervisor_id' => $e->supervisor_id,
            // false = belum ada atasan, atau atasannya nonaktif / bukan role atasan lagi: tidak ada yang bisa menilai.
            'supervisor_valid' => $e->supervisor !== null && self::isValidSupervisor($e->supervisor),
            'user_id' => $e->user_id,
            'is_active' => $e->is_active,
            'assessment_id' => $a?->id,
            'status' => $a?->status ?? 'pending',
            'note' => $a?->notes,
            'updated_at' => $a?->updated_at?->format('Y-m-d H:i'),
            'submitted_at' => $a?->submitted_at?->format('Y-m-d H:i'),
            'raw' => $raw,
        ];
    }

    private static function isValidSupervisor(\App\Models\User $user): bool
    {
        $managerRole = self::memo('role.manager', fn () => \App\Models\Role::where('role_name', 'manager')->value('id'));

        return (bool) $user->is_active && (int) $user->role_id === (int) $managerRole;
    }

    /** Semua karyawan yang cocok (tanpa paginasi) — untuk daftar kecil seperti tim satu atasan. */
    public static function employees(?array $period = null, array $filters = []): array
    {
        $period ??= self::currentPeriod();

        return self::memo('employees.' . ($period['id'] ?? 0) . '.' . md5(serialize($filters)), fn () => self::employeeQuery($period, $filters)->get()
            ->mapWithKeys(fn ($e) => [$e->id => self::employeeArray($e, $period)])->all());
    }

    public static function employeesPage(?array $period, array $filters = [], int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        return self::employeeQuery($period, $filters)
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn ($e) => self::employeeArray($e, $period));
    }

    public static function subordinatesOf(\App\Models\User $user): array
    {
        return self::employees(null, ['supervisor_id' => $user->id]);
    }

    /**
     * Jumlah karyawan aktif per status penilaian di satu periode.
     *
     * @return array{total:int, submitted:int, draft:int, pending:int}
     */
    public static function statusCounts(?array $period, ?int $supervisorId = null): array
    {
        $periodId = $period['id'] ?? 0;

        return self::memo("counts.$periodId.$supervisorId", function () use ($periodId, $supervisorId) {
            $active = Employee::where('is_active', true)->when($supervisorId, fn ($q) => $q->where('supervisor_id', $supervisorId));
            $total = (clone $active)->count();
            $byStatus = Assessment::where('period_id', $periodId)
                ->whereIn('employee_id', (clone $active)->select('id'))
                ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

            $submitted = (int) ($byStatus['submitted'] ?? 0);
            $draft = (int) ($byStatus['draft'] ?? 0);

            return ['total' => $total, 'submitted' => $submitted, 'draft' => $draft, 'pending' => max(0, $total - $submitted - $draft)];
        });
    }

    /** Progres penilaian per departemen (diagregasi di database). */
    public static function departmentProgress(?array $period): array
    {
        $periodId = $period['id'] ?? 0;

        return Employee::query()
            ->where('employees.is_active', true)
            ->join('departments', 'departments.id', '=', 'employees.department_id')
            ->leftJoin('assessments', fn ($j) => $j->on('assessments.employee_id', '=', 'employees.id')->where('assessments.period_id', $periodId))
            ->groupBy('departments.id', 'departments.department_name')
            ->orderBy('departments.department_name')
            ->selectRaw("departments.department_name as department, count(*) as total,
                sum(case when assessments.status = 'submitted' then 1 else 0 end) as submitted,
                sum(case when assessments.status = 'draft' then 1 else 0 end) as draft")
            ->get()
            ->map(fn ($r) => ['department' => $r->department, 'total' => (int) $r->total, 'submitted' => (int) $r->submitted, 'draft' => (int) $r->draft])
            ->all();
    }

    /* ================= Ranking ================= */

    /**
     * @param  array{q?:?string, department_id?:?int, status?:?string, employee_ids?:array}  $filters
     *   status: recommended | pending | approved | rejected | not_recommended
     */
    public static function rankingQuery(array $period, array $filters = []): Builder
    {
        return RankingResult::query()
            ->where('period_id', $period['id'])
            ->when(isset($filters['employee_ids']), fn ($q) => $q->whereIn('employee_id', $filters['employee_ids']))
            ->when(filled($filters['q'] ?? null) || ($filters['department_id'] ?? null), fn ($q) => $q->whereHas('employee', fn ($e) => $e
                ->when(filled($filters['q'] ?? null), fn ($w) => $w->where(fn ($x) => $x
                    ->where('name', 'like', self::like($filters['q']))
                    ->orWhere('nik', 'like', self::like($filters['q']))))
                ->when($filters['department_id'] ?? null, fn ($w, $id) => $w->where('department_id', $id))))
            ->when($filters['status'] ?? null, fn ($q, $status) => match ($status) {
                'recommended' => $q->whereNotNull('approval_status'),
                'not_recommended' => $q->whereNull('approval_status'),
                default => $q->where('approval_status', $status),
            })
            ->orderBy('rank')
            ->orderBy('employee_id');
    }

    public static function rankingPage(array $period, array $filters = [], int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $page = self::rankingQuery($period, $filters)->paginate($perPage)->withQueryString();
        $rows = self::rankingRows($page->getCollection(), $period);

        return $page->setCollection(collect($rows));
    }

    /** Semua baris ranking yang cocok (untuk daftar kecil: dashboard, kandidat direkomendasikan). */
    public static function ranking(?array $period = null, array $filters = [], ?int $limit = null): array
    {
        $period ??= self::currentPeriod();
        if (! $period) {
            return [];
        }

        return self::memo("ranking.{$period['id']}." . md5(serialize($filters)) . ".$limit", fn () => self::rankingRows(
            self::rankingQuery($period, $filters)->when($limit, fn ($q) => $q->limit($limit))->get(),
            $period,
        ));
    }

    public static function rankingRow(?array $period, int $employeeId): ?array
    {
        if (! $period) {
            return null;
        }

        return self::ranking($period, ['employee_ids' => [$employeeId]])[$employeeId] ?? null;
    }

    /**
     * Jumlah kandidat per status keputusan.
     *
     * @return array{recommended:int, pending:int, approved:int, rejected:int, revision:int}
     */
    public static function approvalCounts(?array $period): array
    {
        $counts = $period
            ? RankingResult::where('period_id', $period['id'])->whereNotNull('approval_status')
                ->selectRaw('approval_status, count(*) as n')->groupBy('approval_status')->pluck('n', 'approval_status')
            : collect();

        return [
            'recommended' => (int) $counts->sum(),
            'pending' => (int) ($counts['pending'] ?? 0),
            'approved' => (int) ($counts['approved'] ?? 0),
            'rejected' => (int) ($counts['rejected'] ?? 0),
            'revision' => (int) ($counts['revision'] ?? 0),
        ];
    }

    /** Usulan jabatan promosi: jabatan dengan level terdekat di atas jabatan sekarang (null jika sudah tertinggi). */
    public static function nextPosition(int $level): ?string
    {
        $positions = self::memo('positions.by-level', fn () => Position::orderBy('level')->orderBy('position_name')->get(['position_name', 'level']));

        return $positions->first(fn ($p) => $p->level > $level)?->position_name;
    }

    public static function rankingCount(?array $period): int
    {
        return $period ? self::memo("ranking.count.{$period['id']}", fn () => RankingResult::where('period_id', $period['id'])->count()) : 0;
    }

    /**
     * FR-RNK-06: statistik ringkas ranking satu periode: jumlah kandidat, ambang rekomendasi (skor terendah
     * di antara yang direkomendasikan saat ranking dihitung), dan rata-rata skor akhir.
     *
     * @return array{count: int, threshold: ?float, average: ?float}
     */
    public static function rankingStats(array $period): array
    {
        return self::memo("ranking.stats.{$period['id']}", function () use ($period) {
            $row = RankingResult::where('period_id', $period['id'])
                ->selectRaw('COUNT(*) AS total, AVG(final_score) AS average, MIN(CASE WHEN is_recommended = 1 THEN final_score END) AS threshold')
                ->first();

            return [
                'count' => (int) $row->total,
                'threshold' => $row->threshold !== null ? (float) $row->threshold : null,
                'average' => $row->average !== null ? round((float) $row->average, 4) : null,
            ];
        });
    }

    /**
     * Ubah hasil ranking menjadi baris lengkap: identitas, nilai mentah, normalisasi, kontribusi, keputusan,
     * dan skor periode lalu. Jumlah query tetap (tidak tergantung jumlah baris).
     *
     * @param  Collection<int, RankingResult>  $results
     */
    public static function rankingRows(Collection $results, array $period): array
    {
        if ($results->isEmpty()) {
            return [];
        }

        $ids = $results->pluck('employee_id')->all();
        $codes = self::criteriaCodes();
        $end = CarbonImmutable::parse($period['end']);

        $employees = Employee::whereIn('id', $ids)
            ->with(['department:id,department_name', 'position:id,position_name,level', 'supervisor:id,name'])
            ->get()->keyBy('id');

        // Dibaca sebagai baris biasa (bukan model Eloquent): ribuan karyawan × 5 kriteria
        // = puluhan ribu model, dan membuatnya jauh lebih mahal daripada query-nya sendiri.
        $assessments = DB::table('assessments')
            ->where('period_id', $period['id'])
            ->whereIn('employee_id', $ids)
            ->get(['id', 'employee_id', 'submitted_at'])
            ->keyBy('employee_id');
        $detailsByAssessment = DB::table('assessment_details as d')
            ->leftJoin('normalized_scores as n', 'n.assessment_detail_id', '=', 'd.id')
            ->whereIn('d.assessment_id', $assessments->pluck('id'))
            ->orderBy('d.id')
            ->get(['d.assessment_id', 'd.criteria_id', 'd.raw_score', 'n.normalized_value', 'n.weighted_value'])
            ->groupBy('assessment_id');
        $tenureByDate = [];

        $approvers = \App\Models\User::whereIn('id', $results->pluck('approved_by')->filter()->unique())->pluck('name', 'id');

        $previousId = self::previousPeriodId($period);
        $previous = $previousId
            ? RankingResult::where('period_id', $previousId)->whereIn('employee_id', $ids)->pluck('final_score', 'employee_id')
            : collect();

        $rows = [];
        foreach ($results as $r) {
            $e = $employees[$r->employee_id] ?? null;
            if (! $e) {
                continue;
            }
            $a = $assessments[$r->employee_id] ?? null;

            $raw = $normalized = $contributions = [];
            $details = $a ? ($detailsByAssessment[$a->id] ?? collect())->all() : [];
            usort($details, fn ($x, $y) => $codes[$x->criteria_id] <=> $codes[$y->criteria_id]); // urut kode kriteria, sama seperti sebelumnya
            foreach ($details as $d) {
                $code = $codes[$d->criteria_id];
                $raw[$code] = (float) $d->raw_score;
                $normalized[$code] = $d->normalized_value !== null ? (float) $d->normalized_value : 0.0;
                $contributions[$code] = $d->weighted_value !== null ? (float) $d->weighted_value : 0.0;
            }
            $joinDate = $e->join_date->toDateString();
            $tenureByDate[$joinDate] ??= $e->tenureAt($end);

            $rows[$r->employee_id] = [
                'id' => $e->id,
                'name' => $e->name,
                'nik' => $e->nik,
                'department' => $e->department->department_name,
                'position' => $e->position->position_name,
                'proposed_position' => self::nextPosition($e->position->level),
                'join_date' => $joinDate,
                'tenure' => $tenureByDate[$joinDate],
                'assessor' => $e->supervisor?->name ?? '–',
                'submitted_at' => $a?->submitted_at ? Carbon::parse($a->submitted_at)->format('Y-m-d H:i') : null,
                'raw' => $raw,
                'normalized' => $normalized,
                'contributions' => $contributions,
                'score' => $r->final_score,
                'rank' => $r->rank,
                'recommended' => $r->approval_status !== null,
                'approval_status' => $r->approval_status,
                'approval_at' => $r->approved_at?->format('Y-m-d H:i'),
                'approval_note' => $r->approval_note,
                'approval_by' => $r->approved_by ? ($approvers[$r->approved_by] ?? null) : null,
                'previous_score' => isset($previous[$r->employee_id]) ? (float) $previous[$r->employee_id] : null,
            ];
        }

        return $rows;
    }

    /**
     * Sebaran skor akhir dalam 10 kelompok (0,0–0,1 … 0,9–1,0) untuk grafik histogram.
     * Hanya kolom skor yang dibaca, per 2.000 baris, supaya tetap ringan walau karyawannya ribuan.
     *
     * @return array{bins: list<array{from: float, to: float, total: int, recommended: int}>, cutoff: ?float, max: int}
     */
    public static function scoreDistribution(?array $period): array
    {
        $bins = [];
        for ($i = 0; $i < 10; $i++) {
            $bins[$i] = ['from' => $i / 10, 'to' => ($i + 1) / 10, 'total' => 0, 'recommended' => 0];
        }
        if (! $period) {
            return ['bins' => $bins, 'cutoff' => null, 'max' => 0];
        }

        RankingResult::where('period_id', $period['id'])->select('id', 'final_score', 'approval_status')->toBase()
            ->lazyById(2000)->each(function ($r) use (&$bins) {
                $i = min(9, max(0, (int) floor((float) $r->final_score * 10)));
                $bins[$i]['total']++;
                if ($r->approval_status !== null) {
                    $bins[$i]['recommended']++;
                }
            });

        return [
            'bins' => $bins,
            // Skor terendah yang masih direkomendasikan = garis batas di grafik.
            'cutoff' => ($cut = RankingResult::where('period_id', $period['id'])->whereNotNull('approval_status')->min('final_score')) !== null ? (float) $cut : null,
            'max' => max(array_column($bins, 'total')),
        ];
    }

    /**
     * Riwayat skor satu karyawan di semua periode yang sudah diranking (lama → baru), untuk grafik tren.
     *
     * @return list<array{period_id:int, period:string, status:string, score:float, rank:int, total:int, approval_status:?string}>
     */
    public static function scoreHistory(int $employeeId): array
    {
        $results = RankingResult::query()
            ->join('assessment_periods', 'assessment_periods.id', '=', 'ranking_results.period_id')
            ->where('ranking_results.employee_id', $employeeId)
            ->where('assessment_periods.status', '!=', AssessmentPeriod::DRAFT)
            ->orderBy('assessment_periods.start_date')
            ->get(['ranking_results.period_id', 'assessment_periods.period_name', 'assessment_periods.status',
                'ranking_results.final_score', 'ranking_results.rank', 'ranking_results.approval_status']);
        if ($results->isEmpty()) {
            return [];
        }

        $totals = RankingResult::whereIn('period_id', $results->pluck('period_id'))
            ->selectRaw('period_id, count(*) as n')->groupBy('period_id')->pluck('n', 'period_id');

        return $results->map(fn ($r) => [
            'period_id' => (int) $r->period_id,
            'period' => $r->period_name,
            'status' => $r->status,
            'score' => (float) $r->final_score,
            'rank' => (int) $r->rank,
            'total' => (int) ($totals[$r->period_id] ?? 0),
            'approval_status' => $r->approval_status,
        ])->values()->all();
    }

    /**
     * Acuan normalisasi tiap kriteria (max untuk benefit, min untuk cost) dari semua peserta ranking,
     * dihitung di database.
     *
     * @return array<string, float>
     */
    public static function bounds(array $period): array
    {
        return self::memo("bounds.{$period['id']}", function () use ($period) {
            $codes = self::criteriaCodes();
            $types = collect(self::criteria($period['id']))->pluck('type', 'id');

            return AssessmentDetail::query()
                ->join('assessments', 'assessments.id', '=', 'assessment_details.assessment_id')
                ->join('ranking_results', fn ($j) => $j->on('ranking_results.employee_id', '=', 'assessments.employee_id')
                    ->on('ranking_results.period_id', '=', 'assessments.period_id'))
                ->where('assessments.period_id', $period['id'])
                ->groupBy('assessment_details.criteria_id')
                ->selectRaw('assessment_details.criteria_id, min(raw_score) as lo, max(raw_score) as hi')
                ->get()
                ->mapWithKeys(fn ($r) => [$codes[$r->criteria_id] => (float) ($types[$r->criteria_id] === 'cost' ? $r->lo : $r->hi)])
                ->all();
        });
    }

    /**
     * Alasan ranking perlu dihitung ulang. Kosong = ranking sudah sesuai data terbaru.
     */
    public static function staleReasons(?array $period = null): array
    {
        $period ??= self::currentPeriod();
        if (! $period || $period['status'] !== AssessmentPeriod::ONGOING) {
            return [];
        }

        return self::memo("stale.{$period['id']}", fn () => self::computeStaleReasons($period));
    }

    /**
     * Sama seperti staleReasons(), tapi selalu dibaca langsung dari database (tanpa memo per-request).
     * Dipakai sebagai penjaga sebelum menutup periode atau memutuskan rekomendasi.
     */
    public static function freshStaleReasons(AssessmentPeriod $period): array
    {
        return $period->isOngoing() ? self::computeStaleReasons(self::periodArray($period)) : [];
    }

    private static function computeStaleReasons(array $period): array
    {
        $calculatedAt = $period['calculated_at_raw'];
        $submitted = Assessment::where('period_id', $period['id'])->where('status', Assessment::SUBMITTED);
        if (! $calculatedAt) {
            return (clone $submitted)->exists() ? [__('Ranking periode ini belum pernah dihitung.')] : [];
        }

        $reasons = [];
        // Baru = dikirim setelah perhitungan, ATAU belum punya baris ranking sama sekali. Yang kedua pasti
        // (tidak bergantung jam): penilaian yang masuk di detik yang sama dengan perhitungan tetap terdeteksi.
        $new = (clone $submitted)
            ->whereHas('employee', fn ($q) => $q->where('is_active', true))
            ->where(fn ($q) => $q->where('submitted_at', '>', $calculatedAt)
                ->orWhereNotExists(fn ($r) => $r->select(DB::raw(1))->from('ranking_results')
                    ->whereColumn('ranking_results.employee_id', 'assessments.employee_id')
                    ->whereColumn('ranking_results.period_id', 'assessments.period_id')))
            ->count();
        if ($new > 0) {
            $reasons[] = __(':count penilaian baru masuk setelah perhitungan terakhir.', ['count' => $new]);
        }
        if (CriteriaWeight::where('period_id', $period['id'])->where('updated_at', '>', $calculatedAt)->exists()) {
            $reasons[] = __('Bobot atau jenis kriteria diubah setelah perhitungan terakhir.');
        }

        // Kandidat yang masih ada di ranking (belum diputuskan direktur) padahal penilaiannya sudah dibuka kembali
        // atau karyawannya dinonaktifkan: ranking memakai data yang sudah tidak berlaku.
        $undecided = RankingResult::where('ranking_results.period_id', $period['id'])
            ->where(fn ($q) => $q->whereNull('approval_status')->orWhereIn('approval_status', [RankingResult::PENDING, RankingResult::REVISION]));
        $reopened = (clone $undecided)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('assessments')
                ->whereColumn('assessments.employee_id', 'ranking_results.employee_id')
                ->whereColumn('assessments.period_id', 'ranking_results.period_id')
                ->where('assessments.status', Assessment::SUBMITTED))
            ->count();
        if ($reopened > 0) {
            $reasons[] = __(':count penilaian dibuka kembali setelah perhitungan terakhir dan belum dikirim ulang.', ['count' => $reopened]);
        }
        $top = self::recommendedCount();
        $drift = (clone $undecided)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('rank', '<=', $top)->where('is_recommended', false))
                ->orWhere(fn ($w) => $w->where('rank', '>', $top)->where('is_recommended', true)))
            ->exists();
        if ($drift) {
            $reasons[] = __('Jumlah kandidat yang direkomendasikan diubah menjadi :count setelah perhitungan terakhir.', ['count' => $top]);
        }
        $inactive = (clone $undecided)->whereHas('employee', fn ($q) => $q->where('is_active', false))->count();
        if ($inactive > 0) {
            $reasons[] = __(':count karyawan di ranking sudah dinonaktifkan.', ['count' => $inactive]);
        }

        return $reasons;
    }
}
