<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\PhoneCallResolutionService;
use App\Support\StagedApprover;
use Illuminate\Http\Request;

class PhoneCallResolutionController extends Controller
{
    public function approve(Request $request, int $proposal, PhoneCallResolutionService $service)
    {
        abort_unless(StagedApprover::allows($request->user()), 403);
        $result = $service->approve($proposal, $request->user());
        if ($request->expectsJson()) {
            return response()->json($result, isset($result['error']) ? 409 : 200);
        }

        return back()->with(isset($result['error']) ? 'error' : 'success', $result['error'] ?? $result['message'] ?? 'Caller identity resolved.');
    }

    public function deny(Request $request, int $proposal, PhoneCallResolutionService $service)
    {
        abort_unless($service->canApprove($request->user()), 403);
        $result = $service->deny($proposal, $request->user());
        if ($request->expectsJson()) {
            return response()->json($result, isset($result['error']) ? 409 : 200);
        }

        return back()->with(isset($result['error']) ? 'error' : 'success', $result['error'] ?? $result['message'] ?? 'Caller identity resolved.');
    }
}
