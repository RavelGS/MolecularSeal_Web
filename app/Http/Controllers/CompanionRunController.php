<?php

namespace App\Http\Controllers;

use App\Models\CompanionRun;
use App\Services\CompanionRunService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CompanionRunController extends Controller
{
    public function __construct(private CompanionRunService $service) {}

    public function index(Request $request): JsonResponse
    {
        $query = CompanionRun::query()
            ->with('attempt')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('updated_at');

        if ($request->filled('assignment_id')) {
            $query->where('assignment_id', (int) $request->query('assignment_id'));
        }

        $runs = $query->limit(30)->get()->map(fn (CompanionRun $run): array => $this->service->serialize($run))->values();

        return response()->json(['data' => $runs]);
    }

    public function show(Request $request, string $runUuid): JsonResponse
    {
        abort_unless(Str::isUuid($runUuid), 404);
        $run = CompanionRun::query()->with('attempt')->findOrFail(strtolower($runUuid));
        abort_unless($run->user_id === $request->user()->id, 403);

        return response()->json(['data' => $this->service->serialize($run)]);
    }

    public function upsert(Request $request, string $runUuid): JsonResponse
    {
        abort_unless(Str::isUuid($runUuid), 422, 'run_uuid harus berupa UUID yang valid.');
        $existing = CompanionRun::query()->find(strtolower($runUuid));
        if ($existing) {
            abort_unless($existing->user_id === $request->user()->id, 403);
        }

        $data = $request->validate([
            'edition' => ['sometimes', 'string', 'max:32'],
            'series' => ['nullable', Rule::in(['A', 'B'])],
            'assignment_id' => ['nullable', 'integer', 'exists:assignments,id'],
            'attempt_id' => ['nullable', 'uuid', 'exists:attempts,id'],
            'current_step' => ['sometimes', 'integer', 'min:0', 'max:10'],
            'current_page' => ['sometimes', 'integer', 'min:0', 'max:63'],
            'phase' => ['sometimes', Rule::in(['read', 'route', 'again', 'series', 'gate', 'verify', 'decision', 'end', 'done'])],
            'base_version' => ['nullable', 'integer', 'min:1'],
            'finished_at' => ['nullable', 'date'],
            'state' => ['present', 'array'],
            'state.dest' => ['sometimes', 'integer', 'min:0', 'max:63'],
            'state.answers' => ['sometimes', 'array', 'max:20'],
            'state.answers.*.first' => ['nullable', Rule::in(['A', 'B', 'C'])],
            'state.answers.*.first_at' => ['nullable', 'string', 'max:40'],
            'state.answers.*.second' => ['nullable', Rule::in(['A', 'B', 'C'])],
            'state.answers.*.second_at' => ['nullable', 'string', 'max:40'],
            'state.answers.*.retry_pending' => ['sometimes', 'boolean'],
            'state.codes' => ['sometimes', 'array', 'max:5'],
            'state.codes.*' => ['nullable', 'string', 'max:1'],
            'state.findings' => ['sometimes', 'array', 'max:5'],
            'state.findings.*' => ['nullable', 'string', 'max:140'],
            'state.memo' => ['sometimes', 'array', 'max:65'],
            'state.decisions' => ['sometimes', 'array', 'max:12'],
            'state.optional_done' => ['sometimes', 'array', 'max:12'],
            'state.story_ending_page' => ['nullable', 'integer', Rule::in([41, 42, 43, 52])],
        ]);

        $result = $this->service->upsert($request->user(), $runUuid, $data);
        $payload = $this->service->serialize($result['run']);

        if ($result['conflict']) {
            return response()->json([
                'message' => 'Versi catatan lebih baru sudah tersimpan di server. Gabungkan progres terbaru lalu simpan ulang.',
                'data' => $payload,
            ], 409);
        }

        return response()->json(['data' => $payload], $result['created'] ? 201 : 200);
    }

    public function destroy(Request $request, string $runUuid): JsonResponse
    {
        abort_unless(Str::isUuid($runUuid), 404);
        $run = CompanionRun::query()->findOrFail(strtolower($runUuid));
        abort_unless($run->user_id === $request->user()->id, 403);
        abort_if($run->attempt_id !== null && $run->attempt && !$run->attempt->submitted_at, 409, 'Sesi tugas aktif tidak dapat dihapus.');
        $run->delete();

        return response()->json(null, 204);
    }
}
