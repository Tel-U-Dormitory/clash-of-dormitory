<?php

namespace App\Services\Exam;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamSection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Peringkat SATU peserta terhadap seluruh peserta yang diperingkat, tanpa memuat
 * data peserta lain ke memori aplikasi (hanya COUNT dan sedikit baris yang seri).
 *
 * Aturan identik dengan halaman hasil panitia (Admin\ResultController):
 * - Total  : skor total tertinggi, durasi tersingkat, id attempt terkecil.
 * - Subtes : skor subtes tertinggi, durasi subtes tersingkat, skor total tertinggi,
 *            durasi total tersingkat, id attempt terkecil.
 * Skor yang dipakai adalah skor final di database (sudah memuat penyesuaian panitia).
 * Himpunan peserta diambil dari CastSelectionService::rankingQuery() agar sumber
 * kebenarannya satu: peserta didiskualifikasi tidak ikut diperingkat.
 */
class ParticipantRankingService
{
    /** Skor subtes milik attempt pada tabel luar; baris subtes yang tidak ada dianggap 0. */
    private const SECTION_SCORE_SQL = 'COALESCE((SELECT s.score FROM attempt_sections AS s WHERE s.exam_attempt_id = exam_attempts.id AND s.exam_section_id = ?), 0)';

    public function __construct(private CastSelectionService $cast) {}

    /**
     * @return array{ranked: bool, cohort_total: int, overall_rank: int|null, section_ranks: array<int, int>}
     */
    public function forAttempt(Exam $exam, ExamAttempt $attempt): array
    {
        $exam->loadMissing('sections');
        $attempt->loadMissing('sections');

        if (! $this->cohort($exam)->whereKey($attempt->getKey())->exists()) {
            return ['ranked' => false, 'cohort_total' => 0, 'overall_rank' => null, 'section_ranks' => []];
        }

        return [
            'ranked' => true,
            'cohort_total' => $this->cohort($exam)->count(),
            'overall_rank' => $this->overallRank($exam, $attempt),
            'section_ranks' => $exam->sections
                ->mapWithKeys(fn (ExamSection $section) => [$section->id => $this->sectionRank($exam, $attempt, $section)])
                ->all(),
        ];
    }

    private function cohort(Exam $exam): Builder
    {
        return $this->cast->rankingQuery($exam);
    }

    private function overallRank(Exam $exam, ExamAttempt $attempt): int
    {
        $score = (int) $attempt->score_total;
        $duration = (int) $attempt->duration_seconds;
        $id = $attempt->getKey();

        $ahead = $this->cohort($exam)
            ->where(function (Builder $q) use ($score, $duration, $id) {
                $q->where('exam_attempts.score_total', '>', $score)
                    ->orWhere(fn (Builder $q) => $q
                        ->where('exam_attempts.score_total', $score)
                        ->where('exam_attempts.duration_seconds', '<', $duration))
                    ->orWhere(fn (Builder $q) => $q
                        ->where('exam_attempts.score_total', $score)
                        ->where('exam_attempts.duration_seconds', $duration)
                        ->where('exam_attempts.id', '<', $id));
            })
            ->count();

        return $ahead + 1;
    }

    private function sectionRank(Exam $exam, ExamAttempt $attempt, ExamSection $section): int
    {
        $mine = $attempt->sections->firstWhere('exam_section_id', $section->id);
        $myScore = (int) ($mine?->score ?? 0);
        $myDuration = $this->sectionDuration($mine?->started_at, $mine?->finished_at, $section);
        $myTotal = (int) ($attempt->score_total ?? 0);
        $myTotalDuration = (int) ($attempt->duration_seconds ?? PHP_INT_MAX);

        // Skor subtes lebih tinggi: pasti di atas, cukup dihitung di database.
        $ahead = $this->cohort($exam)
            ->whereRaw(self::SECTION_SCORE_SQL.' > ?', [$section->id, $myScore])
            ->count();

        // Skor subtes sama: hanya baris yang seri yang dibaca, lalu dipecah dengan aturan tie-break.
        $ties = $this->cohort($exam)
            ->whereRaw(self::SECTION_SCORE_SQL.' = ?', [$section->id, $myScore])
            ->whereKeyNot($attempt->getKey())
            ->select(['exam_attempts.id', 'exam_attempts.score_total', 'exam_attempts.duration_seconds'])
            ->selectRaw('(SELECT s.started_at FROM attempt_sections AS s WHERE s.exam_attempt_id = exam_attempts.id AND s.exam_section_id = ?) AS section_started_at', [$section->id])
            ->selectRaw('(SELECT s.finished_at FROM attempt_sections AS s WHERE s.exam_attempt_id = exam_attempts.id AND s.exam_section_id = ?) AS section_finished_at', [$section->id])
            ->toBase()
            ->get();

        $tiesAhead = $ties->filter(function ($row) use ($section, $attempt, $myDuration, $myTotal, $myTotalDuration) {
            $duration = $this->sectionDuration($row->section_started_at, $row->section_finished_at, $section);
            if ($duration !== $myDuration) {
                return $duration < $myDuration;
            }

            $total = (int) ($row->score_total ?? 0);
            if ($total !== $myTotal) {
                return $total > $myTotal;
            }

            $totalDuration = (int) ($row->duration_seconds ?? PHP_INT_MAX);
            if ($totalDuration !== $myTotalDuration) {
                return $totalDuration < $myTotalDuration;
            }

            return (int) $row->id < (int) $attempt->getKey();
        })->count();

        return $ahead + $tiesAhead + 1;
    }

    /**
     * Durasi pengerjaan subtes (detik). Tanpa waktu mulai/selesai, dipakai durasi subtes dari ujian
     * (sama seperti Admin\ResultController::computeSubtestRanks).
     */
    private function sectionDuration(mixed $startedAt, mixed $finishedAt, ExamSection $section): int
    {
        if ($startedAt && $finishedAt) {
            return max(0, Carbon::parse($finishedAt)->getTimestamp() - Carbon::parse($startedAt)->getTimestamp());
        }

        return (int) $section->duration_seconds;
    }
}
