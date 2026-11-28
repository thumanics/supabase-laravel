<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Schema;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;

/**
 * The pgvector extension on the connection: available on the server,
 * installed in the database, installation.
 * https://supabase.com/docs/guides/ai/vector-columns
 */
class VectorSchema
{
    public const EXTENSION = 'vector';

    public function __construct(private readonly ConnectionResolverInterface $db) {}

    public function isPostgres(?string $connection = null): bool
    {
        return $this->connection($connection) instanceof PostgresConnection;
    }

    /**
     * `create extension vector` already ran in this database.
     */
    public function isInstalled(?string $connection = null): bool
    {
        if (! $this->isPostgres($connection)) {
            return false;
        }

        return $this->connection($connection)->selectOne('select 1 as ok from pg_catalog.pg_extension where extname = ?', [self::EXTENSION]) !== null;
    }

    /**
     * The server ships pgvector (it can be created).
     */
    public function isAvailable(?string $connection = null): bool
    {
        if (! $this->isPostgres($connection)) {
            return false;
        }

        return $this->connection($connection)->selectOne('select 1 as ok from pg_catalog.pg_available_extensions where name = ?', [self::EXTENSION]) !== null;
    }

    /**
     * `create extension if not exists vector` (in `vector.extension.schema`,
     * created when missing); false when the server does
     * not ship it, or when the role of the connection may not create it (a
     * superuser is needed unless pgvector is marked trusted): a superuser
     * then creates it once, and nothing is attempted here, so that the
     * transaction of a migration is not aborted.
     */
    public function install(?string $connection = null): bool
    {
        if (! $this->isAvailable($connection)) {
            return false;
        }

        if ($this->installedVersion($connection) !== null) {
            return true;
        }

        if (! $this->mayCreate($connection)) {
            return false;
        }

        $schema = $this->schema();

        if ($schema === null) {
            $this->connection($connection)->unprepared('create extension if not exists '.self::EXTENSION);

            return true;
        }

        $this->connection($connection)->statement('create schema if not exists '.$schema);
        $this->connection($connection)->statement('create extension if not exists '.self::EXTENSION.' schema '.$schema);

        return true;
    }

    /**
     * May the role of the connection create the extension: a superuser, or
     * the extension is trusted and the role may create objects in the database.
     */
    public function mayCreate(?string $connection = null): bool
    {
        if (! $this->isPostgres($connection)) {
            return false;
        }

        $row = $this->connection($connection)->selectOne(
            "select coalesce((select rolsuper from pg_catalog.pg_roles where rolname = current_user), false) as superuser,
                    coalesce((select bool_or(trusted) from pg_catalog.pg_available_extension_versions where name = ?), false) as trusted,
                    pg_catalog.has_database_privilege(current_database(), 'CREATE') as may_create",
            [self::EXTENSION],
        );

        return $row !== null && ((bool) $row->superuser || ((bool) $row->trusted && (bool) $row->may_create));
    }

    public function installedVersion(?string $connection = null): ?string
    {
        if (! $this->isPostgres($connection)) {
            return null;
        }

        $row = $this->connection($connection)->selectOne('select extversion from pg_catalog.pg_extension where extname = ?', [self::EXTENSION]);

        return $row === null ? null : (string) $row->extversion;
    }

    /**
     * The schema the extension is created in (`vector.extension.schema`,
     * `extensions` as on Supabase; it must be on the search_path of the
     * connection), quoted, or null for the first schema of the search_path.
     */
    private function schema(): ?string
    {
        $schema = config('vector.extension.schema');

        if (! is_string($schema) || $schema === '') {
            return null;
        }

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $schema) !== 1) {
            throw new InvalidArgumentException("Invalid schema [{$schema}] in vector.extension.schema.");
        }

        return '"'.$schema.'"';
    }

    private function connection(?string $name): ConnectionInterface
    {
        return $this->db->connection($name);
    }
}
