<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\ClassroomGuest;
use App\Models\Attempt;
use App\Models\CompanionRun;
use App\Models\User;
use App\Services\Assessment;
use App\Services\CompanionRunService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AttemptController extends Controller
{
    public function __construct(private Assessment $assessment) {}

    public function start(Request $request, Assignment $assignment): JsonResponse|RedirectResponse
    {
        $attempt = $this->assessment->start($assignment, $request->user());
        $version = $assignment->bookVersion;
        $case = $version->catalog['cases'][$assignment->case_id];
        $entry = $case['companion_entry_page'] ?? $case['entry_page'];
        $answered = $attempt->answers()->pluck('choice', 'quiz_id');
        $remaining = $this->assessment->required($assignment)->first(fn (array $quiz): bool => !$answered->has($quiz['quiz_id']));
        $next = $answered->isEmpty() ? $entry : ($remaining['book_page'] ?? 40);

        return $request->routeIs('api.*')
            ? response()->json(['data' => $this->payload($attempt) + [
                'entry_page' => $entry, 'resume_page' => $next, 'answers' => (object) $answered->all(),
            ]], $attempt->wasRecentlyCreated ? 201 : 200)
            : redirect()->route('attempt.read', [$attempt, $next]);
    }

    public function apiStart(Request $request, Assignment $assignment): JsonResponse
    {
        $data = $request->validate([
            'session_id' => ['required', 'uuid'],
            'started_at' => ['nullable', 'date_format:Y-m-d\TH:i:sP'],
        ]);
        $attempt = $this->assessment->recordStart(
            $assignment,
            $request->user(),
            strtolower($data['session_id']),
            $data['started_at'] ?? null,
        );

        return response()->json(['data' => $this->payload($attempt)], $attempt->wasRecentlyCreated ? 201 : 200);
    }

    public function guestStart(Request $request, Assignment $assignment): JsonResponse
    {
        $guest = $request->user();
        abort_unless($guest instanceof ClassroomGuest && $guest->tokenCan('classroom-guest') && $guest->class_id === $assignment->class_id, 403);
        $data = $request->validate([
            'session_id' => ['required', 'uuid'],
            'started_at' => ['nullable', 'date_format:Y-m-d\TH:i:sP'],
        ]);
        $attempt = $this->assessment->recordStart(
            $assignment,
            $guest,
            strtolower($data['session_id']),
            $data['started_at'] ?? null,
        );

        return response()->json(['data' => $this->payload($attempt, false)], $attempt->wasRecentlyCreated ? 201 : 200);
    }

    public function read(Request $request, Attempt $attempt, int $number): View|RedirectResponse
    {
        $this->owner($request, $attempt);
        $assignment = $attempt->assignment;
        $version = $assignment->bookVersion;
        $page = $version->pages()->where('number', $number)->firstOrFail();
        $catalog = $version->catalog;
        $routing = collect($catalog['routing_pages']);
        $blocked = $routing->filter(fn (array $item): bool => in_array($item['page_type'], ['ending', 'pembahasan'], true))->pluck('page_number')->all();
        if (!$attempt->submitted_at && in_array($number, $blocked, true)) {
            return redirect()->route('attempt.read', [$attempt, 40]);
        }
        if ($attempt->submitted_at && in_array($number, $blocked, true)) {
            $isDiscussion = $routing->firstWhere('page_number', $number)['page_type'] === 'pembahasan';
            abort_unless($number === $attempt->ending_page || ($isDiscussion && $assignment->show_discussion), 403);
        }
        $required = $this->assessment->required($assignment);
        $answers = $attempt->answers()->pluck('choice', 'quiz_id');
        $progress = $required->whereIn('quiz_id', $answers->keys())->count();
        $quiz = collect($catalog['quizzes'])->firstWhere('book_page', $number);
        $recordable = $quiz && ($required->contains('quiz_id', $quiz['quiz_id']) || (!$quiz['required'] && $quiz['case_scope'] === 'Bersama'));
        $showSubmit = !$attempt->submitted_at && $number === 40;
        $links = !$attempt->submitted_at ? array_values(array_filter($page->links, fn (array $link): bool => !in_array($link[0], $blocked, true))) : [];
        $nextRequired = $required->first(fn (array $item): bool => !$answers->has($item['quiz_id']))['book_page'] ?? 40;
        $companionRun = app(CompanionRunService::class)->serialize(
            app(CompanionRunService::class)->forAttempt($request->user(), $attempt)
        );

        return view('book.attempt', compact('attempt', 'assignment', 'version', 'page', 'number', 'progress', 'required', 'answers', 'quiz', 'recordable', 'showSubmit', 'links', 'nextRequired', 'companionRun'));
    }

    public function answer(Request $request, Attempt $attempt): JsonResponse|RedirectResponse
    {
        $this->owner($request, $attempt);
        $data = $request->validate(['quiz_id' => ['required', 'string', 'max:16'], 'choice' => ['required', Rule::in(['A', 'B', 'C'])]]);
        $first = $this->assessment->record($attempt, $data['quiz_id'], $data['choice']);
        $quiz = collect($attempt->assignment->bookVersion->catalog['quizzes'])->firstWhere('quiz_id', $data['quiz_id']);
        $target = collect($quiz['options'])->firstWhere('label', $data['choice'])['target'];

        return $request->routeIs('api.*')
            ? response()->json(['data' => ['quiz_id' => $data['quiz_id'], 'first_choice' => $first, 'target_page' => $target]])
            : redirect()->route('attempt.read', [$attempt, $target])->with('status', "Pilihan pertama untuk {$data['quiz_id']}: {$first}.");
    }

    public function submit(Request $request, Attempt $attempt): JsonResponse|RedirectResponse
    {
        $this->owner($request, $attempt);
        $data = $request->validate(['answers' => ['sometimes', 'array', 'max:20'], 'answers.*' => ['required', Rule::in(['A', 'B', 'C'])]]);
        $result = $this->assessment->submit($attempt, $data['answers'] ?? []);
        $this->refreshCompanion($request, $result);

        return $request->routeIs('api.*')
            ? response()->json(['data' => $this->payload($result)])
            : redirect()->route('attempt.result', $result)->with('status', 'Hasil sudah tersimpan dan tersedia untuk guru.');
    }

    public function sync(Request $request, Assignment $assignment): JsonResponse
    {
        $date = ['required', 'date_format:Y-m-d\TH:i:sP'];
        $data = $request->validate([
            'sessionId' => ['required', 'uuid'],
            'book_version' => ['required', 'string', 'max:100'],
            'case_id' => ['required', 'string', 'max:12'],
            'started_at' => $date,
            'finished_at' => $date,
            'answers' => ['required', 'array', 'list', 'max:20'],
            'answers.*' => ['required', 'array:quiz_id,choice,answered_at'],
            'answers.*.quiz_id' => ['required', 'string', 'max:16', 'distinct'],
            'answers.*.choice' => ['required', Rule::in(['A', 'B', 'C'])],
            'answers.*.answered_at' => $date,
            'story_ending_page' => ['nullable', 'integer', Rule::in([41, 42, 43, 52])],
            'decision_log' => ['nullable', 'array', 'max:12'],
            'companion_state' => ['nullable', 'array'],
        ]);
        $data['sessionId'] = strtolower($data['sessionId']);
        $result = DB::transaction(function () use ($request, $assignment, $data): Attempt {
            $result = $this->assessment->sync($assignment, $request->user(), $data);
            if (!$result->wasChanged('submitted_at')) {
                return $result;
            }
            if (!empty($data['story_ending_page']) || !empty($data['decision_log'])) {
                $result->update(array_filter([
                    'story_ending_page' => $data['story_ending_page'] ?? null,
                    'decision_log' => $data['decision_log'] ?? null,
                ], fn ($v) => $v !== null));
            }
            if (!empty($data['companion_state']) && $request->user() instanceof User) {
                app(CompanionRunService::class)->upsert($request->user(), $result->id, [
                    'assignment_id' => $assignment->id,
                    'attempt_id' => $result->id,
                    'series' => $assignment->case_id === 'K2' ? 'B' : 'A',
                    'phase' => 'done',
                    'current_step' => 10,
                    'current_page' => 60,
                    'finished_at' => $data['finished_at'],
                    'state' => $data['companion_state'],
                ]);
            }

            $this->refreshCompanion($request, $result);

            return $result;
        });

        return response()->json(['data' => $this->payload($result, !($request->user() instanceof ClassroomGuest))]);
    }

    private function refreshCompanion(Request $request, Attempt $attempt): void
    {
        if ($request->user() instanceof User && CompanionRun::where('attempt_id', $attempt->id)->exists()) {
            app(CompanionRunService::class)->forAttempt($request->user(), $attempt);
        }
    }

    public function result(Request $request, Attempt $attempt): View
    {
        $this->owner($request, $attempt);
        abort_unless($attempt->submitted_at, 404);
        $assignment = $attempt->assignment;
        $answers = $attempt->answers()->get()->keyBy('quiz_id');
        $questions = $this->assessment->required($assignment);

        return view('book.result', compact('attempt', 'assignment', 'answers', 'questions'));
    }

    private function owner(Request $request, Attempt $attempt): void
    {
        $user = $request->user();
        abort_unless($user->role === 'student' && $attempt->user_id === $user->id && $attempt->assignment->classroom->students()->whereKey($user->id)->exists(), 403);
    }

    private function payload(Attempt $attempt, bool $revealDiscussion = true): array
    {
        return [
            'sessionId' => $attempt->id, 'assignment_id' => $attempt->assignment_id,
            'book_version' => $attempt->assignment->bookVersion->slug, 'case_id' => $attempt->assignment->case_id,
            'attempt' => $attempt->ordinal, 'status' => $attempt->submitted_at ? 'finished' : 'progress',
            'score' => $attempt->score, 'ending' => $attempt->ending, 'ending_page' => $attempt->ending_page,
            'story_ending_page' => $attempt->story_ending_page, 'decision_log' => $attempt->decision_log,
            'answer_log' => $attempt->answerLog($revealDiscussion && (bool) $attempt->submitted_at && $attempt->assignment->show_discussion),
        ] + $attempt->timeline();
    }
}
