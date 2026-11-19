<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use App\Services\Studio\DatabaseProbe;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * What leaves the installation is cleaned first, before it is even buffered:
 * context values whose key looks like a secret are masked, passwords of SQL
 * texts and bearer / basic credentials of strings are masked, invalid UTF-8
 * is replaced (the database may be SQL_ASCII), and sizes are bounded.
 */
final class LogRedactor
{
    public const MASK = '***';

    private const MAX_DEPTH = 6;

    private const MAX_ITEMS = 50;

    private const MAX_STRING = 4000;

    private const TRACE_FRAMES = 12;

    /**
     * @param  array<array-key, mixed>  $context
     * @return array<array-key, mixed>
     */
    public static function context(array $context): array
    {
        return self::walk($context, 0);
    }

    public static function text(string $text): string
    {
        // Bounded first (with a margin), so that no pass works on an unbounded
        // input; the passes also treat the end of a cut text as the end of a
        // construct (an SQL text, a token), and the final cut comes after them.
        $text = mb_scrub($text, 'UTF-8');
        $cut = mb_strlen($text) > self::MAX_STRING;
        $text = mb_strlen($text) > 4 * self::MAX_STRING ? mb_substr($text, 0, 4 * self::MAX_STRING) : $text;

        $text = DatabaseProbe::redact($text);
        // "(Connection: x, SQL: select ... 'a@b.c')" carries the bindings, and the
        // PostgreSQL "DETAIL: Key (email)=(a@b.c) ..." carries a value too.
        $text = self::replace('/(\(Connection:[^)]*?)\bSQL:.*(?:\)|\z)/s', '$1SQL: '.self::MASK.')', $text);
        $text = self::replace('/\bDETAIL:.*$/m', 'DETAIL: '.self::MASK, $text);
        $text = self::replace('/\b(Bearer|Basic)\s+(?:[A-Za-z0-9._~+\/=-]{8,}|[A-Za-z0-9._~+\/=-]+\z)/i', '$1 '.self::MASK, $text);
        // Any query parameter whose name contains a secret-looking word
        // (x-api-key, dd-api-key, refresh_token, token_hash, code, X-Amz-Signature...):
        // the name is matched linearly, then judged on its own.
        if ($text !== null) {
            $text = preg_replace_callback(
                '/([?&])([^=&\s"\'#]{1,200})=([^&\s"\'#]*)/',
                static fn (array $m): string => $m[1].$m[2].'='.(preg_match('/token|secret|pass|key|sig|code|auth|session|credential/i', $m[2]) === 1 ? self::MASK : $m[3]),
                $text,
            );
        }

        // A pass that failed (backtracking or invalid input) masks everything:
        // never export a text that could not be redacted.
        if ($text === null) {
            return self::MASK;
        }

        return $cut ? mb_substr($text, 0, self::MAX_STRING).'…' : $text;
    }

    private static function replace(string $pattern, string $replacement, ?string $text): ?string
    {
        return $text === null ? null : preg_replace($pattern, $replacement, $text);
    }

    /**
     * @return array{class: string, message: string, code: int|string, file: string, line: int, trace: list<string>}
     */
    public static function throwable(Throwable $e): array
    {
        $trace = [];

        foreach (array_slice($e->getTrace(), 0, self::TRACE_FRAMES) as $frame) {
            $trace[] = ($frame['file'] ?? '[internal]').':'.($frame['line'] ?? 0).' '.(isset($frame['class']) ? $frame['class'].($frame['type'] ?? '::') : '').$frame['function'];
        }

        return [
            'class' => $e::class,
            'message' => $e instanceof QueryException ? self::queryFailure($e) : self::text($e->getMessage()),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $trace,
        ];
    }

    /**
     * The message of a QueryException would carry the SQL with its bindings
     * (tokens, one-time codes, emails): only the statement with its
     * placeholders, the SQLSTATE and the connection are exported.
     */
    private static function queryFailure(QueryException $e): string
    {
        return self::text('Query failed (SQLSTATE '.$e->getCode().', connection '.$e->getConnectionName().'): '.$e->getSql());
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function walk(array $values, int $depth): array
    {
        $pattern = (string) config('studio.log_drains.redact_keys', '');
        $clean = [];
        $count = 0;

        foreach ($values as $key => $value) {
            if (++$count > self::MAX_ITEMS) {
                $clean['…'] = (count($values) - self::MAX_ITEMS).' more';

                break;
            }

            $key = is_string($key) ? mb_scrub($key, 'UTF-8') : $key;

            if (is_string($key) && $pattern !== '' && @preg_match($pattern, $key) === 1) {
                $clean[$key] = self::MASK;

                continue;
            }

            $clean[$key] = self::value($value, $depth);
        }

        return $clean;
    }

    private static function value(mixed $value, int $depth): mixed
    {
        return match (true) {
            is_string($value) => self::text($value),
            is_int($value), is_float($value), is_bool($value), $value === null => $value,
            $value instanceof Throwable => self::throwable($value),
            $value instanceof \DateTimeInterface => $value->format(DATE_ATOM),
            $value instanceof \BackedEnum => $value->value,
            is_array($value) => $depth >= self::MAX_DEPTH ? '[…]' : self::walk($value, $depth + 1),
            is_object($value) => '['.$value::class.']',
            default => '['.gettype($value).']',
        };
    }
}
