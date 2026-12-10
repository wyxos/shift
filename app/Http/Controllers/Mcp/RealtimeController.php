<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ReverbClientConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

class RealtimeController extends Controller
{
    /**
     * Live notification connection details for the OAuth-authenticated user.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $config = config('broadcasting.default') === 'reverb' ? ReverbClientConfig::resolve() : null;

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'realtime' => $config === null ? null : [
                ...$config,
                'channel' => 'private-App.Models.User.'.$user->id,
                'auth_endpoint' => route('mcp.broadcasting.auth'),
            ],
        ]);
    }

    /**
     * Authorize a private broadcast channel for the OAuth-authenticated user.
     */
    public function authorizeChannel(Request $request): mixed
    {
        return Broadcast::auth($request);
    }
}
