<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains\Destinations;

use App\Services\Studio\LogDrains\DeliveryFailed;
use Illuminate\Support\Str;

/**
 * Sentry, errors only (level error and above), without the SDK: one
 * envelope per event POSTed to {dsn host}/api/{project}/envelope/ with the
 * DSN public key in X-Sentry-Auth. The DSN is a secret (`dsn`). One request
 * per event, hence a small batch; events taken before a failure are not sent
 * again.
 */
final class SentryDestination extends HttpDestination
{
    private const MIN_LEVEL = 400;

    private const BATCH = 50;

    public function batchSize(): int
    {
        return min(self::BATCH, parent::batchSize());
    }

    /**
     * @return array{url: string, key: string}|null
     */
    public static function parseDsn(string $dsn): ?array
    {
        $parts = parse_url(trim($dsn));

        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host']) || empty($parts['user']) || empty($parts['path'])) {
            return null;
        }

        $segments = explode('/', trim($parts['path'], '/'));
        $project = array_pop($segments);

        if ($project === '' || ! ctype_digit($project)) {
            return null;
        }

        $prefix = $segments === [] ? '' : '/'.implode('/', $segments);
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return ['url' => $origin.$prefix.'/api/'.$project.'/envelope/', 'key' => rawurldecode($parts['user'])];
    }

    public function send(array $events): void
    {
        $dsn = self::parseDsn($this->secret('dsn'));

        if ($dsn === null) {
            throw new DeliveryFailed('The Sentry DSN is not valid.');
        }

        $sent = 0;

        foreach ($events as $event) {
            if ($event['level_value'] < self::MIN_LEVEL) {
                $sent++;

                continue;
            }

            try {
                $request = $this->request($dsn['url'])->withHeaders([
                    'X-Sentry-Auth' => 'Sentry sentry_version=7, sentry_client=studio-log-drain/1.0, sentry_key='.$dsn['key'],
                ])->withBody($this->envelope($event), 'application/x-sentry-envelope');

                $this->perform(fn ($pending) => $pending->post($dsn['url']), $request);
            } catch (DeliveryFailed $e) {
                throw new DeliveryFailed($e->getMessage(), $e->retryable, $sent);
            }

            $sent++;
        }
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function envelope(array $event): string
    {
        $id = str_replace('-', '', (string) Str::uuid());
        $flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES;
        $context = (array) $event['context'];
        $exception = $context['exception'] ?? null;
        unset($context['exception']);

        $body = [
            'event_id' => $id,
            'timestamp' => $event['timestamp'],
            'level' => $event['level_value'] >= 550 ? 'fatal' : 'error',
            'platform' => 'php',
            'logger' => (string) ($context['channel'] ?? 'laravel'),
            'message' => ['formatted' => $event['message']],
            'environment' => $event['env'],
            'server_name' => $event['app'],
            'extra' => $context,
        ];

        if (is_array($exception) && isset($exception['class'])) {
            $body['exception'] = ['values' => [[
                'type' => (string) $exception['class'],
                'value' => (string) ($exception['message'] ?? ''),
                'stacktrace' => ['frames' => $this->frames($exception)],
            ]]];
        }

        return json_encode(['event_id' => $id, 'sent_at' => $event['timestamp']], $flags)."\n"
            .json_encode(['type' => 'event'], $flags)."\n"
            .json_encode($body, $flags);
    }

    /**
     * Sentry wants the oldest frame first.
     *
     * @param  array<array-key, mixed>  $exception
     * @return list<array{filename: string, lineno: int, function?: string}>
     */
    private function frames(array $exception): array
    {
        $frames = [];

        foreach ((array) ($exception['trace'] ?? []) as $line) {
            if (is_string($line) && preg_match('/^(.*):(\d+) ?(.*)$/', $line, $m) === 1) {
                $frames[] = ['filename' => $m[1], 'lineno' => (int) $m[2]] + ($m[3] !== '' ? ['function' => $m[3]] : []);
            }
        }

        $frames = array_reverse($frames);
        $frames[] = ['filename' => (string) ($exception['file'] ?? ''), 'lineno' => (int) ($exception['line'] ?? 0)];

        return $frames;
    }
}
