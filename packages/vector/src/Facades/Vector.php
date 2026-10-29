<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Facades;

use Illuminate\Support\Facades\Facade;
use SupabaseLaravel\Vector\Schema\VectorSchema;

/**
 * @method static bool isPostgres(?string $connection = null)
 * @method static bool isInstalled(?string $connection = null)
 * @method static bool isAvailable(?string $connection = null)
 * @method static bool install(?string $connection = null)
 * @method static string|null installedVersion(?string $connection = null)
 *
 * @see VectorSchema
 */
class Vector extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return VectorSchema::class;
    }
}
