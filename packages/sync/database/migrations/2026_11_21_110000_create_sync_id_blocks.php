<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Sync\Schema\IdBlockSchema;

/**
 * Identifier reservations of the offline push (step 4): the blocks of ids a
 * signed-in account was handed for the tables with an integer key. Like the
 * ledger, the table is not granted to anon / authenticated.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        app(IdBlockSchema::class)->create();
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        app(IdBlockSchema::class)->drop();
    }
};
