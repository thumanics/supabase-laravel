<?php

namespace SupabaseLaravel\Rest\Orion;

use Closure;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * Lets the caller choose the primary key of the ONE row an Orion `store`
 * creates, after the Form Request validated the other values.
 *
 * Orion builds the new model itself and fills it from the request, so a key
 * that is not fillable (an auto-increment id, a generated uuid) cannot be sent
 * with the values, and must not be: a client never writes the key through the
 * values. The key is set by a `creating` listener of the model, which runs
 * after the fill and the hooks, just before the INSERT, and only for the model
 * class and the one row announced by {@see PendingKey::using()}; the
 * announcement is withdrawn when the callback ends, whatever happens.
 */
final class PendingKey
{
    /** @var WeakMap<object, array<class-string, true>>|null */
    private static ?WeakMap $listening = null;

    /** @var array<class-string, int|string> */
    private static array $pending = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(Model $model, int|string $key, Closure $callback): mixed
    {
        $class = $model::class;
        self::listen($class);
        self::$pending[$class] = $key;

        try {
            return $callback();
        } finally {
            unset(self::$pending[$class]);
        }
    }

    /**
     * @param  class-string<Model>  $class
     */
    private static function listen(string $class): void
    {
        $dispatcher = $class::getEventDispatcher();
        if ($dispatcher === null) {
            return;
        }

        self::$listening ??= new WeakMap;
        $known = self::$listening[$dispatcher] ?? [];
        if (isset($known[$class])) {
            return;
        }
        $known[$class] = true;
        self::$listening[$dispatcher] = $known;

        $class::creating(static function (Model $model): void {
            $key = self::$pending[$model::class] ?? null;
            if ($key === null || $model->exists) {
                return;
            }

            // One row: a model of the same class created later in the action is left alone.
            unset(self::$pending[$model::class]);
            $model->setAttribute($model->getKeyName(), $key);
        });
    }
}
