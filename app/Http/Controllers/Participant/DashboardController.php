<?php

namespace App\Http\Controllers\Participant;

use App\Http\Controllers\Controller;
use App\Models\ExamAttempt;
use App\Services\Exam\ParticipantRankingService;
use App\Support\CurrentExam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, ParticipantRankingService $rankings): Response
    {
        $participant = $request->user('participant')->load('building');
        $exam = CurrentExam::get()?->load('sections');

        $attempt = $exam
            ? ExamAttempt::with('sections')->where('exam_id', $exam->id)->where('participant_id', $participant->id)->first()
            : null;

        $resultsPublished = $exam?->results_published_at !== null;

        // Hasil hanya untuk peserta ini sendiri: skor final (termasuk penyesuaian panitia) dan peringkatnya.
        $result = null;
        if ($exam && $attempt && $resultsPublished && $attempt->isSubmitted()) {
            $ranking = $rankings->forAttempt($exam, $attempt);
            $attemptSections = $attempt->sections->keyBy('exam_section_id');

            $result = [
                'score_total' => (int) ($attempt->score_total ?? 0),
                'ranked' => $ranking['ranked'],
                'rank' => $ranking['overall_rank'],
                'cohort_total' => $ranking['cohort_total'],
                'sections' => $exam->sections->map(fn ($s) => [
                    'pillar' => $s->pillar->value,
                    'label' => $s->label(),
                    'score' => (int) ($attemptSections->get($s->id)?->score ?? 0),
                    'rank' => $ranking['section_ranks'][$s->id] ?? null,
                ])->values(),
            ];
        }

        return Inertia::render('participant/dashboard', [
            'participant' => [
                'full_name' => $participant->full_name,
                'nim' => $participant->nim,
                'building' => $participant->building->name,
                'room_number' => $participant->room_number,
                'major' => $participant->major,
                'status' => $participant->status->value,
                'status_label' => $participant->status->label(),
                'photo_url' => $participant->photo_path ? route('participant.photo') : null,
            ],
            'exam' => $exam ? [
                'title' => $exam->title,
                'description' => $exam->description,
                'status' => $exam->status->value,
                'scheduled_at' => $exam->scheduled_at?->toIso8601String(),
                'announcement' => $exam->announcement,
                'total_minutes' => intdiv($exam->totalDurationSeconds(), 60),
                'sections' => $exam->sections->map(fn ($s) => [
                    'pillar' => $s->pillar->value,
                    'label' => $s->label(),
                    'minutes' => intdiv($s->duration_seconds, 60),
                ]),
            ] : null,
            'attempt' => $attempt ? [
                'status' => $attempt->status->value,
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'result' => $result,
            ] : null,
            'resultsPublished' => $resultsPublished,
        ]);
    }

    public function photo(Request $request)
    {
        $path = $request->user('participant')->photo_path;
        abort_unless($path, 404);

        return Storage::disk('local')->response($path);
    }
}
