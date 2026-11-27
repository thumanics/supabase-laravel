<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The sidebar draws its icons from the two-tone Material set shipped with the
 * front, which has no `monitoring`: the entry of Studio > Reports asked for a
 * file that does not exist (a 404 and an error in the browser console on
 * every page). `query_stats` is in the set.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        DB::table('menus')->where('icon', 'monitoring')->update(['icon' => 'query_stats']);
    }

    public function down(): void
    {
        // The former icon does not exist: nothing to put back.
    }
};
