<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Data;

/**
 * Validated input of a create / update, as the actions receive it. A null
 * property means "not given" on an update (the current value is kept);
 * `headers` and `timeout_seconds` distinguish "not given" (absent from
 * `$given`) from "cleared" (null).
 */
final class WebhookData
{
    /**
     * @param  list<string>|null  $events
     * @param  array<string, string>|null  $headers
     * @param  list<string>  $given  keys present in the input
     */
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $table = null,
        public readonly ?array $events = null,
        public readonly ?string $url = null,
        public readonly ?string $secret = null,
        public readonly ?bool $enabled = null,
        public readonly ?array $headers = null,
        public readonly ?int $timeoutSeconds = null,
        public readonly array $given = [],
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated request data (API field names)
     */
    public static function fromValidated(array $input): self
    {
        $events = array_key_exists('events', $input)
            ? array_values(array_unique(array_map(static fn (mixed $event): string => strtolower((string) $event), (array) $input['events'])))
            : null;

        $headers = null;

        if (is_array($input['headers'] ?? null)) {
            $headers = [];

            foreach ($input['headers'] as $name => $value) {
                $headers[(string) $name] = (string) $value;
            }
        }

        return new self(
            name: isset($input['name']) ? (string) $input['name'] : null,
            table: isset($input['table']) ? (string) $input['table'] : null,
            events: $events,
            url: isset($input['url']) ? (string) $input['url'] : null,
            secret: isset($input['secret']) ? (string) $input['secret'] : null,
            enabled: isset($input['enabled']) ? (bool) $input['enabled'] : null,
            headers: $headers,
            timeoutSeconds: isset($input['timeout_seconds']) ? (int) $input['timeout_seconds'] : null,
            given: array_keys($input),
        );
    }

    public function has(string $key): bool
    {
        return in_array($key, $this->given, true);
    }
}
