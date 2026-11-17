<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One or several remote (S3-compatible) storages for the backups, instead
 * of the single row of backup_remote_settings. Each row is one more
 * pgBackRest repository of the backup companion of the database stack
 * (production/postgres-ha): `repo_key` is its number there (2 to 9; 1 is
 * the local repository), given once by the API and never changed.
 *
 * `state`, `error` and `checked_at` are written by the companion; the API
 * only sets `state` back to `pending` when it creates a storage or changes
 * what the companion has to apply. The secret is a pgcrypto ciphertext
 * (pgp_sym_encrypt with BACKUP_SETTINGS_KEY), as before.
 *
 * The storage that was set in backup_remote_settings is kept, as repository
 * 2, under the name "Stockage distant". The columns remote_* of
 * backup_status are left in place and no longer used.
 *
 * The columns are a contract with the companion: do not rename them.
 */
return new class extends Migration
{
    public const LEGACY_NAME = 'Stockage distant';

    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('create extension if not exists pgcrypto');

        DB::unprepared(<<<'SQL'
            create table if not exists backup_remotes (
                id bigserial primary key,
                name text not null unique,
                repo_key smallint not null unique check (repo_key between 2 and 9),
                enabled boolean not null default true,
                s3_endpoint text not null,
                s3_region text not null,
                s3_bucket text not null,
                s3_path text not null default '/pgbackrest',
                s3_uri_style text not null default 'host',
                s3_key_id text not null,
                s3_secret bytea not null,
                verify_tls boolean not null default true,
                retention_full smallint not null default 2,
                state text not null default 'pending',
                error text null,
                checked_at timestamptz null,
                updated_by bigint null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);

        if (Schema::hasTable('backup_remote_settings')) {
            $this->copyLegacyRow();
            Schema::drop('backup_remote_settings');
        }
    }

    /**
     * The storage of backup_remote_settings becomes repository 2, switched
     * on or off as it was, its ciphertext untouched. A row without an
     * endpoint was never set; one whose credentials were removed cannot be
     * used (every S3 column is needed now): neither is copied.
     */
    public function copyLegacyRow(): void
    {
        DB::insert(<<<'SQL'
            insert into backup_remotes (
                name, repo_key, enabled, s3_endpoint, s3_region, s3_bucket, s3_path, s3_uri_style,
                s3_key_id, s3_secret, verify_tls, retention_full, state, updated_by, created_at, updated_at
            )
            select ?, 2, enabled, s3_endpoint, s3_region, s3_bucket, s3_path, s3_uri_style,
                   s3_key_id, s3_secret, verify_tls, retention_full, 'pending', updated_by,
                   coalesce(updated_at, now()), coalesce(updated_at, now())
            from backup_remote_settings
            where id = 1
              and s3_endpoint is not null
              and s3_region is not null
              and s3_bucket is not null
              and s3_key_id is not null
              and s3_secret is not null
            on conflict do nothing
            SQL, [self::LEGACY_NAME]);
    }

    /**
     * Best effort: the single-row table comes back with the storage of
     * repository 2, the others are lost.
     */
    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            create table if not exists backup_remote_settings (
                id smallint primary key default 1 check (id = 1),
                enabled boolean not null default false,
                s3_endpoint text,
                s3_region text,
                s3_bucket text,
                s3_path text not null default '/pgbackrest',
                s3_uri_style text not null default 'host',
                s3_key_id text,
                s3_secret bytea,
                verify_tls boolean not null default true,
                retention_full smallint not null default 2,
                updated_by bigint null,
                updated_at timestamptz
            )
            SQL);

        if (Schema::hasTable('backup_remotes')) {
            DB::insert(<<<'SQL'
                insert into backup_remote_settings (
                    id, enabled, s3_endpoint, s3_region, s3_bucket, s3_path, s3_uri_style,
                    s3_key_id, s3_secret, verify_tls, retention_full, updated_by, updated_at
                )
                select 1, enabled, s3_endpoint, s3_region, s3_bucket, s3_path, s3_uri_style,
                       s3_key_id, s3_secret, verify_tls, retention_full, updated_by, updated_at
                from backup_remotes
                where repo_key = 2
                on conflict do nothing
                SQL);

            Schema::drop('backup_remotes');
        }
    }
};
