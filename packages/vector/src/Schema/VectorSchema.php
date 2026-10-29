<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Schema;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\PostgresConnection;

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
     * `create extension if not exists vector`; false when the server does
     * not ship it. Needs a superuser (or pgvector marked trusted) the first time.
     */
    public function install(?string $connection = null): bool
    {
        if (! $this->isAvailable($connection)) {
            return false;
        }

        $this->connection($connection)->unprepared('create extension if not exists '.self::EXTENSION);

        return true;
    }

    public function installedVersion(?string $connection = null): ?string
    {
        if (! $this->isPostgres($connection)) {
            return null;
        }

        $row = $this->connection($connection)->selectOne('select extversion from pg_catalog.pg_extension where extname = ?', [self::EXTENSION]);

        return $row === null ? null : (string) $row->extversion;
    }

    private function connection(?string $name): ConnectionInterface
    {
        return $this->db->connection($name);
    }
}
