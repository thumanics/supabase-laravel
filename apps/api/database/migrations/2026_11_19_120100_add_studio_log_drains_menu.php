<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Log drains (export of the logs and of the audit trail to
 * external systems), administrators only, after the reports. Nothing is
 * done on a database without menus (fresh install: the seeders create them)
 * or where an entry already exists.
 */
return new class extends Migration
{
    /** @return array<string, array{route: string, icon: string, color: string, order: int, description: array<string, string>}> */
    private function entries(): array
    {
        return [
            'studio-log-drains' => [
                'route' => '/index/studio/log-drains',
                'icon' => 'upload_file',
                'color' => '#4f46e5',
                'order' => 8,
                'description' => [
                    'fr' => 'Envoi des journaux de l’application et de l’audit vers HTTP, Loki, Sentry ou un bucket S3.',
                    'en' => 'Ship application logs and the audit trail to HTTP, Loki, Sentry or an S3 bucket.',
                    'pt' => 'Envio dos registos da aplicação e da auditoria para HTTP, Loki, Sentry ou um bucket S3.',
                ],
            ],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $tables = DB::table('menus')->where('slug', 'studio-tables')->first();

        if ($tables === null) {
            return;
        }

        foreach ($this->entries() as $slug => $entry) {
            if (DB::table('menus')->where('slug', $slug)->orWhere('route', $entry['route'])->exists()) {
                continue;
            }

            DB::table('menus')->insert([
                'name' => $slug,
                'slug' => $slug,
                'description' => json_encode($entry['description']),
                'icon' => $entry['icon'],
                'color' => $entry['color'],
                'route' => $entry['route'],
                'roles' => json_encode(['admin']),
                'disable' => 1,
                'category_id' => $tables->category_id,
                'order' => ((int) $tables->order) + $entry['order'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        foreach ($this->entries() as $slug => $entry) {
            DB::table('menus')->where('slug', $slug)->where('route', $entry['route'])->delete();
        }
    }
};
