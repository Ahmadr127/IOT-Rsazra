<?php

namespace App\Http\Controllers;

use App\Services\LiveFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// GET /live?after=<id>: small JSON polled by every open page
// (layouts/partials/live-feed) instead of a WebSocket.
class LiveController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $after = $request->query('after');
        $after = is_numeric($after) && (int) $after >= 0 ? (int) $after : null;

        return response()->json(LiveFeed::since($after))->header('Cache-Control', 'no-store');
    }
}
