<?php

namespace App\Services\Metrics;

use App\Models\Asset;

/**
 * Resolves the `{asset}` segment of the measurement routes.
 *
 * Implicit route-model binding is deliberately not used: the Orion `assets`
 * resource keys its own routes on the slug while Eloquent's route key stays the
 * id, so a caller cannot tell which one this endpoint wants. Accepting the id,
 * the slug or the business reference removes the guess without widening
 * anything — all three are unique columns of the same table.
 */
class AssetLocator
{
    public static function find(int|string|null $key): ?Asset
    {
        $key = is_string($key) ? trim($key) : $key;

        if ($key === null || $key === '') {
            return null;
        }

        return Asset::query()
            ->where(function ($query) use ($key): void {
                if (ctype_digit((string) $key)) {
                    $query->orWhere('id', (int) $key);
                }

                $query->orWhere('slug', (string) $key)
                    ->orWhere('reference', (string) $key);
            })
            ->first();
    }
}
