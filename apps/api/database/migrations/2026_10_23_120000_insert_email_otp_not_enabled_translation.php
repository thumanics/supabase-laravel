<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Spatie\TranslationLoader\LanguageLine;

/**
 * Deployed databases are seeded once: the answer of /api/send-otp and
 * /api/verify-otp for an account whose second factor is an authenticator
 * app (auth.email_otp_not_enabled, database/seeders/lang/auth.json) is
 * inserted when missing; a line that already exists is never touched
 * (same pattern as 2026_10_15_210000_insert_missing_seeded_translations).
 */
return new class extends Migration
{
    /** @var array<string, array<int, string>> seed file => new "group.key" */
    private const NEW_KEYS = [
        'auth.json' => ['auth.email_otp_not_enabled'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('language_lines')) {
            return;
        }

        foreach (self::NEW_KEYS as $fileName => $keys) {
            foreach ($this->seedRows($fileName) as $row) {
                if (! in_array($row['group'].'.'.$row['key'], $keys, true)) {
                    continue;
                }

                $exists = DB::table('language_lines')
                    ->where('group', $row['group'])
                    ->where('key', $row['key'])
                    ->exists();

                if (! $exists) {
                    // Through the model: its saved event flushes the translation cache.
                    LanguageLine::create([
                        'group' => $row['group'],
                        'key' => $row['key'],
                        'text' => $row['text'],
                    ]);
                }
            }
        }
    }

    /** @return array<int, array{group: string, key: string, text: array<string, string>}> */
    private function seedRows(string $fileName): array
    {
        $file = database_path('seeders/lang/'.$fileName);
        $rows = File::exists($file) ? json_decode((string) File::get($file), true) : null;

        return array_values(array_filter(
            is_array($rows) ? $rows : [],
            fn ($row) => isset($row['group'], $row['key'], $row['text']) && is_array($row['text'])
        ));
    }

    public function down(): void
    {
        // Translations are data: nothing to undo.
    }
};
