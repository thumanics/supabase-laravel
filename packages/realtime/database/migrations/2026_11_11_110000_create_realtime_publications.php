<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Realtime\Publications\StoredPublications;

/**
 * Publications created from the Studio (`/realtime/v1/admin/publications`):
 * one row per published table, merged with config('realtime.publications')
 * by the PublicationRegistry (the config wins and stays read-only).
 *
 * Supabase keeps the same list in the `supabase_realtime` publication,
 * edited from the dashboard:
 * https://supabase.com/docs/guides/realtime/postgres-changes
 *
 * Like the outbox, the table is not granted to anon / authenticated here;
 * the application adds the administrator policies
 * (add_rls_policies_to_realtime_publications_table).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(StoredPublications::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string('table_name', 63)->unique();
            $table->jsonb('events');
            $table->string('visibility', 8)->default('row');
            $table->jsonb('hidden');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(StoredPublications::TABLE);
    }
};
