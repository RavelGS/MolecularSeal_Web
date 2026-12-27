<?php

namespace Tests\Feature;

use App\Models\BookVersion;
use App\Models\Classroom;
use App\Models\User;
use App\Services\Assessment;
use Database\Seeders\BookSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompanionSyncAndMobileUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_has_sticky_mobile_header_native_video_and_single_fk_reviewer(): void
    {
        $response = $this->get('/');
        $response->assertOk()
            ->assertSee('data-site-header', false)
            ->assertSee('data-nav-toggle', false)
            ->assertSee('data-ar-video-player', false)
            ->assertSee('videos/ar/an01.mp4', false)
            ->assertDontSee('drive.google.com/file/d/', false)
            ->assertSee('dr. Nur Hasanah, M.Biomed')
            ->assertDontSee('Karina');
    }

    public function test_standalone_companion_page_renders_for_guest_and_student(): void
    {
        $this->get('/pendamping')
            ->assertOk()
            ->assertSee('data-nara-companion', false)
            ->assertSee('companion.js', false);

        $student = User::factory()->create(['role' => 'student']);
        $this->actingAs($student)->get('/pendamping')
            ->assertOk()
            ->assertSee('data-logged-in="1"', false);
    }

    public function test_catalog_has_all_four_aligned_ms60_r1_routes(): void
    {
        $catalog = json_decode(file_get_contents(resource_path('book/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
        $byId = collect($catalog['quizzes'])->keyBy('quiz_id');

        $targetOf = fn (string $qid, string $opt): int => collect($byId[$qid]['options'])->firstWhere('label', $opt)['target'];

        $this->assertSame(34, $targetOf('Q03', 'C'));
        $this->assertSame(36, $targetOf('Q11', 'C'));
        $this->assertSame(36, $targetOf('Q07', 'C'));
        $this->assertSame(37, $targetOf('Q09', 'B'));
        $this->assertSame(4, $catalog['cases']['K1']['companion_entry_page']);
        $this->assertSame(4, $catalog['cases']['K2']['companion_entry_page']);
    }

    public function test_bidirectional_mobile_and_web_companion_sync_preserves_first_answer_and_handles_conflicts(): void
    {
        $this->seed(BookSeeder::class);
        $book = BookVersion::where('assignable', true)->firstOrFail();
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student']);
        $otherStudent = User::factory()->create(['role' => 'student']);
        $classroom = Classroom::create(['teacher_id' => $teacher->id, 'name' => 'XII Bio', 'code' => 'MS-COMP']);
        $classroom->students()->attach([$student->id, $otherStudent->id]);
        $assignment = $classroom->assignments()->create([
            'name' => 'Investigasi Seri A',
            'case_id' => 'K1',
            'book_version_id' => $book->id,
        ]);

        // 1. Student starts assignment on Web (creates open attempt)
        $this->actingAs($student)->post(route('attempt.start', $assignment))->assertRedirect();
        $attempt = $assignment->attempts()->firstOrFail();

        // 2. Student continues on Mobile Unity via Sanctum API: answers Q01 first=A (wrong), second=B, records evidence & private memo
        Sanctum::actingAs($student);
        $runUuid = $attempt->id;
        $firstSync = $this->putJson("/api/me/companion-runs/{$runUuid}", [
            'assignment_id' => $assignment->id,
            'attempt_id' => $attempt->id,
            'current_step' => 1,
            'current_page' => 11,
            'phase' => 'read',
            'state' => [
                'answers' => [
                    'Q01' => [
                        'first' => 'A',
                        'first_at' => now()->toIso8601String(),
                        'second' => 'B',
                        'second_at' => now()->addSeconds(20)->toIso8601String(),
                        'retry_pending' => false,
                    ],
                ],
                'codes' => ['7', '', '', '', ''],
                'findings' => ['Celah endotel awal', '', '', '', ''],
                'memo' => ['5' => ['text' => 'Catatan pribadi siswa', 'updated_at' => now()->toIso8601String()]],
                'decisions' => [[49, 'B']],
                'story_ending_page' => 41,
            ],
        ])->assertCreated();

        $firstSync->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.series', 'A')
            ->assertJsonPath('data.state.answers.Q01.first', 'A')
            ->assertJsonPath('data.state.answers.Q01.second', 'B')
            ->assertJsonPath('data.state.codes.0', '7');

        // Verify attempt_answers bridged ONLY the first answer (A), never second (B)
        $this->assertDatabaseHas('attempt_answers', [
            'attempt_id' => $attempt->id,
            'quiz_id' => 'Q01',
            'choice' => 'A',
        ]);

        // 3. Another student cannot read or mutate this companion run
        Sanctum::actingAs($otherStudent);
        $this->getJson("/api/me/companion-runs/{$runUuid}")->assertForbidden();
        $this->putJson("/api/me/companion-runs/{$runUuid}", ['state' => ['dest' => 5]])->assertForbidden();

        // 4. Student resumes on Web session, attempts to overwrite Q01.first with C -> server keeps immutable A, increments version to 2
        app('auth')->forgetGuards();
        $this->actingAs($student)->putJson("/pendamping/runs/{$runUuid}", [
            'base_version' => 1,
            'current_step' => 2,
            'current_page' => 12,
            'phase' => 'read',
            'state' => [
                'answers' => [
                    'Q01' => ['first' => 'C'],
                    'Q16' => ['first' => 'B', 'first_at' => now()->toIso8601String()],
                ],
                'codes' => ['7', '2', '', '', ''],
            ],
        ])->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.state.answers.Q01.first', 'A')
            ->assertJsonPath('data.state.answers.Q16.first', 'B')
            ->assertJsonPath('data.state.codes.1', '2');

        // 5. Stale mobile client sending base_version=1 receives 409 Conflict with latest server snapshot
        Sanctum::actingAs($student);
        $this->putJson("/api/me/companion-runs/{$runUuid}", [
            'base_version' => 1,
            'state' => ['codes' => ['9', '', '', '', '']],
        ])->assertConflict()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.state.codes.1', '2');

        // 6. Attempt page renders split workspace + companion panel + AR web note on page 5
        app('auth')->forgetGuards();
        $this->actingAs($student)->get(route('attempt.read', [$attempt, 5]))
            ->assertOk()
            ->assertSee('data-nara-companion', false)
            ->assertSee('Mode Web (Tanpa AR)', false);

        $this->get('/pendamping')->assertOk()->assertViewHas('initialRun', null)
            ->assertDontSee('Catatan pribadi siswa');

        // 7. Teacher results never expose private student memo
        $answers = app(Assessment::class)->required($assignment)->pluck('correct_answer', 'quiz_id')->all();
        $this->actingAs($student)->post(route('attempt.submit', $attempt), ['answers' => $answers])->assertRedirect();
        $this->assertSame(90, $attempt->fresh()->score);
        $this->assertSame(41, $attempt->fresh()->story_ending_page);
        $this->get(route('attempt.result', $attempt))->assertOk()->assertSee('Akhir cerita · hlm. 41');
        $this->getJson("/api/me/companion-runs/{$runUuid}")->assertOk()
            ->assertJsonPath('data.phase', 'done')->assertJsonPath('data.current_step', 10)
            ->assertJsonPath('data.state.answers.Q01.second', 'B');

        Sanctum::actingAs($teacher);
        $resultsResp = $this->getJson("/api/assignments/{$assignment->id}/results")->assertOk();
        $this->assertStringNotContainsString('Catatan pribadi siswa', $resultsResp->getContent());
    }
}
