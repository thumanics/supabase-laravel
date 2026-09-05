<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A calendar day, stored as `Y-m-d` on every engine.
 *
 * Laravel's built-in `date` cast reads a day back correctly but WRITES it with
 * the model's `$dateFormat`, i.e. `Y-m-d H:i:s`. MySQL's DATE column silently
 * truncates that, so production looks fine; SQLite keeps the string, so the test
 * suite — and only the test suite — ends up with two different representations
 * of the same day:
 *
 *   - `whereBetween(measured_on, [$from, $to])` drops the closing day, because
 *     `'2026-06-30 00:00:00'` sorts after `'2026-06-30'`;
 *   - a row written through the model and a row written through a query-builder
 *     upsert no longer collide on `UNIQUE (asset_id, metric, measured_on)`,
 *     which is exactly the constraint the import idempotency rests on.
 *
 * Two features hit this independently and each worked around it in its fixtures
 * before the cause was found. Pinning the written format removes the difference
 * instead of documenting it.
 *
 * @implements CastsAttributes<CarbonImmutable|null, string|null>
 */
class PlainDate implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->startOfDay();
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->format('Y-m-d');
    }
}
