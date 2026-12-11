<?php

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    config([
        'app.url' => 'https://shift.test',
        'shift_mcp.issuer' => 'https://shift.test',
        'shift_mcp.resource' => 'https://shift.test/mcp/shift',
    ]);
});

function registerMcpOAuthClient(): string
{
    return test()->postJson('/oauth/register', [
        'client_name' => 'Codex test client',
        'redirect_uris' => ['http://127.0.0.1:43123/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
        'scope' => 'mcp:read mcp:write',
    ])
        ->assertCreated()
        ->assertJsonMissing(['client_secret'])
        ->json('client_id');
}

test('publishes OAuth authorization server and protected resource metadata', function () {
    $this->getJson('/.well-known/oauth-protected-resource')
        ->assertOk()
        ->assertJson([
            'resource' => 'https://shift.test/mcp/shift',
            'authorization_servers' => ['https://shift.test'],
            'scopes_supported' => ['mcp:read', 'mcp:write'],
            'bearer_methods_supported' => ['header'],
        ]);

    $this->getJson('/.well-known/oauth-protected-resource/mcp/shift')
        ->assertOk()
        ->assertJson([
            'resource' => 'https://shift.test/mcp/shift',
            'authorization_servers' => ['https://shift.test'],
            'scopes_supported' => ['mcp:read', 'mcp:write'],
            'bearer_methods_supported' => ['header'],
        ]);

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJson([
            'issuer' => 'https://shift.test',
            'authorization_endpoint' => 'https://shift.test/oauth/authorize',
            'token_endpoint' => 'https://shift.test/oauth/token',
            'registration_endpoint' => 'https://shift.test/oauth/register',
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ]);
});

test('registers only public OAuth clients with safe redirect URIs', function () {
    $clientId = registerMcpOAuthClient();

    expect($clientId)->toBeString()->not->toBeEmpty();

    $this->postJson('/oauth/register', [
        'client_name' => 'Unsafe client',
        'redirect_uris' => ['http://example.com/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['redirect_uris']);

    $this->postJson('/oauth/register', [
        'client_name' => 'Secret client',
        'redirect_uris' => ['https://example.com/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'client_secret_basic',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['token_endpoint_auth_method']);
});

test('registers Cursor custom-scheme redirect URIs', function () {
    $this->postJson('/oauth/register', [
        'client_name' => 'Cursor',
        'redirect_uris' => ['cursor://anysphere.cursor-mcp/oauth/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
        'scope' => 'mcp:read mcp:write',
    ])
        ->assertCreated()
        ->assertJsonMissing(['client_secret']);
});

test('completes a PKCE OAuth flow and uses the resulting token for MCP', function (array $scopes) {
    $user = User::factory()->create();
    $project = Project::factory()->withAuthor($user->id)->create([
        'mcp_enabled' => true,
    ]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'OAuth-visible MCP task',
    ]);
    $task->errorOccurrences()->create([
        'number' => 1,
        'source' => 'laravel',
        'message' => 'OAuth diagnostic event',
        'received_at' => now(),
        'payload' => [],
    ]);

    $clientId = registerMcpOAuthClient();
    $verifier = str_repeat('a', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $authorizationQuery = [
        'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:43123/callback',
        'response_type' => 'code',
        'scope' => implode(' ', $scopes),
        'state' => 'oauth-state',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'resource' => 'https://shift.test/mcp/shift',
    ];

    $authorizationResponse = $this->actingAs($user)
        ->get('/oauth/authorize?'.http_build_query($authorizationQuery));

    $authorizationResponse
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/OAuth/Authorize')
            ->where('client.name', 'Codex test client')
            ->has('scopes', count($scopes))
            ->where('scopes.0.id', 'mcp:read')

        );

    $authToken = $this->app['session']->get('authToken');

    $approvalResponse = $this->actingAs($user)
        ->post('/oauth/authorize', ['auth_token' => $authToken])
        ->assertRedirect();
    parse_str((string) parse_url($approvalResponse->headers->get('Location'), PHP_URL_QUERY), $callbackQuery);

    expect($callbackQuery)
        ->toHaveKey('code')
        ->toHaveKey('state', 'oauth-state');

    $tokenResponse = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:43123/callback',
        'code' => $callbackQuery['code'],
        'code_verifier' => $verifier,
        'resource' => 'https://shift.test/mcp/shift',
    ])
        ->assertOk()
        ->assertJsonStructure(['token_type', 'expires_in', 'access_token', 'refresh_token']);

    $accessToken = $tokenResponse->json('access_token');
    $claims = json_decode(base64_decode(strtr(explode('.', $accessToken)[1], '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);

    expect($claims['iss'])->toBe('https://shift.test')
        ->and($claims['aud'])->toContain($clientId, 'https://shift.test/mcp/shift')
        ->and($claims['scopes'])->toBe($scopes);

    $this->withHeader('Authorization', 'Bearer '.$accessToken)
        ->postJson('/mcp/shift', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => [],
                'clientInfo' => [
                    'name' => 'pest',
                    'version' => '0.0.1',
                ],
            ],
        ])
        ->assertOk()
        ->assertHeader('MCP-Session-Id');

    $tools = $this->postJson('/mcp/shift', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list',
    ])->assertOk()->json('result.tools');
    expect(collect($tools)->pluck('name'))
        ->toContain('list_task_error_occurrences', 'draft_task_thread_comment', 'publish_task_thread_comment')
        ->not->toContain('add_task_thread_comment');
    $publishTool = collect($tools)->firstWhere('name', 'publish_task_thread_comment');
    $draftTool = collect($tools)->firstWhere('name', 'draft_task_thread_comment');
    expect($publishTool['description'])->toContain('immediately', 'explicit', 'draft_task_thread_comment')
        ->and($draftTool['description'])->toContain('default', 'no notifications');
    if (in_array('mcp:write', $scopes, true)) {
        Illuminate\Support\Facades\Notification::fake();

        foreach (['draft_task_thread_comment' => true, 'publish_task_thread_comment' => false] as $name => $isDraft) {
            $this->postJson('/mcp/shift', [
                'jsonrpc' => '2.0', 'id' => $isDraft ? 4 : 5, 'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => [
                    'task_id' => $task->id, 'content' => '<p>OAuth reply.</p>', 'audience' => 'team',
                ]],
            ])->assertOk()->assertJsonPath('result.structuredContent.thread.is_draft', $isDraft);
        }
    }

    $eventTool = collect($tools)->firstWhere('name', 'list_task_error_occurrences');
    expect($eventTool['annotations']['readOnlyHint'])->toBeTrue();

    $this->postJson('/mcp/shift', [
        'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call',
        'params' => ['name' => 'list_task_error_occurrences', 'arguments' => ['task_id' => $task->id]],
    ])->assertOk()->assertJsonPath('result.structuredContent.occurrences.0.message', 'OAuth diagnostic event');

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => $tokenResponse->json('refresh_token'),
        'resource' => 'https://shift.test/mcp/shift',
    ])
        ->assertOk()
        ->assertJsonStructure(['access_token', 'refresh_token']);
})->with([
    'read only' => [['mcp:read']],
    'read and write' => [['mcp:read', 'mcp:write']],
]);

test('rejects authorization and token requests for another resource', function () {
    $user = User::factory()->create();
    $clientId = registerMcpOAuthClient();

    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:43123/callback',
        'response_type' => 'code',
        'scope' => 'mcp:read',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('a', 64), true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'resource' => 'https://another.example/mcp',
    ]))
        ->assertBadRequest()
        ->assertJsonPath('error', 'invalid_target');

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => 'not-a-token',
    ])
        ->assertBadRequest()
        ->assertJsonPath('error', 'invalid_target');
});

