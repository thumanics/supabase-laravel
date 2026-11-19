<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Models\PlatformSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Maintenance mode of the platform, set from Studio > Modules de la
 * plateforme. Laravel's `artisan down` would lock the administrators out too:
 * this one is evaluated on every API request (EnforceMaintenance) from a
 * single `platform_settings` row (`maintenance`, JSON, cached by
 * PlatformSettings), so it needs neither a scheduler nor a restart.
 *
 * - on: `enabled`, switched by an administrator;
 * - announced: `scheduled_at` in the future, shown to everyone as a banner;
 *   at that instant the maintenance is on by itself, until `until` when one
 *   is set (otherwise until an administrator switches it off);
 * - `until`: the planned end, sent as Retry-After. A maintenance switched on
 *   by hand stays on after it: only an administrator ends it.
 *
 * Whatever goes wrong while reading leaves the maintenance off.
 */
class MaintenanceMode
{
    public const ROW = 'maintenance';

    /** @var list<string> */
    public const LOCALES = ['fr', 'en', 'pt'];

    public function __construct(private readonly PlatformSettings $settings) {}

    /**
     * The stored state, normalised.
     *
     * @return array{enabled: bool, text: ?string, messages: array<string, ?string>, until: ?CarbonImmutable, scheduled_at: ?CarbonImmutable}
     */
    public function state(): array
    {
        $raw = [];

        try {
            $stored = $this->settings->rows()[self::ROW] ?? null;
            $decoded = is_string($stored) ? json_decode($stored, true) : null;
            $raw = is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            $raw = [];
        }

        $messages = [];
        foreach (self::LOCALES as $locale) {
            $messages[$locale] = $this->clean($raw['messages'][$locale] ?? null);
        }

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'text' => $this->clean($raw['text'] ?? null),
            'messages' => $messages,
            'until' => $this->date($raw['until'] ?? null),
            'scheduled_at' => $this->date($raw['scheduled_at'] ?? null),
        ];
    }

    /**
     * Is the maintenance on at this instant (by hand, or because the
     * announced start has come and the end has not)?
     */
    public function active(?CarbonInterface $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        $state = $this->state();

        if ($state['enabled']) {
            return true;
        }

        return $state['scheduled_at'] !== null
            && $now->greaterThanOrEqualTo($state['scheduled_at'])
            && ($state['until'] === null || $now->lessThan($state['until']));
    }

    /**
     * Announced and not started yet.
     */
    public function pending(?CarbonInterface $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        $state = $this->state();

        return ! $state['enabled'] && $state['scheduled_at'] !== null && $now->lessThan($state['scheduled_at']);
    }

    public function until(): ?CarbonImmutable
    {
        return $this->state()['until'];
    }

    /**
     * Seconds to wait before trying again, when an end time is known.
     */
    public function retryAfter(?CarbonInterface $now = null): ?int
    {
        $now ??= CarbonImmutable::now();
        $until = $this->until();

        return $until !== null && $until->greaterThan($now)
            ? max(1, (int) ceil($now->diffInSeconds($until, true)))
            : null;
    }

    /**
     * The text for a locale: its own message, else the free text, else another
     * language, else the default one.
     */
    public function message(string $locale): string
    {
        return $this->messageOf($this->state(), $locale);
    }

    /**
     * What `/api/settings` tells everyone. Nothing but `active: false` while
     * no maintenance is on or announced.
     *
     * @return array{active: bool, message: ?string, until: ?string, scheduled_at: ?string}
     */
    public function publicState(string $locale): array
    {
        $now = CarbonImmutable::now();
        $state = $this->state();
        $active = $this->active($now);

        if (! $active && ! $this->pending($now)) {
            return ['active' => false, 'message' => null, 'until' => null, 'scheduled_at' => null];
        }

        return [
            'active' => $active,
            'message' => $this->messageOf($state, $locale),
            'until' => $state['until']?->toIso8601String(),
            'scheduled_at' => $state['scheduled_at']?->toIso8601String(),
        ];
    }

    /**
     * The studio card: the stored values as they are, and what is in force.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $state = $this->state();
        $now = CarbonImmutable::now();

        return [
            'enabled' => $state['enabled'],
            'active' => $this->active($now),
            'pending' => $this->pending($now),
            'message' => $state['text'],
            'messages' => $state['messages'],
            'until' => $state['until']?->toIso8601String(),
            'scheduled_at' => $state['scheduled_at']?->toIso8601String(),
        ];
    }

    /**
     * Stores the whole state. A switch-off also drops an announced start that
     * has passed (that window is over).
     *
     * @param  array{enabled: bool, message?: ?string, messages?: array<string, ?string>, until?: ?string, scheduled_at?: ?string}  $data
     */
    public function update(array $data, ?int $updatedBy = null): void
    {
        $until = $this->date($data['until'] ?? null);
        $scheduledAt = $this->date($data['scheduled_at'] ?? null);
        $enabled = (bool) $data['enabled'];

        if (! $enabled && $scheduledAt !== null && $scheduledAt->lessThanOrEqualTo(CarbonImmutable::now())) {
            $scheduledAt = null;
        }

        $messages = [];
        foreach (self::LOCALES as $locale) {
            $messages[$locale] = $this->clean($data['messages'][$locale] ?? null);
        }

        PlatformSetting::query()->updateOrCreate(
            ['key' => self::ROW],
            ['value' => (string) json_encode([
                'enabled' => $enabled,
                'text' => $this->clean($data['message'] ?? null),
                'messages' => $messages,
                'until' => $until?->toIso8601String(),
                'scheduled_at' => $scheduledAt?->toIso8601String(),
            ]), 'updated_by' => $updatedBy],
        );

        $this->settings->flush();
    }

    /**
     * The language of a request: the first two letters of Accept-Language
     * when it is one of ours (like SetLocale), English otherwise.
     */
    public static function localeOf(?string $acceptLanguage): string
    {
        $locale = substr((string) $acceptLanguage, 0, 2);

        return in_array($locale, self::LOCALES, true) ? $locale : 'en';
    }

    /**
     * @param  array{text: ?string, messages: array<string, ?string>}  $state
     */
    private function messageOf(array $state, string $locale): string
    {
        $candidates = [$state['messages'][$locale] ?? null, $state['text']];
        foreach (self::LOCALES as $other) {
            $candidates[] = $state['messages'][$other];
        }

        foreach ($candidates as $candidate) {
            if ($candidate !== null) {
                return $candidate;
            }
        }

        return (string) __('studio.maintenance_default', [], $locale);
    }

    private function clean(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
