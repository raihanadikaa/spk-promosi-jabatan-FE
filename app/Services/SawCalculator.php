<?php

namespace App\Services;

/**
 * Perhitungan Simple Additive Weighting (SAW).
 *
 * Normalisasi:
 *   benefit → r = x / max(x)
 *   cost    → r = min(x) / x
 *             Bila nilai terkecil 0 (mis. 0 hari absen), seluruh kolom digeser +1 lebih dulu:
 *             r = (min + 1) / (x + 1). Tanpa geseran, min/x = 0 untuk SEMUA nilai di atas 0
 *             (1 hari dan 30 hari dianggap sama buruknya). Kolom tanpa nilai 0 tidak berubah sama sekali.
 * Skor akhir: V = Σ wj · rij, dijumlah dari r utuh lalu dibulatkan 4 desimal sekali di akhir
 * (membulatkan tiap kontribusi dulu bisa menggeser urutan kandidat yang skornya berdekatan).
 * Peringkat (FR-SAW-06): urut V terbesar; bila V (4 desimal) sama, diurutkan dengan r kriteria berbobot
 * terbesar, lalu masa kerja terlama. Bila semuanya tetap sama, peringkatnya sama (1, 2, 2, 4), sehingga
 * kandidat seri di batas rekomendasi tidak ditentukan oleh urutan data.
 */
class SawCalculator
{
    /**
     * Geseran kolom cost: 0 bila nilai terkecil > 0 (rumus standar), selain itu cukup agar nilai terkecil menjadi 1.
     */
    public static function costOffset(float $min): float
    {
        return $min > 0 ? 0.0 : 1.0 - $min;
    }

    /**
     * Matriks ternormalisasi R tanpa pembulatan: [alternatifId => [kodeKriteria => r]].
     *
     * @param  array<int, array{code: string, type: string}>  $criteria
     * @param  array<int|string, array<string, float>>  $matrix
     * @return array<int|string, array<string, float>>
     */
    public function normalizeMatrix(array $criteria, array $matrix): array
    {
        $bounds = [];
        foreach ($criteria as $c) {
            $column = array_column($matrix, $c['code']);
            $min = (float) min($column);
            $bounds[$c['code']] = ['max' => (float) max($column), 'min' => $min, 'offset' => self::costOffset($min)];
        }

        $normalized = [];
        foreach ($matrix as $id => $row) {
            foreach ($criteria as $c) {
                $x = (float) $row[$c['code']];
                $b = $bounds[$c['code']];
                $normalized[$id][$c['code']] = $c['type'] === 'cost'
                    ? ($b['min'] + $b['offset']) / ($x + $b['offset'])
                    : ($b['max'] > 0 ? $x / $b['max'] : 0.0);
            }
        }

        return $normalized;
    }

    /**
     * Kriteria berbobot terbesar (bila bobot terbesar sama, yang pertama menurut urutan kriteria).
     *
     * @param  array<string, float>  $weights  [kode => bobot]
     */
    public static function topWeightCode(array $weights): ?string
    {
        $top = null;
        foreach ($weights as $code => $w) {
            if ($top === null || $w > $weights[$top]) {
                $top = $code;
            }
        }

        return $top;
    }

    /**
     * Urutkan skor dari tertinggi. Skor sama diurutkan dengan nilai pemecah seri (semakin besar semakin baik,
     * dibandingkan berurutan). Peringkat kompetisi: hanya yang skor DAN semua pemecah serinya sama yang
     * berbagi peringkat; peringkat berikutnya dilompati. Selebihnya urutan masukan dipertahankan (stabil).
     *
     * @param  array<int|string, float>  $scores  skor yang sudah dibulatkan
     * @param  array<int|string, array<int, float>>  $tiebreak  [alternatifId => [pemecah seri 1, pemecah seri 2, …]]
     * @return array<int|string, int> [alternatifId => peringkat], urut peringkat
     */
    public static function rankScores(array $scores, array $tiebreak = []): array
    {
        // Pemecah seri dibulatkan 10 desimal: selisih galat floating point tidak dianggap beda.
        $key = fn ($id) => array_merge([$scores[$id]], array_map(fn ($v) => round((float) $v, 10), $tiebreak[$id] ?? []));
        $keys = [];
        foreach (array_keys($scores) as $id) {
            $keys[$id] = $key($id);
        }
        $ids = array_keys($scores);
        usort($ids, fn ($a, $b) => $keys[$b] <=> $keys[$a]);

        $ranks = [];
        $previous = null;
        $rank = 0;
        foreach ($ids as $position => $id) {
            if ($previous === null || $keys[$id] !== $previous) {
                $rank = $position + 1;
            }
            $ranks[$id] = $rank;
            $previous = $keys[$id];
        }

        return $ranks;
    }

    /**
     * @param  array<int, array{code: string, weight: float, type: string}>  $criteria  bobot dalam pecahan (0–1)
     * @param  array<int|string, array<string, float>>  $matrix  [alternatifId => [kodeKriteria => nilai mentah]]
     * @param  array<int|string, float>  $tenure  masa kerja per alternatif (pemecah seri kedua; satuan bebas, makin besar makin lama)
     * @return array<int|string, array{normalized: array<string, float>, contributions: array<string, float>, score: float, rank: int}>
     */
    public function calculate(array $criteria, array $matrix, array $tenure = []): array
    {
        if ($matrix === []) {
            return [];
        }

        $rows = [];
        $scores = [];
        $tiebreak = [];
        $topCode = self::topWeightCode(array_column($criteria, 'weight', 'code'));
        foreach ($this->normalizeMatrix($criteria, $matrix) as $id => $r) {
            $tiebreak[$id] = [$r[$topCode], (float) ($tenure[$id] ?? 0)];
            $normalized = [];
            $contributions = [];
            $sum = 0.0;
            foreach ($criteria as $c) {
                $weighted = $r[$c['code']] * $c['weight'];
                $sum += $weighted;
                // Dibulatkan hanya untuk ditampilkan/disimpan sebagai jejak perhitungan.
                $normalized[$c['code']] = round($r[$c['code']], 4);
                $contributions[$c['code']] = round($weighted, 4);
            }
            $rows[$id] = ['normalized' => $normalized, 'contributions' => $contributions];
            $scores[$id] = round($sum, 4);
        }

        $results = [];
        foreach (self::rankScores($scores, $tiebreak) as $id => $rank) {
            $results[$id] = $rows[$id] + ['score' => $scores[$id], 'rank' => $rank];
        }

        return $results;
    }
}
