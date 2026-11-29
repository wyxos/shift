<?php

it('decrypts test data after refreshing the application in the same process', function () {
    $key = config('app.key');
    $encrypted = app('encrypter')->encryptString('synthetic test payload');

    $this->refreshApplication();

    expect(hash_equals($key, config('app.key')))->toBeTrue()
        ->and(config('app.previous_keys'))->toBeEmpty()
        ->and(app('encrypter')->decryptString($encrypted))->toBe('synthetic test payload');
});
