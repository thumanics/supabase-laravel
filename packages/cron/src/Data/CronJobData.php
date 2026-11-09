<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Data;

/**
 * Validated definition of a scheduled job, between the Form Requests and the
 * actions. A null field in an update means "unchanged"; `$present` lists the
 * fields the request carried.
 */
final class CronJobData
{
    /**
     * @param  array<string, mixed>|null  $arguments
     * @param  list<string>  $present
     */
    public function __construct(
        public readonly ?string $name,
        public readonly ?string $schedule,
        public readonly ?string $type,
        public readonly ?string $target,
        public readonly ?array $arguments,
        public readonly ?string $timezone,
        public readonly ?bool $active,
        public readonly ?string $description,
        public readonly array $present = [],
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        $arguments = $validated['arguments'] ?? null;

        return new self(
            name: isset($validated['name']) ? (string) $validated['name'] : null,
            schedule: isset($validated['schedule']) ? trim((string) $validated['schedule']) : null,
            type: isset($validated['type']) ? (string) $validated['type'] : null,
            target: isset($validated['target']) ? ltrim((string) $validated['target'], '\\') : null,
            arguments: is_array($arguments) ? $arguments : null,
            timezone: isset($validated['timezone']) ? (string) $validated['timezone'] : null,
            active: array_key_exists('active', $validated) && $validated['active'] !== null ? (bool) $validated['active'] : null,
            description: isset($validated['description']) ? (string) $validated['description'] : null,
            present: array_keys($validated),
        );
    }

    public function has(string $field): bool
    {
        return in_array($field, $this->present, true);
    }

    /**
     * Attributes for the model: every field the request carried.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach (['name', 'schedule', 'type', 'target', 'arguments', 'timezone', 'active', 'description'] as $field) {
            if ($this->has($field)) {
                $attributes[$field] = $this->{$field};
            }
        }

        return $attributes;
    }
}
