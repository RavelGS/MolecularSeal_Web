<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Attempt;
use App\Models\CompanionRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class CompanionRunService
{
    public function __construct(private Assessment $assessment) {}

    /**
     * Upsert a companion run with optimistic locking, immutable first-answer merge,
     * and automatic synchronization of first answers into linked class attempts.
     *
     * @return array{run: CompanionRun, created: bool, conflict: bool}
     */
    public function upsert(User $user, string $runUuid, array $data): array
    {
        $runUuid = strtolower($runUuid);

        return DB::transaction(function () use ($user, $runUuid, $data): array {
            $existing = CompanionRun::query()->lockForUpdate()->find($runUuid);
            if ($existing) {
                abort_unless($existing->user_id === $user->id, 403);
            }

            if ($existing && array_key_exists('base_version', $data) && $data['base_version'] !== null) {
                if ((int) $data['base_version'] !== (int) $existing->version) {
                    return ['run' => $existing, 'created' => false, 'conflict' => true];
                }
            }

            $attempt = null;
            $assignment = null;

            $attemptId = $data['attempt_id'] ?? $existing?->attempt_id;
            if ($attemptId) {
                $attempt = Attempt::query()->with('assignment.bookVersion')->find($attemptId);
                abort_unless($attempt && $attempt->user_id === $user->id, 403);
                $assignment = $attempt->assignment;
            } elseif (!empty($data['assignment_id'])) {
                $assignment = Assignment::query()->with('bookVersion')->findOrFail($data['assignment_id']);
                abort_unless(
                    $user->role === 'student' && $assignment->classroom->students()->whereKey($user->id)->exists(),
                    403
                );
                $attempt = $assignment->attempts()
                    ->where('user_id', $user->id)
                    ->whereNull('submitted_at')
                    ->latest('ordinal')
                    ->first();
            }

            $series = $data['series'] ?? $existing?->series;
            if ($assignment) {
                $series = $assignment->case_id === 'K2' ? 'B' : 'A';
            }

            $mergedState = $this->mergeState(
                $existing?->state_json ?? [],
                $data['state'] ?? []
            );

            // Sync first answers from linked attempt if any exist on server already (e.g. answered via book hotspot)
            if ($attempt) {
                $existingAttemptAnswers = $attempt->answers()->get();
                foreach ($existingAttemptAnswers as $ans) {
                    $qid = $ans->quiz_id;
                    $cur = $mergedState['answers'][$qid] ?? [];
                    if (($cur['first'] ?? null) !== $ans->choice) {
                        $cur['first'] = $ans->choice;
                        $cur['first_at'] = ($ans->answered_at ?? $ans->created_at)?->toIso8601String();
                        $mergedState['answers'][$qid] = $cur;
                    }
                }
            }

            $created = !$existing;
            $phase = $data['phase'] ?? ($existing?->phase ?? 'read');
            $finishedAt = $existing?->finished_at;
            if (!$finishedAt && ($phase === 'done' || !empty($data['finished_at']))) {
                $finishedAt = !empty($data['finished_at'])
                    ? CarbonImmutable::parse($data['finished_at'])->setTimezone(config('app.timezone'))
                    : now();
            }

            if ($attempt?->submitted_at) {
                $phase = 'done';
                $data['current_step'] = 10;
                $data['current_page'] = 60;
                $finishedAt = $attempt->submitted_at;
                if ($attempt->story_ending_page) {
                    $mergedState['story_ending_page'] = $attempt->story_ending_page;
                    $mergedState['decisions'] = $attempt->decision_log ?? [];
                }
            }

            if ($existing) {
                $existing->update([
                    'assignment_id' => $assignment?->id ?? $existing->assignment_id,
                    'attempt_id' => $attempt?->id ?? $existing->attempt_id,
                    'edition' => $data['edition'] ?? $existing->edition,
                    'series' => $series,
                    'current_step' => $data['current_step'] ?? $existing->current_step,
                    'current_page' => $data['current_page'] ?? $existing->current_page,
                    'phase' => $phase,
                    'state_json' => $mergedState,
                    'version' => $existing->version + 1,
                    'finished_at' => $finishedAt,
                ]);
                $run = $existing->fresh();
            } else {
                $run = new CompanionRun([
                    'user_id' => $user->id,
                    'assignment_id' => $assignment?->id,
                    'attempt_id' => $attempt?->id,
                    'edition' => $data['edition'] ?? 'ms60-fk-r1',
                    'series' => $series,
                    'current_step' => $data['current_step'] ?? 0,
                    'current_page' => $data['current_page'] ?? 4,
                    'phase' => $phase,
                    'state_json' => $mergedState,
                    'version' => 1,
                    'finished_at' => $finishedAt,
                ]);
                $run->id = $runUuid;
                $run->save();
            }

            // Bridge first-choice answers & story ending metadata into linked open Attempt (strictly first choice only!)
            if ($attempt && !$attempt->submitted_at) {
                $validQuizIds = $this->assessment->required($attempt->assignment)->pluck('quiz_id')->all();
                foreach ($mergedState['answers'] as $qid => $entry) {
                    if (in_array($qid, $validQuizIds, true) && !empty($entry['first']) && in_array($entry['first'], ['A', 'B', 'C'], true)) {
                        $this->assessment->record($attempt, (string) $qid, (string) $entry['first']);
                    }
                }
                $attemptUpdates = [];
                if (!empty($mergedState['story_ending_page']) && in_array((int) $mergedState['story_ending_page'], [41, 42, 43, 52], true)) {
                    $attemptUpdates['story_ending_page'] = (int) $mergedState['story_ending_page'];
                }
                if (!empty($mergedState['decisions'])) {
                    $attemptUpdates['decision_log'] = $mergedState['decisions'];
                }
                if ($attemptUpdates !== []) {
                    $attempt->update($attemptUpdates);
                }
            }

            return ['run' => $run, 'created' => $created, 'conflict' => false];
        });
    }

    public function forAttempt(User $user, Attempt $attempt): CompanionRun
    {
        $run = CompanionRun::query()
            ->where('user_id', $user->id)
            ->where(function ($q) use ($attempt) {
                $q->where('attempt_id', $attempt->id)
                  ->orWhere('id', $attempt->id);
            })
            ->first();

        $answersMap = [];
        foreach ($attempt->answers()->get() as $ans) {
            $answersMap[$ans->quiz_id] = [
                'first' => $ans->choice,
                'first_at' => ($ans->answered_at ?? $ans->created_at)?->toIso8601String(),
                'second' => null,
                'second_at' => null,
            ];
        }

        if ($run) {
            $state = $this->mergeState($run->state_json ?? [], ['answers' => $answersMap]);
            foreach ($answersMap as $qid => $answer) {
                $state['answers'][$qid]['first'] = $answer['first'];
                $state['answers'][$qid]['first_at'] = $answer['first_at'];
            }
            $changes = ['state_json' => $state];
            if ($attempt->submitted_at) {
                $changes += ['phase' => 'done', 'current_step' => 10, 'current_page' => 60, 'finished_at' => $attempt->submitted_at];
                if ($attempt->story_ending_page) {
                    $changes['state_json']['story_ending_page'] = $attempt->story_ending_page;
                    $changes['state_json']['decisions'] = $attempt->decision_log ?? [];
                }
            }
            $run->fill($changes);
            if ($run->isDirty()) {
                $run->version++;
                $run->save();
            }

            return $run->fresh();
        }

        $series = $attempt->assignment->case_id === 'K2' ? 'B' : 'A';
        $run = new CompanionRun([
            'user_id' => $user->id,
            'assignment_id' => $attempt->assignment_id,
            'attempt_id' => $attempt->id,
            'edition' => 'ms60-fk-r1',
            'series' => $series,
            'current_step' => min(10, count($answersMap)),
            'current_page' => $attempt->submitted_at ? 60 : (count($answersMap) >= 10 ? 40 : 4),
            'phase' => $attempt->submitted_at ? 'done' : (count($answersMap) >= 10 ? 'gate' : 'read'),
            'state_json' => $this->mergeState([], [
                'answers' => $answersMap,
                'story_ending_page' => $attempt->story_ending_page,
                'decisions' => $attempt->decision_log ?? [],
            ]),
            'version' => 1,
            'finished_at' => $attempt->submitted_at,
        ]);
        $run->id = $attempt->id;
        $run->save();

        return $run;
    }

    public function serialize(CompanionRun $run): array
    {
        $attempt = $run->attempt;

        return [
            'run_uuid' => $run->id,
            'edition' => $run->edition,
            'series' => $run->series,
            'assignment_id' => $run->assignment_id,
            'attempt_id' => $run->attempt_id,
            'current_step' => $run->current_step,
            'current_page' => $run->current_page,
            'phase' => $run->phase,
            'state' => $this->mergeState([], $run->state_json ?? []),
            'version' => $run->version,
            'finished_at' => $run->finished_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
            'attempt_submitted' => (bool) $attempt?->submitted_at,
            'attempt_score' => $attempt?->submitted_at ? $attempt->score : null,
        ];
    }

    /**
     * Deterministic, non-destructive merge:
     * - answers[qid].first and first_at are IMMUTABLE once set.
     * - answers[qid].second is immutable once set.
     * - codes and findings preserve 5 fixed slots.
     * - memo keeps per-page text with latest updated_at.
     */
    public function mergeState(array $existing, array $incoming): array
    {
        $answers = is_array($existing['answers'] ?? null) ? $existing['answers'] : [];
        foreach (is_array($incoming['answers'] ?? null) ? $incoming['answers'] : [] as $qid => $item) {
            if (!is_string($qid) || !is_array($item)) {
                continue;
            }
            $prev = is_array($answers[$qid] ?? null) ? $answers[$qid] : [];
            $first = $prev['first'] ?? ($item['first'] ?? null);
            $firstAt = !empty($prev['first']) ? ($prev['first_at'] ?? null) : ($item['first_at'] ?? null);
            $second = $prev['second'] ?? ($item['second'] ?? null);
            $secondAt = !empty($prev['second']) ? ($prev['second_at'] ?? null) : ($item['second_at'] ?? null);
            $retryPending = !empty($second) ? false : (bool) ($item['retry_pending'] ?? ($prev['retry_pending'] ?? false));

            $answers[$qid] = [
                'first' => in_array($first, ['A', 'B', 'C'], true) ? $first : null,
                'first_at' => is_string($firstAt) ? $firstAt : null,
                'second' => in_array($second, ['A', 'B', 'C'], true) ? $second : null,
                'second_at' => is_string($secondAt) ? $secondAt : null,
                'retry_pending' => $retryPending,
            ];
        }

        $codes = array_pad(array_slice(array_values(is_array($existing['codes'] ?? null) ? $existing['codes'] : []), 0, 5), 5, '');
        if (is_array($incoming['codes'] ?? null)) {
            for ($i = 0; $i < 5; $i++) {
                if (array_key_exists($i, $incoming['codes'])) {
                    $val = preg_replace('/[^0-9]/', '', (string) ($incoming['codes'][$i] ?? ''));
                    $codes[$i] = substr($val, 0, 1);
                }
            }
        }

        $findings = array_pad(array_slice(array_values(is_array($existing['findings'] ?? null) ? $existing['findings'] : []), 0, 5), 5, '');
        if (is_array($incoming['findings'] ?? null)) {
            for ($i = 0; $i < 5; $i++) {
                if (array_key_exists($i, $incoming['findings'])) {
                    $findings[$i] = mb_substr(trim((string) ($incoming['findings'][$i] ?? '')), 0, 140);
                }
            }
        }

        $memo = is_array($existing['memo'] ?? null) ? $existing['memo'] : [];
        if (is_array($incoming['memo'] ?? null)) {
            foreach ($incoming['memo'] as $pageKey => $entry) {
                $pInt = (int) $pageKey;
                if ($pInt < 1 || $pInt > 63) {
                    continue;
                }
                $k = (string) $pInt;
                $text = is_array($entry) ? (string) ($entry['text'] ?? '') : (string) $entry;
                $text = mb_substr($text, 0, 1500);
                $inTs = is_array($entry) && is_string($entry['updated_at'] ?? null) ? $entry['updated_at'] : now()->toIso8601String();
                $prevEntry = $memo[$k] ?? null;
                $prevTs = is_array($prevEntry) && is_string($prevEntry['updated_at'] ?? null) ? $prevEntry['updated_at'] : null;
                if ($prevTs === null || $this->memoTime($inTs) >= $this->memoTime($prevTs)) {
                    if (trim($text) === '') {
                        unset($memo[$k]);
                    } else {
                        $memo[$k] = ['text' => $text, 'updated_at' => $inTs];
                    }
                }
            }
        }

        $decisions = is_array($incoming['decisions'] ?? null)
            ? array_values(array_slice($incoming['decisions'], 0, 12))
            : (is_array($existing['decisions'] ?? null) ? $existing['decisions'] : []);

        $optionalDone = is_array($incoming['optional_done'] ?? null)
            ? array_values(array_unique(array_map('strval', array_slice($incoming['optional_done'], 0, 12))))
            : (is_array($existing['optional_done'] ?? null) ? $existing['optional_done'] : []);

        $dest = array_key_exists('dest', $incoming)
            ? max(0, min(63, (int) $incoming['dest']))
            : max(0, min(63, (int) ($existing['dest'] ?? 0)));

        $storyEnding = array_key_exists('story_ending_page', $incoming)
            ? ($incoming['story_ending_page'] ? (int) $incoming['story_ending_page'] : null)
            : ($existing['story_ending_page'] ?? null);
        if ($storyEnding !== null && !in_array($storyEnding, [41, 42, 43, 52], true)) {
            $storyEnding = null;
        }

        return [
            'schema_version' => 1,
            'dest' => $dest,
            'answers' => $answers,
            'codes' => $codes,
            'findings' => $findings,
            'memo' => $memo,
            'decisions' => $decisions,
            'optional_done' => $optionalDone,
            'story_ending_page' => $storyEnding,
        ];
    }

    private function memoTime(string $value): float
    {
        try {
            return (float) (new \DateTimeImmutable($value))->format('U.u');
        } catch (\Exception) {
            return 0.0;
        }
    }
}
