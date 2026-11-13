<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureMcpOAuthResource
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $resource = $request->string('resource')->toString();

        if ($resource === '' || ! hash_equals((string) config('shift_mcp.resource'), $resource)) {
            $response = response()->json([
                'error' => 'invalid_target',
                'error_description' => 'The OAuth request must target this SHIFT MCP resource.',
            ], 400);
        } else {
            $response = $next($request);
        }

        if ($request->routeIs('passport.token') && $request->input('grant_type') === 'refresh_token' && $response->isClientError()) {
            $payload = json_decode((string) $response->getContent(), true);
            $error = match ($payload['error'] ?? null) {
                'invalid_target', 'invalid_grant', 'invalid_request', 'invalid_client',
                'invalid_scope', 'unauthorized_client', 'unsupported_grant_type' => $payload['error'],
                default => 'unknown',
            };
            $reason = match ($error) {
                'invalid_target' => $resource === '' ? 'resource_missing' : 'resource_mismatch',
                'invalid_grant' => match ($payload['hint'] ?? null) {
                    'Cannot decrypt the refresh token' => 'refresh_token_decryption_failed',
                    'Token is not linked to client' => 'refresh_token_client_mismatch',
                    'Token has expired' => 'refresh_token_expired',
                    'Token has been revoked' => 'refresh_token_revoked',
                    default => 'unknown',
                },
                default => $error,
            };

            Log::warning('SHIFT MCP OAuth refresh rejected', [
                'error' => $error,
                'status' => $response->getStatusCode(),
                'reason' => $reason,
            ]);
        }

        return $response;
    }
}
