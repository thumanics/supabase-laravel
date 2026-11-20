<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One alert rule about the mobile money payments, switched OFF: it notifies
 * nobody until an administrator enables it. Only inserted when no rule judges
 * that metric yet, so a rule an administrator made or removed is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('alert_rules') || ! Schema::hasTable('alert_channels')) {
            return;
        }

        $channel = DB::table('alert_channels')->where('type', 'in_app')->orderBy('id')->value('id');

        $rules = [
            ['Taux d’échec des paiements élevé', 'payment_failure_rate', '>', 30, 60, 0, 'warning', 240],
        ];

        foreach ($rules as [$name, $metric, $comparator, $threshold, $window, $for, $severity, $repeat]) {
            if (DB::table('alert_rules')->where('metric', $metric)->orWhere('name', $name)->exists()) {
                continue;
            }

            DB::table('alert_rules')->insert([
                'name' => $name,
                'enabled' => false,
                'metric' => $metric,
                'comparator' => $comparator,
                'threshold' => $threshold,
                'window_minutes' => $window,
                'for_minutes' => $for,
                'severity' => $severity,
                'channels' => json_encode($channel === null ? [] : [(int) $channel]),
                'repeat_minutes' => $repeat,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // The rules belong to the administrators once seeded: nothing is removed.
    }
};
