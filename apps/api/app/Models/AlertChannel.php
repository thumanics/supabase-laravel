<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * A notification channel of Studio > Alerts.
 *
 * `settings` is what may be shown (e-mail recipients, phone numbers, the
 * webhook preset and host). The secrets (the webhook URL, whose path often
 * is the token, and an optional header value) are one JSON object encrypted
 * with the application key in `secrets`: hidden from serialization, never
 * returned, only the names of those that are set.
 *
 * @property int $id
 * @property string $name
 * @property string $type
 * @property bool $enabled
 * @property array<string, mixed> $settings
 * @property ?Carbon $last_test_at
 * @property ?bool $last_test_ok
 * @property ?string $last_error
 */
class AlertChannel extends Model
{
    public const TYPES = ['email', 'webhook', 'sms', 'in_app'];

    public const PRESETS = ['generic', 'slack', 'teams', 'discord'];

    protected $table = 'alert_channels';

    protected $fillable = ['name', 'type', 'enabled', 'settings', 'last_test_at', 'last_test_ok', 'last_error', 'updated_by'];

    protected $hidden = ['secrets'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'settings' => 'array',
            'last_test_at' => 'datetime',
            'last_test_ok' => 'boolean',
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
