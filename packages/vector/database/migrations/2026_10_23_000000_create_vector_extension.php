<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use SupabaseLaravel\Vector\Schema\VectorSchema;

/**
 * `create extension if not exists vector` (pgvector), as Supabase enables
 * it from the dashboard or with the same statement:
 * https://supabase.com/docs/guides/ai/vector-columns
 *
 * Skipped, with a warning, when the server does not ship pgvector or the
 * role may not create it (a superuser then creates it once): the
 * application still migrates; vector columns, indexes and the semantic
 * search are simply not available there. The extension is never dropped
 * by down(): other schemas may use it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = app(VectorSchema::class);

        if (! $schema->isPostgres() || ! (bool) config('vector.extension.create', true)) {
            return;
        }

        if (! $schema->install()) {
            Log::warning('vector: the pgvector extension is not available on this PostgreSQL server, or the role of the connection may not create it (a superuser runs `create extension vector` once in this database); vector columns and semantic search are disabled.');
        }
    }

    public function down(): void {}
};
