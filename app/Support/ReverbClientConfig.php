<?php

namespace App\Support;

class ReverbClientConfig
{
    /**
     * Public Reverb connection settings for external clients, or null when Reverb is not configured.
     *
     * @return array{broadcaster: string, key: string, ws_host: string, ws_port: int, scheme: string}|null
     */
    public static function resolve(): ?array
    {
        $key = config('reverb.apps.apps.0.key') ?: config('broadcasting.connections.reverb.key');

        if (! is_string($key) || $key === '') {
            return null;
        }

        $reverbOptions = config('reverb.apps.apps.0.options', []);
        $broadcastOptions = config('broadcasting.connections.reverb.options', []);
        $appUrlHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        $host = data_get($reverbOptions, 'host')
            ?: data_get($broadcastOptions, 'host')
            ?: $appUrlHost
            ?: 'localhost';
        $port = data_get($reverbOptions, 'port')
            ?: data_get($broadcastOptions, 'port')
            ?: 443;
        $scheme = data_get($reverbOptions, 'scheme')
            ?: data_get($broadcastOptions, 'scheme')
            ?: 'https';

        return [
            'broadcaster' => 'reverb',
            'key' => $key,
            'ws_host' => (string) $host,
            'ws_port' => (int) $port,
            'scheme' => (string) $scheme,
        ];
    }
}
