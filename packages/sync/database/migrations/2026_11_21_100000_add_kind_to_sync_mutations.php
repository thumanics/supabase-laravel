<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Sync\Schema\MutationSchema;

/**
 * Step 4 of the offline design: the ledger also records inserts and deletes,
 * so each entry says which kind of mutation it answered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        app(MutationSchema::class)->addKind();
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        Schema::getConnection()->getPdo()->exec('alter table public.sync_mutations drop column if exists kind');
    }
};
