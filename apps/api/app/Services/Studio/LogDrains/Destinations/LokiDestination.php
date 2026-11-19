<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains\Destinations;

use Illuminate\Support\Str;

/**
 * Grafana Loki push API. One stream per (source, level) with the labels
 * `app`, `env`, `source` and `level`; every line is the JSON of the event.
 * Authentication: none, basic (username, secret password) or bearer (secret
 * token); an optional tenant goes in X-Scope-OrgID.
 */
final class LokiDestination extends HttpDestination
{
    private const PATH = '/loki/api/v1/push';

    public function send(array $events): void
    {
        $url = $this->pushUrl();
        $request = $this->request($url);

        $auth = $this->setting('auth', 'none');

        if ($auth === 'basic') {
            $request = $request->withBasicAuth($this->setting('username'), $this->secret('password'));
        } elseif ($auth === 'bearer') {
            $request = $request->withToken($this->secret('token'));
        }

        if (($tenant = $this->setting('tenant_id')) !== '') {
            $request = $request->withHeaders(['X-Scope-OrgID' => $tenant]);
        }

        $streams = [];

        foreach ($events as $event) {
            $key = $event['source']."\0".$event['level'];
            $streams[$key]['stream'] ??= [
                'app' => $this->label($event['app']),
                'env' => $this->label($event['env']),
                'source' => $this->label($event['source']),
                'level' => $this->label($event['level']),
            ];
            $streams[$key]['values'][] = [$event['timestamp_ns'], (string) json_encode([
                'message' => $event['message'],
                'context' => $event['context'],
                'level' => $event['level'],
                'source' => $event['source'],
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        }

        foreach ($streams as &$stream) {
            usort($stream['values'], static fn (array $a, array $b): int => strcmp(str_pad($a[0], 20, '0', STR_PAD_LEFT), str_pad($b[0], 20, '0', STR_PAD_LEFT)));
        }

        $this->perform(fn ($pending) => $pending->asJson()->post($url, ['streams' => array_values($streams)]), $request);
    }

    private function pushUrl(): string
    {
        $url = rtrim($this->setting('url'), '/');

        return str_ends_with($url, self::PATH) ? $url : $url.self::PATH;
    }

    private function label(string $value): string
    {
        $value = Str::limit(preg_replace('/[^A-Za-z0-9._:-]+/', '_', $value) ?? '', 60, '');

        return $value === '' ? 'unknown' : $value;
    }
}
