<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The default alert rules and the in-app channel (the administrators), only
 * on a database that has no rule yet. No other channel is created: an
 * administrator adds the e-mail, webhook or SMS ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('alert_rules') || ! Schema::hasTable('alert_channels') || DB::table('alert_rules')->exists()) {
            return;
        }

        $channel = DB::table('alert_channels')->where('name', 'Administrateurs (application)')->value('id');

        if ($channel === null) {
            $channel = DB::table('alert_channels')->insertGetId([
                'name' => 'Administrateurs (application)',
                'type' => 'in_app',
                'enabled' => true,
                'settings' => json_encode(new stdClass),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $rules = [
            ['Taux d’erreurs 5xx élevé', 'api_5xx_rate', '>', 5, 5, 5, 'critical', 30],
            ['Latence p95 élevée', 'api_p95_latency_ms', '>', 2000, 10, 10, 'warning', 60],
            ['Connexions à la base saturées', 'db_connections_percent', '>', 85, 5, 5, 'warning', 60],
            ['Tâches en échec', 'failed_jobs', '>', 10, 15, 0, 'warning', 60],
            ['Sauvegarde trop ancienne', 'backup_age_hours', '>', 26, 5, 0, 'critical', 240],
            ['Retard de réplication', 'replica_lag_seconds', '>', 60, 5, 5, 'warning', 60],
        ];

        foreach ($rules as [$name, $metric, $comparator, $threshold, $window, $for, $severity, $repeat]) {
            DB::table('alert_rules')->insert([
                'name' => $name,
                'enabled' => true,
                'metric' => $metric,
                'comparator' => $comparator,
                'threshold' => $threshold,
                'window_minutes' => $window,
                'for_minutes' => $for,
                'severity' => $severity,
                'channels' => json_encode([(int) $channel]),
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
