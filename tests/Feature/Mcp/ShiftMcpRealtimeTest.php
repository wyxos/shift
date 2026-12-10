<?php

use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;

beforeEach(function (): void {
    config([
        'app.url' => 'https://shift.test',
        'shift_mcp.issuer' => 'https://shift.test',
        'shift_mcp.resource' => 'https://shift.test/mcp/shift',
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'public-key',
        'broadcasting.connections.reverb.secret' => 'private-server-secret',
        'broadcasting.connections.reverb.app_id' => 'app-id',
        'broadcasting.connections.reverb.options.host' => 'realtime.example.com',
        'broadcasting.connections.reverb.options.port' => 443,
        'broadcasting.connections.reverb.options.scheme' => 'https',
        'reverb.apps.apps.0.key' => null,
    ]);

    // Channels register on the driver resolved at boot, so re-register them on the configured Reverb driver.
    app(BroadcastManager::class)->purge();
    require base_path('routes/channels.php');
});

test('returns live notification connection details for the signed-in user', function () {
    $user = User::factory()->create(['name' => 'Desk User', 'email' => 'desk@example.com']);
    $token = issueMcpOAuthTokens($user, 'mcp:read')['access_token'];

    $this->withToken($token)
        ->getJson('/mcp/realtime')
        ->assertOk()
        ->assertExactJson([
            'user' => ['id' => $user->id, 'name' => 'Desk User', 'email' => 'desk@example.com'],
            'realtime' => [
                'broadcaster' => 'reverb',
                'key' => 'public-key',
                'ws_host' => 'realtime.example.com',
                'ws_port' => 443,
                'scheme' => 'https',
                'channel' => 'private-App.Models.User.'.$user->id,
                'auth_endpoint' => 'https://shift.test/mcp/broadcasting/auth',
            ],
        ])
        ->assertDontSee('private-server-secret');
});

test('omits live connection details when broadcasting does not use Reverb', function () {
    $token = issueMcpOAuthTokens(User::factory()->create(), 'mcp:read')['access_token'];
    config(['broadcasting.default' => 'log']);

    $this->withToken($token)
        ->getJson('/mcp/realtime')
        ->assertOk()
        ->assertJsonPath('realtime', null);
});

test('authorizes only the signed-in user notification channel', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $token = issueMcpOAuthTokens($user, 'mcp:read')['access_token'];
    auth()->forgetGuards();

    $this->withToken($token)
        ->postJson('/mcp/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-App.Models.User.'.$user->id,
        ])
        ->assertOk()
        ->assertJsonStructure(['auth']);

    auth()->forgetGuards();

    $this->withToken($token)
        ->postJson('/mcp/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-App.Models.User.'.$other->id,
        ])
        ->assertForbidden();
});

test('rejects live notification requests without a valid read token', function () {
    $this->getJson('/mcp/realtime')->assertUnauthorized();
    $this->postJson('/mcp/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => 'private-App.Models.User.1',
    ])->assertUnauthorized();

    $writeOnly = issueMcpOAuthTokens(User::factory()->create(), 'mcp:write')['access_token'];
    auth()->forgetGuards();

    $this->withToken($writeOnly)->getJson('/mcp/realtime')->assertForbidden();
});
