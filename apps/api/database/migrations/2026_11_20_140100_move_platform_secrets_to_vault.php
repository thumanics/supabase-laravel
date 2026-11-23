<?php

declare(strict_types=1);

use App\Services\Studio\PlatformSettings;
use App\Services\Vault\Vault;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data migration: the secret settings of Studio > Configuration (captcha, SMS,
 * payments, metrics token, backup archive password...) were stored encrypted
 * with APP_KEY in platform_settings. Each one moves to a vault entry
 * (`platform.<key>`) and the row keeps a `vault:<name>` reference. A value that
 * cannot be decrypted with the current APP_KEY stays untouched. Reversible:
 * down() puts the values back encrypted with APP_KEY and removes the entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_settings') || ! Schema::hasTable('vault_secrets')) {
            return;
        }

        $vault = app(Vault::class);

        foreach (PlatformSettings::secretKeys() as $key) {
            $raw = DB::table('platform_settings')->where('key', $key)->value('value');

            if (! is_string($raw) || $raw === '' || Vault::isReference($raw)) {
                continue;
            }

            try {
                $value = Crypt::decryptString($raw);
            } catch (Throwable) {
                continue;
            }

            if ($value === '') {
                continue;
            }

            $name = PlatformSettings::vaultName($key);
            $vault->put($name, $value, 'Platform setting '.$key, null, 'migration');
            DB::table('platform_settings')->where('key', $key)->update(['value' => Vault::reference($name)]);
        }

        $vault->forgetCache();
    }

    public function down(): void
    {
        if (! Schema::hasTable('platform_settings') || ! Schema::hasTable('vault_secrets')) {
            return;
        }

        $vault = app(Vault::class);

        foreach (PlatformSettings::secretKeys() as $key) {
            $raw = DB::table('platform_settings')->where('key', $key)->value('value');

            if (! Vault::isReference(is_string($raw) ? $raw : null)) {
                continue;
            }

            $name = Vault::nameFromReference((string) $raw);
            $value = $vault->get($name, 'migration');

            if ($value === null) {
                continue;
            }

            DB::table('platform_settings')->where('key', $key)->update(['value' => Crypt::encryptString($value)]);
            DB::table('vault_secrets')->where('name', $name)->delete();
        }

        $vault->forgetCache();
    }
};
