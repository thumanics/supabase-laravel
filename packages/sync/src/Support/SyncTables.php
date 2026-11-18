<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Sync\Source\Sources;

/**
 * Which tables may be synchronised: the list of `sync.tables`, minus what
 * must never leave the server.
 *
 * "Never" is the rule the realtime package applies to the tables an
 * administrator may publish (`realtime.unpublishable`: tokens, sessions,
 * queue and cache internals, `auth_*`...), reused as it is when that package
 * is installed, plus `sync.never`.
 */
class SyncTables
{
    public const SHARED = 'shared';

    public const ROW_SCOPED = 'row_scoped';

    public function __construct(
        private readonly Repository $config,
        private readonly ResourceRegistry $registry,
        private readonly Sources $sources,
    ) {}

    /**
     * @return list<string>
     */
    public function configured(): array
    {
        return array_keys($this->modes());
    }

    /**
     * Whether every signed-in caller sees every row of the table (`shared`),
     * or the rows depend on who asks (`row_scoped`, the default: the answer
     * then carries no key it was not asked to return, see PullService).
     *
     * @return 'shared'|'row_scoped'
     */
    public function visibility(string $table): string
    {
        return $this->modes()[$table] ?? self::ROW_SCOPED;
    }

    /**
     * `sync.tables` is a list of names (each `row_scoped`) or a map of
     * name => mode.
     *
     * @return array<string, 'shared'|'row_scoped'>
     */
    private function modes(): array
    {
        $modes = [];
        foreach ((array) $this->config->get('sync.tables', []) as $key => $value) {
            $table = is_int($key) ? (string) $value : $key;
            $modes[$table] = ! is_int($key) && $value === self::SHARED ? self::SHARED : self::ROW_SCOPED;
        }

        return $modes;
    }

    /**
     * Why a table can never be synchronised, null when it can.
     */
    public function forbidden(string $table): ?string
    {
        $patterns = array_map('strval', [
            ...(array) $this->config->get('sync.never', []),
            ...(array) $this->config->get('realtime.unpublishable', []),
        ]);

        if ($patterns !== [] && Str::is($patterns, $table)) {
            return 'it holds secrets or internals';
        }

        return null;
    }

    /**
     * What a caller may ask a pull for: the tables of the list, sorted. A
     * table out of the list, or one the Data API does not expose, does not
     * exist for the caller (404, like an unknown table of /rest/v1); a table
     * of the list that must never be synchronised, or whose trigger is not
     * installed, is a server-side refusal that says why.
     *
     * @param  list<string>  $requested
     * @param  array<string, string>  $installed  primary key column by table with the trigger (JournalSchema::installed())
     * @return list<string>
     *
     * @throws RestException
     */
    public function resolve(array $requested, array $installed): array
    {
        $tables = array_values(array_unique($requested));
        sort($tables);

        $configured = $this->configured();

        foreach ($tables as $table) {
            if (! in_array($table, $configured, true) || ($this->registry->find($table) === null && ! $this->sources->has($table))) {
                throw RestException::tableNotFound($table);
            }

            if (($reason = $this->forbidden($table)) !== null) {
                throw new RestException(403, 'SYNC001', "The table '{$table}' cannot be synchronised.", "Refused because {$reason}.");
            }

            if (! isset($installed[$table])) {
                throw new RestException(503, 'SYNC002', "The table '{$table}' is not ready to be synchronised.", null, 'Run php artisan sync:install.');
            }
        }

        return $tables;
    }
}
