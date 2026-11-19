<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Studio\LogDrains\LogDrainBuffer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * A destination of Studio > Log drains.
 *
 * `settings` holds what is not secret (URL, bucket, labels...). The secrets
 * (token, password, DSN, access keys) are one JSON object encrypted with the
 * application key in `secrets`: they are hidden from serialization and no
 * response ever carries them, only the names of those that are set.
 *
 * @property int $id
 * @property string $name
 * @property string $type
 * @property bool $enabled
 * @property list<string> $sources
 * @property string $min_level
 * @property array<string, mixed> $settings
 * @property int $cursor_id
 * @property ?Carbon $last_attempt_at
 * @property ?Carbon $last_success_at
 * @property ?Carbon $next_attempt_at
 * @property ?string $last_error
 * @property int $consecutive_failures
 * @property int $delivered_total
 * @property int $dropped_total
 */
class LogDrain extends Model
{
    public const TYPES = ['http', 'loki', 'sentry', 's3'];

    public const SOURCES = ['application', 'activity', 'auth'];

    protected $table = 'log_drains';

    protected $fillable = [
        'name', 'type', 'enabled', 'sources', 'min_level', 'settings', 'cursor_id',
        'last_attempt_at', 'last_success_at', 'next_attempt_at', 'last_error',
        'consecutive_failures', 'delivered_total', 'dropped_total',
    ];

    protected $hidden = ['secrets'];

    public function getConnectionName(): ?string
    {
        return config('studio.log_drains.connection') ?: parent::getConnectionName();
    }

    protected static function booted(): void
    {
        // The cursor and the books change at every delivery: only what the
        // thresholds are made of drops the caches.
        static::saved(static function (LogDrain $drain): void {
            if ($drain->wasRecentlyCreated || $drain->wasChanged(['enabled', 'sources', 'min_level', 'type'])) {
                LogDrainBuffer::forgetActive();
            }
        });
        static::deleted(static fn () => LogDrainBuffer::forgetActive());
    }

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'sources' => 'array',
            'settings' => 'array',
            'cursor_id' => 'integer',
            'consecutive_failures' => 'integer',
            'delivered_total' => 'integer',
            'dropped_total' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function secretValues(): array
    {
        $blob = $this->attributes['secrets'] ?? null;

        if (! is_string($blob) || $blob === '') {
            return [];
        }

        try {
            $values = json_decode(Crypt::decryptString($blob), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }

        return is_array($values) ? array_map('strval', array_filter($values, 'is_scalar')) : [];
    }

    /**
     * @param  array<string, string>  $values
     */
    public function setSecretValues(array $values): void
    {
        $values = array_filter($values, static fn (string $value): bool => $value !== '');

        $this->attributes['secrets'] = $values === []
            ? null
            : Crypt::encryptString(json_encode($values, JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    public function configuredSecrets(): array
    {
        return array_keys($this->secretValues());
    }
}