test('logs only the OAuth error code, status and fixed reason for rejected refreshes', function (array $resource, string $error, string $reason) {
    $clientId = registerMcpOAuthClient();
    Log::spy();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => 'synthetic-invalid-token',
        ...$resource,
    ])->assertBadRequest()->assertJsonPath('error', $error);

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('SHIFT MCP OAuth refresh rejected', ['error' => $error, 'status' => 400, 'reason' => $reason]);
})->with([
    'missing resource' => [[], 'invalid_target', 'resource_missing'],
    'invalid token' => [['resource' => 'https://shift.test/mcp/shift'], 'invalid_grant', 'refresh_token_decryption_failed'],
]);

test('sends guests to registration when an OAuth client asks to create an account', function (string $mode, string $destination) {
    config(['shift.registration_mode' => $mode]);
    $query = http_build_query([
        'client_id' => registerMcpOAuthClient(),
        'redirect_uri' => 'http://127.0.0.1:43123/callback',
        'response_type' => 'code',
        'scope' => 'mcp:read',
        'state' => 'oauth-state',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'resource' => 'https://shift.test/mcp/shift',
        'prompt' => 'create',
    ]);

    $this->get('/oauth/authorize?'.$query)->assertRedirect(route($destination));
})->with([
    'open registration' => ['open', 'register'],
    'invite-only registration' => ['invite_only', 'login'],
]);

test('sends guests to login for ordinary OAuth authorization', function () {
    $query = http_build_query([
        'client_id' => registerMcpOAuthClient(),
        'redirect_uri' => 'http://127.0.0.1:43123/callback',
        'response_type' => 'code',
        'resource' => 'https://shift.test/mcp/shift',
    ]);

    $this->get('/oauth/authorize?'.$query)->assertRedirect(route('login'));
});

test('returns newly registered users to the OAuth authorization they started', function () {
    $authorizeUrl = 'https://shift.test/oauth/authorize?client_id=desktop&prompt=create';

    $this->withSession(['url.intended' => $authorizeUrl])
        ->post('/register', [
            'name' => 'Desktop User',
            'email' => 'desktop-user@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])
        ->assertRedirect($authorizeUrl);

    $this->assertAuthenticated();
});
