<?php

use Symfony\Component\Process\Process;

function probeTestBootstrap(array $environment): array
{
    $root = dirname(__DIR__, 2);
    $script = <<<'PHP'
        $configuration = simplexml_load_file('phpunit.xml');
        require (string) $configuration['bootstrap'];
        $app = require 'bootstrap/app.php';
        (new Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables)->bootstrap($app);
        (new Illuminate\Foundation\Bootstrap\LoadConfiguration)->bootstrap($app);
        $key = getenv('APP_KEY');
        $decoded = is_string($key) && str_starts_with($key, 'base64:')
            ? base64_decode(substr($key, 7), true) : false;
        echo json_encode([
            'valid' => is_string($decoded) && strlen($decoded) === 32,
            'consistent' => $key === ($_ENV['APP_KEY'] ?? null) && $key === ($_SERVER['APP_KEY'] ?? null),
            'previous_keys_empty' => getenv('APP_PREVIOUS_KEYS') === ''
                && ($_ENV['APP_PREVIOUS_KEYS'] ?? null) === '' && ($_SERVER['APP_PREVIOUS_KEYS'] ?? null) === '',
            'booted_key_matches' => is_string($key) && hash_equals($key, (string) $app['config']->get('app.key')),
            'booted_previous_keys_empty' => $app['config']->get('app.previous_keys') === [],
            'fingerprint' => hash('sha256', (string) $key),
        ], JSON_THROW_ON_ERROR);
        PHP;

    $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script], $root, $environment);
    $process->mustRun();

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

it('provides an isolated encryption key to every test environment source', function (array $environment) {
    $probe = probeTestBootstrap($environment);

    expect($probe['valid'])->toBeTrue()
        ->and($probe['consistent'])->toBeTrue()
        ->and($probe['previous_keys_empty'])->toBeTrue()
        ->and($probe['booted_key_matches'])->toBeTrue()
        ->and($probe['booted_previous_keys_empty'])->toBeTrue();
})->with([
    'no inherited keys' => [['APP_KEY' => false, 'APP_PREVIOUS_KEYS' => false]],
    'inherited keys' => [['APP_KEY' => 'inherited-key', 'APP_PREVIOUS_KEYS' => 'inherited-previous-key']],
]);

it('uses a different encryption key for independent test processes', function () {
    $environment = ['APP_KEY' => 'inherited-key'];

    expect(probeTestBootstrap($environment)['fingerprint'])
        ->not->toBe(probeTestBootstrap($environment)['fingerprint']);
});

it('isolates test encryption from an inherited configuration cache', function () {
    $cache = tempnam(sys_get_temp_dir(), 'shift-test-config-');

    try {
        file_put_contents($cache, "<?php return ['app' => ['key' => 'cached-key', 'previous_keys' => ['cached-previous-key']]];");
        $probe = probeTestBootstrap(['APP_CONFIG_CACHE' => $cache]);

        expect($probe['booted_key_matches'])->toBeTrue()
            ->and($probe['booted_previous_keys_empty'])->toBeTrue();
    } finally {
        unlink($cache);
    }
});
