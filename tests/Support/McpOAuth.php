<?php

use App\Models\User;
use Laravel\Passport\ClientRepository;

/**
 * Complete the public-client PKCE flow and return the issued token pair with its client ID.
 *
 * @return array{client_id: string, access_token: string, refresh_token: string}
 */
function issueMcpOAuthTokens(User $user, string $scope = 'mcp:read mcp:write'): array
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        name: 'Refresh recovery test',
        redirectUris: ['http://127.0.0.1:43123/callback'],
        confidential: false,
    );
    $verifier = str_repeat('a', 64);
    test()->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client->id,
        'redirect_uri' => $client->redirect_uris[0],
        'response_type' => 'code',
        'scope' => $scope,
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'resource' => config('shift_mcp.resource'),
    ]))->assertOk();
    $approval = test()->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect();
    parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $callback);
    $tokens = test()->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'redirect_uri' => $client->redirect_uris[0],
        'code' => $callback['code'],
        'code_verifier' => $verifier,
        'resource' => config('shift_mcp.resource'),
    ])->assertOk()->json();

    return [
        'client_id' => (string) $client->id,
        'access_token' => $tokens['access_token'],
        'refresh_token' => $tokens['refresh_token'],
    ];
}

function issueMcpRecoveryTokens(): array
{
    $tokens = issueMcpOAuthTokens(User::factory()->create(['email' => '1@example.com']));

    return [
        'grant_type' => 'refresh_token',
        'client_id' => $tokens['client_id'],
        'refresh_token' => $tokens['refresh_token'],
        'resource' => config('shift_mcp.resource'),
    ];
}
