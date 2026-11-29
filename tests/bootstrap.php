<?php

use Illuminate\Encryption\Encrypter;

require_once __DIR__.'/../vendor/autoload.php';

// Keep one disposable key across application refreshes within this test process.
$key = 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'));

$environment = [
    'APP_KEY' => $key,
    'APP_PREVIOUS_KEYS' => '',
    'APP_CONFIG_CACHE' => sys_get_temp_dir().'/shift-test-config-'.bin2hex(random_bytes(16)).'.php',
];

foreach ($environment as $name => $value) {
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
    putenv($name.'='.$value);
}
