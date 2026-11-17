<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tables shared with the backup companion of the database stack
 * (production/postgres-ha). The API only reads and writes these rows; the
 * companion polls them, does the work with pgBackRest and writes the
 * results back:
 *
 * - backup_remote_settings: the S3-compatible repository an administrator
 *   sets in Studio > Database (one row). The secret is a pgcrypto
 *   ciphertext (pgp_sym_encrypt with BACKUP_SETTINGS_KEY): the API never
 *   decrypts it, the companion does.
 * - backup_status: what the companion last saw (one row, written by it).
 * - database_restore_requests: restores to a point in time asked from the
 *   Studio, carried out by the companion.
 *
 * The columns are a contract with the companion: do not rename them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('create extension if not exists pgcrypto');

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

        DB::unprepared(<<<'SQL'
            create table if not exists backup_status (
                id smallint primary key default 1 check (id = 1),
                checked_at timestamptz,
                info jsonb,
                remote_state text,
                remote_error text,
                remote_checked_at timestamptz
            )
            SQL);

        DB::unprepared(<<<'SQL'
            create table if not exists database_restore_requests (
                id uuid primary key,
                target timestamptz not null,
                requested_by bigint null,
                requested_at timestamptz not null default now(),
                status text not null default 'pending',
                message text,
                finished_at timestamptz
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('database_restore_requests');
        Schema::dropIfExists('backup_status');
        Schema::dropIfExists('backup_remote_settings');
    }
};
