<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Sync\Schema\MutationSchema;

/**
 * The ledger of the offline push (step 3): one row per mutation id the server
 * has handled, written in the same transaction as the update it records.
 * Unique on the id; scoped to the caller. Like the journal tables, it is not
 * granted to anon / authenticated: only the service role reads and writes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        app(MutationSchema::class)->create();
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        app(MutationSchema::class)->drop();
    }
};
