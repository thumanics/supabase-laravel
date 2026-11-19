<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives the built-in sidebar entries of an installed database the order of
 * MenuSeeder (a frozen copy of it), so that a migrated install and a fresh
 * one (migrate:fresh --seed) show the same sidebar: the screens added one by
 * one since the grouping were each placed relative to another entry and some
 * shared an order.
 *
 * Only an entry still at its built-in route and in its built-in group is
 * moved: one an administrator moved to another group keeps its place.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string, 2: int}> slug => [group, route, order] */
    private const ORDER = [
        'home' => ['Général', '/index', 1],
        'analytics' => ['Général', '/index/dashboard', 2],
        'notifications' => ['Général', '/index/notifications/all', 3],
        'chat' => ['Général', '/index/chat', 4],
        'settings' => ['Général', '/index/settings', 9],
        'offline-sync' => ['Général', '/index/settings/sync', 10],
        'studio-tables' => ['Données', '/index/studio/tables', 11],
        'studio-sql' => ['Données', '/index/studio/sql', 12],
        'studio-storage' => ['Données', '/index/studio/storage', 13],
        'studio-vector' => ['Données', '/index/studio/vector', 14],
        'studio-policies' => ['Données', '/index/studio/policies', 15],
        'studio-sso' => ['Données', '/index/studio/ops/sso-providers', 16],
        'studio-database' => ['Données', '/index/studio/ops/database', 17],
        'studio-connections' => ['Données', '/index/studio/connections', 18],
        'studio-advisor' => ['Données', '/index/studio/advisor', 19],
        'studio-reports' => ['Données', '/index/studio/reports', 20],
        'studio-log-drains' => ['Données', '/index/studio/log-drains', 21],
        'users' => ['Accès', '/index/users', 30],
        'roles' => ['Accès', '/index/role', 31],
        'permissions' => ['Accès', '/index/permission', 32],
        'studio-auth' => ['Accès', '/index/studio/ops/auth-settings', 33],
        'studio-realtime' => ['Automatisation', '/index/studio/realtime', 40],
        'studio-cron' => ['Automatisation', '/index/studio/ops/cron', 41],
        'studio-webhooks' => ['Automatisation', '/index/studio/ops/webhooks', 42],
        'studio-logs' => ['Exploitation', '/index/studio/ops/logs', 50],
        'studio-jobs' => ['Exploitation', '/index/studio/ops/jobs', 51],
        'studio-backups' => ['Exploitation', '/index/studio/backups', 52],
        'studio-alerts' => ['Exploitation', '/index/studio/alerts', 53],
        'studio-configuration' => ['Exploitation', '/index/studio/configuration', 54],
        'studio-features' => ['Exploitation', '/index/studio/features', 55],
        'logs' => ['Exploitation', '/index/log', 56],
        'managemenu' => ['Exploitation', '/index/managemenu', 57],
        'categories' => ['Exploitation', '/index/category', 58],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('menus') || ! Schema::hasTable('categories') || DB::table('menus')->doesntExist()) {
            return;
        }

        $groups = DB::table('categories')->pluck('id', 'name');

        foreach (self::ORDER as $slug => [$group, $route, $order]) {
            if (! isset($groups[$group])) {
                continue;
            }

            DB::table('menus')
                ->where('slug', $slug)
                ->where('route', $route)
                ->where('category_id', $groups[$group])
                ->update(['order' => $order]);
        }
    }

    public function down(): void
    {
        // The former orders overlapped; nothing worth restoring.
    }
};
