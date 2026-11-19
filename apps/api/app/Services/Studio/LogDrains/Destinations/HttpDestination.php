<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains\Destinations;

use App\Models\LogDrain;
use App\Services\Studio\LogDrains\DeliveryFailed;
use App\Services\Studio\LogDrains\Destination;
use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\UnsafeDestination;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The common part of the destinations reached over HTTP: the address is
 * checked by DestinationGuard at every delivery, the validated address is
 * pinned, redirects are not followed, the timeout is
 * studio.log_drains.timeout seconds.
 */
abstract class HttpDestination implements Destination
{
    /** @var array<string, string> */
    protected array $secrets;

    public function __construct(protected readonly LogDrain $drain, protected readonly DestinationGuard $guard)
    {
        $this->secrets = $drain->secretValues();
    }

    public function batchSize(): int
    {
        return max(1, (int) config('studio.log_drains.batch_size', 500));
    }

    protected function setting(string $key, string $default = ''): string
    {
        $value = $this->drain->settings[$key] ?? $default;

        return is_scalar($value) ? (string) $value : $default;
    }

    protected function secret(string $key): string
    {
        return $this->secrets[$key] ?? '';
    }

    /**
     * @throws DeliveryFailed
     */
    protected function request(string $url): PendingRequest
    {
        try {
            $checked = $this->guard->check($url);
        } catch (UnsafeDestination $e) {
            throw new DeliveryFailed('The destination is refused ('.$e->reason.').');
        }

        $timeout = max(1, (int) config('studio.log_drains.timeout', 5));
        $options = ['allow_redirects' => false];

        if (($pin = $this->guard->pinnedAddress($checked)) !== null && defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => $pin];
        }

        return Http::timeout($timeout)->connectTimeout($timeout)->withoutRedirecting()->withOptions($options);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws DeliveryFailed
     */
    protected function perform(callable $call, PendingRequest $request): Response
    {
        try {
            $response = $call($request);
        } catch (ConnectionException $e) {
            throw new DeliveryFailed('Connection failed: '.$this->shorten($e->getMessage()));
        } catch (Throwable $e) {
            throw new DeliveryFailed('Request failed: '.$this->shorten($e->getMessage()));
        }

        if ($response->successful()) {
            return $response;
        }

        $status = $response->status();
        // Only a payload the destination rejects for good is dropped; credentials,
        // address or quota problems keep the batch for the next try.
        $retryable = ! in_array($status, [400, 413, 422], true);

        throw new DeliveryFailed("HTTP {$status}: ".$this->shorten($response->body()), $retryable);
    }

    protected function shorten(string $text): string
    {
        foreach ($this->secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }

        $text = trim((string) preg_replace('/\s+/', ' ', mb_scrub($text, 'UTF-8')));

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 200).'…' : $text;
    }
}
