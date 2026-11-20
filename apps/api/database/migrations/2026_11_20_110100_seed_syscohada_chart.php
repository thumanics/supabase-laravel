<?php

declare(strict_types=1);

use App\Services\Accounting\SyscohadaChart;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Seeds the SYSCOHADA révisé chart of accounts and the usual journals (VT, AC,
 * BQ, MM, CA, OD). Only the missing ones are inserted: an account an
 * administrator renamed or deactivated is left alone. It depends on no data,
 * so it runs on a fresh install as well.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounting_accounts') || ! Schema::hasTable('accounting_journals')) {
            return;
        }

        SyscohadaChart::seedMissing();
    }

    public function down(): void
    {
        // The chart is accounting data: never removed by a rollback.
    }
};
