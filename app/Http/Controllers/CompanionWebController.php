<?php

namespace App\Http\Controllers;

use App\Models\BookVersion;
use App\Models\CompanionRun;
use App\Services\CompanionRunService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CompanionWebController extends Controller
{
    public function __construct(private CompanionRunService $service) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $initialRun = null;
        $runs = [];

        if ($user) {
            $all = CompanionRun::query()
                ->with('attempt')
                ->where('user_id', $user->id)
                ->whereNull('assignment_id')
                ->whereNull('attempt_id')
                ->where('edition', 'ms60-fk-r1')
                ->orderByDesc('updated_at')
                ->limit(10)
                ->get();

            $runs = $all->map(fn (CompanionRun $r): array => $this->service->serialize($r))->values()->all();
            $initialRun = $runs[0] ?? null;
        }

        $ebookSlug = BookVersion::MS60_EBOOK;

        return view('companion.index', [
            'initialRun' => $initialRun,
            'runs' => $runs,
            'isLoggedIn' => (bool) $user,
            'ebookBaseUrl' => url("/ebook/{$ebookSlug}"),
            'syncBaseUrl' => $user ? url('/pendamping/runs') : null,
        ]);
    }
}
