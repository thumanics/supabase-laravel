<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use App\Models\LogDrain;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Monolog\Level;
use Throwable;

/**
 * The buffer between the application and the drains (table
 * log_drain_events). Writing to it is the only thing the log handler, the
 * activity log and the audit trail do, and it is built to be harmless:
 *
 * - nothing is written unless an enabled drain wants that source and level
 *   (the answer is remembered a few seconds per process);
 * - nothing is written while the buffer or a delivery is running (`suspend`),
 *   so the drains' own errors are never re-exported: no loop;
 * - nothing is written when the table does not exist yet, and every failure
 *   is swallowed: logging must never break the request, the job or the
 *   console command that logs;
 * - the table never holds more than `studio.log_drains.buffer_max` rows:
 *   about one push in a hundred trims the oldest, and every drain run does.
 *
 * The thresholds live in the default cache store under one key for a minute
 * (a PHP-FPM process forgets its memo at each request), dropped whenever a
 * drain changes: a request that logs while no drain wants anything costs no
 * database access at all.
 */
final class LogDrainBuffer
{
    private const MEMO_SECONDS = 15;

    private const CACHE_KEY = 'studio:log_drains:thresholds';

    private const CACHE_SECONDS = 60;

    /** @var array<string, int>|null level threshold per source; absent: nobody wants it */
    private static ?array $thresholds = null;

    private static int $memoAt = 0;

    private static int $suspended = 0;

    public static function forgetActive(): void
    {
        self::$thresholds = null;

        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // The cache entry expires by itself within a minute.
        }
    }

    /**
     * Run `$callback` with the buffer closed: records logged meanwhile are
     * not exported.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function suspended(Closure $callback): mixed
    {
        self::$suspended++;

        try {
            return $callback();
        } finally {
            self::$suspended--;
        }
    }

    public static function isSuspended(): bool
    {
        return self::$suspended > 0;
    }

    /**
     * @param  array<array-key, mixed>  $context
     */
    public static function push(string $source, int $level, string $message, array $context = [], ?DateTimeInterface $at = null): void
    {
        if (self::$suspended > 0) {
            return;
        }

        self::$suspended++;

        try {
            $threshold = self::thresholds()[$source] ?? null;

            if ($threshold === null || $level < $threshold) {
                return;
            }

            $json = json_encode(LogRedactor::context($context), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            // A savepoint when the connection is shared with a transaction that is
            // open (tests, or STUDIO_LOG_DRAINS_CONNECTION set to the default one):
            // a refusal here must not abort it.
            self::connection()->transaction(static function () use ($source, $level, $message, $json, $at): void {
                $id = self::events()->insertGetId([
                    'source' => $source,
                    'level' => $level,
                    'message' => LogRedactor::text($message),
                    'context' => $json === false ? '{}' : $json,
                    'logged_at' => Carbon::instance($at ?? now())->utc()->format('Y-m-d H:i:s.u'),
                ]);

                $max = max(100, (int) config('studio.log_drains.buffer_max', 50000));

                if ($id > $max && random_int(1, 100) === 1) {
                    self::events()->where('id', '<=', $id - $max)->delete();
                }
            });
        } catch (Throwable) {
            // Never let the export of a log break what is being logged.
        } finally {
            self::$suspended--;
        }
    }

    /**
     * Lowest level wanted per source by the enabled drains.
     *
     * @return array<string, int>
     */
    public static function thresholds(): array
    {
        if (self::$thresholds !== null && (time() - self::$memoAt) < self::MEMO_SECONDS) {
            return self::$thresholds;
        }

        self::$memoAt = time();
        self::$thresholds = [];

        if (! config('studio.log_drains.enabled', true)) {
            return self::$thresholds;
        }

        try {
            $cached = Cache::get(self::CACHE_KEY);
        } catch (Throwable) {
            $cached = null;
        }

        if (is_array($cached) && is_array($cached['thresholds'] ?? null)) {
            /** @var array<string, int> $known */
            $known = $cached['thresholds'];

            return self::$thresholds = $known;
        }

        $failed = false;

        try {
            self::connection()->transaction(static function (): void {
                $schema = self::connection()->getSchemaBuilder();

                if (! $schema->hasTable('log_drains') || ! $schema->hasTable('log_drain_events')) {
                    return;
                }

                foreach (LogDrain::query()->where('enabled', true)->get(['id', 'type', 'sources', 'min_level']) as $drain) {
                    foreach ($drain->sources as $source) {
                        $level = $source === 'application' ? self::levelValue($drain->min_level) : Level::Debug->value;

                        if ($drain->type === 'sentry') {
                            $level = max($level, Level::Error->value);
                        }

                        self::$thresholds[$source] = min(self::$thresholds[$source] ?? $level, $level);
                    }
                }
            });
        } catch (Throwable) {
            // Ask again soon: the database may only be busy or not yet reachable.
            self::$thresholds = [];
            self::$memoAt = time() - self::MEMO_SECONDS + 2;
            $failed = true;
        }

        if (! $failed) {
            try {
                Cache::put(self::CACHE_KEY, ['thresholds' => self::$thresholds], self::CACHE_SECONDS);
            } catch (Throwable) {
                // Computed again by the next process.
            }
        }

        return self::$thresholds;
    }

    public static function connection(): Connection
    {
        return DB::connection(config('studio.log_drains.connection') ?: null);
    }

    public static function events(): Builder
    {
        return self::connection()->table('log_drain_events');
    }

    public static function levelValue(string $name): int
    {
        try {
            return Level::fromName(ucfirst(strtolower($name)))->value;
        } catch (Throwable) {
            return Level::Info->value;
        }
    }

    public static function levelName(int $value): string
    {
        try {
            return strtolower(Level::from($value)->getName());
        } catch (Throwable) {
            return 'info';
        }
    }

    /**
     * Keeps the newest `buffer_max` rows, then removes what every enabled
     * drain has shipped (all of it when none is enabled).
     *
     * @return array{trimmed: int, purged: int}
     */
    public static function maintain(): array
    {
        $max = max(100, (int) config('studio.log_drains.buffer_max', 50000));
        $trimmed = 0;

        $newest = (int) self::events()->max('id');

        if ($newest > $max) {
            $trimmed = self::events()->where('id', '<=', $newest - $max)->delete();
        }

        $cursor = LogDrain::query()->where('enabled', true)->min('cursor_id');
        $purged = self::events()->where('id', '<=', $cursor === null ? $newest : (int) $cursor)->delete();

        return ['trimmed' => $trimmed, 'purged' => $purged];
    }

    public static function backlog(?int $afterId = null): int
    {
        try {
            if (! self::connection()->getSchemaBuilder()->hasTable('log_drain_events')) {
                return 0;
            }

            return self::events()->when($afterId !== null, fn ($q) => $q->where('id', '>', $afterId))->count();
        } catch (Throwable) {
            return 0;
        }
    }
}
