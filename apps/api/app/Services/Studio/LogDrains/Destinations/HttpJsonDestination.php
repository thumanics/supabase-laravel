<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains\Destinations;

/**
 * POST of a JSON array of events to a URL, with an optional header (name in
 * the settings, value a secret: Authorization, X-Api-Key...).
 */
final class HttpJsonDestination extends HttpDestination
{
    public function send(array $events): void
    {
        $request = $this->request($this->setting('url'));

        $name = $this->setting('header_name');

        if ($name !== '' && $this->secret('header_value') !== '') {
            $request = $request->withHeaders([$name => $this->secret('header_value')]);
        }

        $payload = array_map(static fn (array $event): array => [
            'timestamp' => $event['timestamp'],
            'source' => $event['source'],
            'level' => $event['level'],
            'message' => $event['message'],
            'context' => $event['context'],
            'app' => $event['app'],
            'env' => $event['env'],
        ], $events);

        $this->perform(fn ($pending) => $pending->asJson()->post($this->setting('url'), $payload), $request);
    }
}
