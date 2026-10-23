<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The TypeScript types of apps/web (`supabase gen types` equivalent) are
 * generated from config/rest.php and the migrated schema: the committed
 * file must be what the command produces today.
 */
class RestTypeScriptTypesTest extends TestCase
{
    use RefreshDatabase;

    private const COMMITTED = __DIR__.'/../../../../web/src/app/core/data-client/database.types.ts';

    public function test_the_committed_types_are_up_to_date(): void
    {
        $generated = $this->generate();

        $this->assertFileExists(self::COMMITTED);
        $this->assertSame(
            str_replace("\r\n", "\n", (string) file_get_contents(self::COMMITTED)),
            $generated,
            'apps/web/src/app/core/data-client/database.types.ts is stale: from apps/api, run php artisan rest:openapi --types=../web/src/app/core/data-client/database.types.ts',
        );
    }

    public function test_rows_inserts_and_updates_follow_the_columns(): void
    {
        $types = $this->generate();

        $this->assertStringContainsString('export type Database = {', $types);
        $this->assertStringContainsString("export type Tables<T extends TableName> = PublicSchema['Tables'][T]['Row'];", $types);

        $countries = $this->table($types, 'countries');
        $this->assertStringContainsString("Row: {\n          calling_code: string | null;\n          country_code: string;", $countries);
        // Required on insert: non-null without default; optional: nullable or defaulted.
        $this->assertStringContainsString("Insert: {\n          calling_code?: string | null;\n          country_code: string;", $countries);
        $this->assertStringContainsString('          id?: number;', $countries);
        // Country::$fillable leaves `id` out: upsert key only, said on the property.
        $this->assertStringContainsString("          /** Upsert key only: not mass-assignable, a plain insert ignores it. */\n          id?: number;", $countries);
        $this->assertStringContainsString("          /** Not mass-assignable: an update ignores it. */\n          id?: number;", $countries);
        $this->assertStringContainsString("Update: {\n          calling_code?: string | null;\n          country_code?: string;", $countries);

        $this->assertStringContainsString('          roles: Json;', $this->table($types, 'menus'));
        $this->assertStringContainsString('          is_enabled: boolean;', $this->table($types, 'modules'));

        $users = $this->table($types, 'users');
        $row = substr($users, 0, (int) strpos($users, 'Insert: {'));
        $this->assertStringNotContainsString('password', $row);
        $this->assertStringNotContainsString('remember_token', $row);

        // Only exposed tables.
        $this->assertStringNotContainsString('module_records', $types);
        $this->assertStringNotContainsString('auth_sessions', $types);
    }

    private function generate(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'types');

        try {
            $this->artisan('rest:openapi', ['--types' => $path])->assertSuccessful();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private function table(string $types, string $table): string
    {
        $start = strpos($types, "\n      {$table}: {\n");
        $this->assertNotFalse($start, "No {$table} table in the generated types.");
        $end = strpos($types, "\n      };\n", $start);

        return substr($types, $start, ($end === false ? strlen($types) : $end) - $start);
    }
}
