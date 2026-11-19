<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains\Destinations;

use App\Models\LogDrain;
use App\Services\Studio\LogDrains\DeliveryFailed;
use App\Services\Studio\LogDrains\Destination;
use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\LogDrainDisks;
use App\Services\Studio\LogDrains\UnsafeDestination;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Newline-delimited JSON, gzip compressed, one file per source and per
 * delivery: logs/{source}/{Y/m/d/H}/{uuid}.ndjson.gz (UTC), written through
 * the Flysystem S3 adapter to any S3-compatible bucket.
 */
final class S3Destination implements Destination
{
    public function __construct(
        private readonly LogDrain $drain,
        private readonly DestinationGuard $guard,
        private readonly LogDrainDisks $disks,
    ) {}

    public function batchSize(): int
    {
        return max(1, (int) config('studio.log_drains.batch_size', 500));
    }

    public function send(array $events): void
    {
        $settings = $this->drain->settings;
        $secrets = $this->drain->secretValues();
        $endpoint = trim((string) ($settings['endpoint'] ?? ''));

        $checked = null;

        if ($endpoint !== '') {
            try {
                $checked = $this->guard->check($endpoint);
            } catch (UnsafeDestination $e) {
                throw new DeliveryFailed('The destination is refused ('.$e->reason.').');
            }
        }

        $timeout = max(1, (int) config('studio.log_drains.timeout', 5));
        $config = array_filter([
            'driver' => 's3',
            'key' => $secrets['key'] ?? '',
            'secret' => $secrets['secret'] ?? '',
            'region' => (string) ($settings['region'] ?? ''),
            'bucket' => (string) ($settings['bucket'] ?? ''),
            'endpoint' => $endpoint,
            // A custom endpoint is always path-style: with virtual hosting the SDK would
            // call {bucket}.{host}, a host that the guard did not check.
            'use_path_style_endpoint' => $endpoint !== '' || (bool) ($settings['path_style'] ?? false),
            'throw' => true,
            'retries' => 1,
            'http' => ['timeout' => $timeout, 'connect_timeout' => $timeout, 'allow_redirects' => false],
        ], static fn (mixed $value): bool => $value !== '');

        // The validated address is pinned for the call (curl handler of the SDK, as for
        // the HTTP destinations), so a second DNS answer cannot change the target. When
        // the SDK runs on another handler than curl the option is ignored and the
        // DNS-rebinding window between the check and the call remains.
        if ($checked !== null && ($pin = $this->guard->pinnedAddress($checked)) !== null && defined('CURLOPT_RESOLVE')) {
            $config['http']['curl'] = [CURLOPT_RESOLVE => $pin];
        }

        $disk = $this->disks->s3($config);
        $now = Carbon::now('UTC');

        $bySource = [];

        foreach ($events as $event) {
            $bySource[$event['source']][] = $event;
        }

        $written = 0;

        foreach ($bySource as $source => $group) {
            $lines = array_map(static fn (array $event): string => (string) json_encode([
                'timestamp' => $event['timestamp'],
                'source' => $event['source'],
                'level' => $event['level'],
                'message' => $event['message'],
                'context' => $event['context'],
                'app' => $event['app'],
                'env' => $event['env'],
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $group);

            $path = 'logs/'.$source.'/'.$now->format('Y/m/d/H').'/'.Str::uuid().'.ndjson.gz';

            try {
                $ok = $disk->put($path, (string) gzencode(implode("\n", $lines)."\n"));
            } catch (Throwable $e) {
                throw new DeliveryFailed('S3 write failed: '.$this->shorten($e->getMessage(), $secrets), true, $written);
            }

            if ($ok === false) {
                throw new DeliveryFailed('S3 write failed.', true, $written);
            }

            $written += count($group);
        }
    }

    /**
     * @param  array<string, string>  $secrets
     */
    private function shorten(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            $text = str_replace($secret, '***', $text);
        }

        $text = trim((string) preg_replace('/\s+/', ' ', mb_scrub($text, 'UTF-8')));

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 200).'…' : $text;
    }
}
