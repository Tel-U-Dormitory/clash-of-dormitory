<?php

namespace Tests\Feature;

use App\Enums\AttemptStatus;
use App\Enums\ParticipantStatus;
use App\Enums\Pillar;
use App\Enums\SubmitReason;
use App\Enums\UserRole;
use App\Http\Middleware\EnsureSingleParticipantSession;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Participant;
use App\Models\User;
use App\Services\Exam\CastSelectionService;
use App\Services\Exam\ParticipantRankingService;
use App\Services\Exam\ScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Dashboard peserta: skor final tiap subtes + total, dan peringkat peserta itu sendiri
 * (tidak pernah memuat nilai/peringkat peserta lain).
 */
class ParticipantResultRankingTest extends TestCase
{
    use RefreshDatabase;

    private Exam $exam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureSingleParticipantSession::class);

        $this->exam = Exam::factory()->create(['results_published_at' => now()]);
        $this->exam->sections()->create(['pillar' => Pillar::Memory, 'position' => 1, 'duration_seconds' => 600]);
        $this->exam->sections()->create(['pillar' => Pillar::Spatial, 'position' => 2, 'duration_seconds' => 600]);
    }

    /**
     * @param  array<int, array{0: int, 1: int}|null>  $sections  [skor, detik pengerjaan] per subtes; null = tidak ada baris subtes
     */
    private function submit(array $sections, int $duration, array $participant = [], ?SubmitReason $reason = null): ExamAttempt
    {
        $attempt = ExamAttempt::create([
            'exam_id' => $this->exam->id,
            'participant_id' => Participant::factory()->create($participant)->id,
            'status' => AttemptStatus::Submitted,
            'started_at' => Carbon::parse('2026-12-01 08:00:00'),
            'submitted_at' => Carbon::parse('2026-12-01 09:00:00'),
            'submit_reason' => $reason,
            'score_total' => array_sum(array_map(fn ($s) => $s[0] ?? 0, $sections)),
            'duration_seconds' => $duration,
        ]);

        foreach ($this->exam->sections as $i => $section) {
            if (($sections[$i] ?? null) === null) {
                continue;
            }

            [$score, $seconds] = $sections[$i];
            $start = Carbon::parse('2026-12-01 08:00:00')->addMinutes($i * 20);

            $attempt->sections()->create([
                'exam_section_id' => $section->id,
                'started_at' => $start,
                'deadline_at' => $start->copy()->addSeconds(600),
                'finished_at' => $start->copy()->addSeconds($seconds),
                'score' => $score,
                'score_web' => $score,
            ]);
        }

        return $attempt;
    }

    private function dashboard(ExamAttempt $attempt)
    {
        return $this->actingAs($attempt->participant, 'participant')->get(route('participant.dashboard'));
    }

    public function test_result_and_rank_stay_hidden_until_results_are_published(): void
    {
        $attempt = $this->submit([[10, 300], [5, 300]], 600);
        $this->exam->update(['results_published_at' => null]);

        $this->dashboard($attempt)->assertInertia(fn (Assert $page) => $page
            ->component('participant/dashboard')
            ->has('results', 0));
    }

    public function test_participant_sees_only_own_scores_and_ranks(): void
    {
        $alfa = $this->submit([[10, 300], [5, 300]], 600, ['full_name' => 'Peserta Alfa', 'nim' => '13520001']);
        $bravo = $this->submit([[10, 200], [8, 300]], 500, ['full_name' => 'Peserta Bravo', 'nim' => '13520002']);
        $this->submit([[4, 100], [8, 250]], 350, ['full_name' => 'Peserta Charlie', 'nim' => '13520003']);
        // Skor tertinggi, tetapi didiskualifikasi: tidak diperingkat dan tidak menggeser siapa pun.
        $delta = $this->submit([[50, 100], [50, 100]], 200, [
            'full_name' => 'Peserta Delta', 'nim' => '13520004', 'status' => ParticipantStatus::Disqualified,
        ], SubmitReason::Disqualified);

        // Alfa: total 15 -> ke-2 dari 3. Memory 10 (seri dengan Bravo, Bravo lebih cepat) -> ke-2. Spatial 5 -> ke-3.
        $this->dashboard($alfa)
            ->assertInertia(fn (Assert $page) => $page
                ->where('results.0.score_total', 15)
                ->where('results.0.ranked', true)
                ->where('results.0.rank', 2)
                ->where('results.0.cohort_total', 3)
                ->where('results.0.sections.0.pillar', 'memory')
                ->where('results.0.sections.0.score', 10)
                ->where('results.0.sections.0.rank', 2)
                ->where('results.0.sections.1.pillar', 'spatial')
                ->where('results.0.sections.1.score', 5)
                ->where('results.0.sections.1.rank', 3))
            ->assertDontSee('Peserta Bravo')
            ->assertDontSee('Peserta Charlie')
            ->assertDontSee('Peserta Delta')
            ->assertDontSee('13520002')
            ->assertDontSee('13520004');

        // Bravo: total 18 -> ke-1. Memory ke-1. Spatial 8 (seri dengan Charlie yang lebih cepat) -> ke-2.
        $this->dashboard($bravo)->assertInertia(fn (Assert $page) => $page
            ->where('results.0.rank', 1)
            ->where('results.0.sections.0.rank', 1)
            ->where('results.0.sections.1.rank', 2));

        // Delta tetap melihat skornya sendiri, tetapi tanpa peringkat.
        $this->dashboard($delta)->assertInertia(fn (Assert $page) => $page
            ->where('results.0.score_total', 100)
            ->where('results.0.ranked', false)
            ->where('results.0.rank', null)
            ->where('results.0.sections.0.rank', null));
    }

    public function test_result_card_uses_the_published_exam_the_participant_finished_not_the_newest_exam(): void
    {
        $attempt = $this->submit([[10, 300], [5, 300]], 600);

        // Ujian susulan yang lebih baru: dibuka, belum dipublikasikan, peserta tidak punya attempt di sini.
        $susulan = Exam::factory()->create(['title' => 'Seleksi Susulan', 'results_published_at' => null]);
        $susulan->sections()->create(['pillar' => Pillar::Memory, 'position' => 1, 'duration_seconds' => 600]);

        $this->dashboard($attempt)->assertInertia(fn (Assert $page) => $page
            ->where('exam.title', 'Seleksi Susulan')
            ->where('attempt', null)
            ->where('results.0.exam.title', $this->exam->title)
            ->where('results.0.score_total', 15)
            ->where('results.0.rank', 1));
    }

    public function test_result_card_stays_hidden_when_the_finished_exam_is_not_published_even_if_a_newer_one_is(): void
    {
        $attempt = $this->submit([[10, 300], [5, 300]], 600);
        $this->exam->update(['results_published_at' => null]);

        // Ujian lain sudah dipublikasikan, tetapi peserta tidak mengerjakannya.
        Exam::factory()->create(['results_published_at' => now()]);

        $this->dashboard($attempt)->assertInertia(fn (Assert $page) => $page->has('results', 0));
    }

    public function test_every_finished_and_published_exam_gets_its_own_result_card_newest_published_first(): void
    {
        $pertama = $this->submit([[10, 300], [5, 300]], 600);

        $kedua = Exam::factory()->create(['title' => 'Seleksi Kedua', 'results_published_at' => now()->addMinute()]);
        $kedua->sections()->create(['pillar' => Pillar::Memory, 'position' => 1, 'duration_seconds' => 600]);
        ExamAttempt::create([
            'exam_id' => $kedua->id,
            'participant_id' => $pertama->participant_id,
            'status' => AttemptStatus::Submitted,
            'started_at' => Carbon::parse('2026-12-02 08:00:00'),
            'submitted_at' => Carbon::parse('2026-12-02 09:00:00'),
            'score_total' => 7,
            'duration_seconds' => 600,
        ]);

        // Ujian ketiga sudah diselesaikan tetapi belum dipublikasikan: tidak boleh tampil.
        $ketiga = Exam::factory()->create(['title' => 'Seleksi Ketiga', 'results_published_at' => null]);
        ExamAttempt::create([
            'exam_id' => $ketiga->id,
            'participant_id' => $pertama->participant_id,
            'status' => AttemptStatus::Submitted,
            'started_at' => Carbon::parse('2026-12-03 08:00:00'),
            'submitted_at' => Carbon::parse('2026-12-03 09:00:00'),
            'score_total' => 99,
            'duration_seconds' => 600,
        ]);

        $this->dashboard($pertama)->assertInertia(fn (Assert $page) => $page
            ->has('results', 2)
            ->where('results.0.exam.title', 'Seleksi Kedua')
            ->where('results.0.score_total', 7)
            ->where('results.1.exam.title', $this->exam->title)
            ->where('results.1.score_total', 15));
    }

    public function test_overall_rank_matches_the_committee_ranking_including_ties(): void
    {
        foreach ([[18, 500], [18, 500], [18, 450], [12, 700], [12, 700], [9, 100], [-3, 900]] as [$total, $duration]) {
            $this->submit([[$total, 300], [0, 300]], $duration);
        }

        $service = app(ParticipantRankingService::class);
        $exam = $this->exam->fresh();

        app(CastSelectionService::class)->ranked($exam)->values()->each(function (ExamAttempt $attempt, int $index) use ($service, $exam) {
            $this->assertSame($index + 1, $service->forAttempt($exam, $attempt)['overall_rank'], "attempt #{$attempt->id}");
        });
    }

    public function test_admin_adjusted_score_is_the_final_score_and_rank(): void
    {
        $alfa = $this->submit([[10, 300], [5, 300]], 600);
        $this->submit([[10, 200], [8, 300]], 500);

        $this->dashboard($alfa)->assertInertia(fn (Assert $page) => $page->where('results.0.rank', 2));

        // Panitia menimpa skor Memory Alfa menjadi 20: skor akhir dan peringkat mengikuti nilai final.
        $memory = $alfa->sections()->where('exam_section_id', $this->exam->sections->first()->id)->first();
        app(ScoringService::class)->adjustSection($memory, 'overwrite', 20, 'koreksi', User::factory()->create(['role' => UserRole::Admin]));

        $this->dashboard($alfa)->assertInertia(fn (Assert $page) => $page
            ->where('results.0.score_total', 25)
            ->where('results.0.rank', 1)
            ->where('results.0.sections.0.score', 20)
            ->where('results.0.sections.0.rank', 1));
    }

    public function test_negative_scores_and_missing_section_rows_are_ranked_like_the_committee_view(): void
    {
        $penuh = $this->submit([[-2, 300], [-1, 300]], 600);
        // Tidak punya baris Memory: dihitung 0, jadi di atas -2.
        $tanpaMemory = $this->submit([null, [-1, 300]], 300);

        $this->dashboard($penuh)->assertInertia(fn (Assert $page) => $page
            ->where('results.0.rank', 2)
            ->where('results.0.sections.0.rank', 2)
            ->where('results.0.sections.1.rank', 2));

        $this->dashboard($tanpaMemory)->assertInertia(fn (Assert $page) => $page
            ->where('results.0.rank', 1)
            ->where('results.0.sections.0.score', 0)
            ->where('results.0.sections.0.rank', 1)
            ->where('results.0.sections.1.rank', 1));
    }

    public function test_ranking_query_count_does_not_grow_with_the_number_of_participants(): void
    {
        $service = app(ParticipantRankingService::class);

        $measure = function (ExamAttempt $attempt) use ($service): int {
            $exam = Exam::with('sections')->find($this->exam->id);
            $attempt = ExamAttempt::with('sections')->find($attempt->id);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $service->forAttempt($exam, $attempt);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        foreach (range(1, 3) as $i) {
            $mine = $this->submit([[5, 300], [5, 300]], 600);
        }
        $small = $measure($mine);

        foreach (range(1, 25) as $i) {
            $this->submit([[5, 300], [5, 300]], 600);
        }
        $large = $measure($mine);

        $this->assertSame($small, $large);
        $this->assertLessThanOrEqual(12, $large);
    }
}
