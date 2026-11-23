<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\PlatformSetting;
use App\Models\User;
use App\Models\VaultAccessLog;
use App\Models\VaultSecret;
use App\Models\VaultSecretVersion;
use App\Services\Studio\PlatformSettings;
use App\Services\Vault\Vault;
use App\Services\Vault\VaultException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Coffre de secrets: envelope encryption, versions and rollback, master
 * key rotation, the screen's endpoints (no value but the audited reveal) and the
 * platform settings that now read their secrets from the vault.
 */
class VaultTest extends AuthTestCase
{
    private const URL = '/api/studio/vault';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    private function vault(): Vault
    {
        return $this->app->make(Vault::class);
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    public function test_a_value_round_trips_through_the_envelope_and_is_never_stored_in_clear(): void
    {
        $this->vault()->put('stripe.key', 'sk_live_super-secret', 'Stripe');

        $row = VaultSecret::query()->where('name', 'stripe.key')->firstOrFail();

        $this->assertSame('sk_live_super-secret', $this->vault()->get('stripe.key'));
        $this->assertStringNotContainsString('super-secret', $row->ciphertext);
        $this->assertStringNotContainsString('super-secret', json_encode(DB::table('vault_secrets')->get()));
        $this->assertNotSame($row->ciphertext, $row->wrapped_key);
        $this->assertNull($this->vault()->get('missing'));
    }

    public function test_every_version_has_its_own_data_key(): void
    {
        $this->vault()->put('a.b', 'one');
        $first = VaultSecret::query()->firstOrFail();
        $wrapped = $first->wrapped_key;

        $this->vault()->put('a.b', 'two');

        $this->assertNotSame($wrapped, $first->refresh()->wrapped_key);
        $this->assertSame($wrapped, VaultSecretVersion::query()->firstOrFail()->wrapped_key);
    }

    public function test_versions_are_kept_up_to_the_limit_and_a_rollback_restores_an_old_one(): void
    {
        config(['vault.versions_kept' => 2]);

        foreach (['v1', 'v2', 'v3', 'v4'] as $value) {
            $this->vault()->put('rolling', $value);
        }

        $secret = VaultSecret::query()->firstOrFail();
        $this->assertSame(4, $secret->version);
        $this->assertSame([3, 2], VaultSecretVersion::query()->orderByDesc('version')->pluck('version')->all());

        $this->vault()->rollback('rolling', 2);

        $this->assertSame('v2', $this->vault()->get('rolling'));
        $this->assertSame(5, $secret->refresh()->version);

        $this->expectException(VaultException::class);
        $this->vault()->rollback('rolling', 1);
    }

    public function test_the_master_key_rotation_only_rewraps_the_data_keys(): void
    {
        config(['vault.key' => 'old-master-key-old-master-key-old-master-key']);
        $this->vault()->put('rot', 'value-1');
        $this->vault()->put('rot', 'value-2');
        $oldKeyId = VaultSecret::query()->firstOrFail()->key_id;
        $ciphertext = VaultSecret::query()->firstOrFail()->ciphertext;

        config(['vault.key' => 'new-master-key-new-master-key-new-master-key', 'vault.previous_keys' => ['old-master-key-old-master-key-old-master-key']]);
        $this->vault()->forgetCache();

        $this->assertSame('value-2', $this->vault()->get('rot'));

        $this->artisan('vault:rotate-key')->assertSuccessful();

        $row = VaultSecret::query()->firstOrFail();
        $this->assertNotSame($oldKeyId, $row->key_id);
        $this->assertSame($ciphertext, $row->ciphertext);
        $this->assertNotSame($oldKeyId, VaultSecretVersion::query()->firstOrFail()->key_id);

        config(['vault.previous_keys' => []]);
        $this->vault()->forgetCache();
        $this->assertSame('value-2', $this->vault()->get('rot'));
        $this->vault()->rollback('rot', 1);
        $this->assertSame('value-1', $this->vault()->get('rot'));
    }

    public function test_switching_to_a_dedicated_vault_key_keeps_the_secrets_sealed_with_the_app_key_readable(): void
    {
        config(['vault.key' => null, 'vault.previous_keys' => []]);
        $this->vault()->put('before.switch', 'sealed-with-app-key');
        $appKeyId = VaultSecret::query()->firstOrFail()->key_id;

        config(['vault.key' => 'dedicated-vault-key-dedicated-vault-key-0']);
        $this->vault()->forgetCache();

        $this->assertSame('sealed-with-app-key', $this->vault()->get('before.switch'));

        $this->artisan('vault:rotate-key')->assertSuccessful();

        $this->assertNotSame($appKeyId, VaultSecret::query()->firstOrFail()->key_id);
        $this->assertSame('sealed-with-app-key', $this->vault()->get('before.switch'));
    }

    public function test_a_secret_that_no_known_key_opens_is_unreadable_and_makes_the_rotation_fail(): void
    {
        config(['vault.key' => 'old-master-key-old-master-key-old-master-key']);
        $this->vault()->put('lost', 'x');
        config(['vault.key' => 'other-master-key-other-master-key-other']);
        $this->vault()->forgetCache();

        $this->assertNull($this->vault()->get('lost'));
        $this->artisan('vault:rotate-key')->assertFailed();
    }

    public function test_the_endpoints_are_for_administrators(): void
    {
        $this->actAs('user');

        $this->send($this->device, 'GET', self::URL)->assertForbidden();
        $this->send($this->device, 'POST', self::URL, ['name' => 'x.y', 'value' => 'v'])->assertForbidden();
        $this->assertSame(0, VaultSecret::query()->count());
    }

    public function test_no_response_carries_a_value_except_the_reveal_which_is_logged(): void
    {
        $admin = $this->actAs('admin');
        Log::spy();

        $created = $this->send($this->device, 'POST', self::URL, ['name' => 'smtp.password', 'value' => 'hunter2-secret', 'description' => 'Mail'])->assertCreated();
        $this->assertStringNotContainsString('hunter2-secret', $created->getContent());

        $list = $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->assertStringNotContainsString('hunter2-secret', $list->getContent());
        $this->assertSame('smtp.password', $list->json('data.secrets.0.name'));
        $this->assertSame(1, $list->json('data.secrets.0.version'));

        $updated = $this->send($this->device, 'PUT', self::URL.'/smtp.password', ['value' => 'hunter3-secret'])->assertOk();
        $this->assertStringNotContainsString('hunter3-secret', $updated->getContent());
        $this->assertSame(2, $updated->json('data.version'));

        $rotated = $this->send($this->device, 'POST', self::URL.'/smtp.password/rotate', ['value' => 'hunter4-secret'])->assertOk();
        $this->assertStringNotContainsString('hunter4-secret', $rotated->getContent());
        $this->assertSame(3, $rotated->json('data.version'));

        $reveal = $this->send($this->device, 'POST', self::URL.'/smtp.password/reveal')->assertOk();
        $this->assertSame('hunter4-secret', $reveal->json('data.value'));
        $this->assertSame(30, $reveal->json('data.expires_in'));

        $this->assertTrue(VaultAccessLog::query()->where('secret_name', 'smtp.password')->where('action', 'reveal')->where('actor', (string) $admin->id)->exists());
        $this->assertTrue(Activity::query()->where('event', 'vault.revealed')->exists());
        $this->assertSame(['write', 'write', 'rotate', 'reveal'], VaultAccessLog::query()->orderBy('id')->pluck('action')->all());

        foreach (Activity::query()->where('log_name', 'studio')->get() as $activity) {
            $this->assertStringNotContainsString('hunter', json_encode($activity->properties));
        }
        Log::shouldNotHaveReceived('error');

        $log = $this->send($this->device, 'GET', self::URL.'/smtp.password/log')->assertOk();
        $this->assertSame('reveal', $log->json('data.0.action'));
        $this->assertStringNotContainsString('hunter', $log->getContent());
    }

    public function test_the_reveal_and_the_writes_need_a_recent_authentication(): void
    {
        $this->actAs('admin');
        $this->vault()->put('needs.reauth', 'secret-value');
        $this->travel(10)->minutes();

        $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->send($this->device, 'POST', self::URL.'/needs.reauth/reveal')->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->send($this->device, 'POST', self::URL, ['name' => 'other.one', 'value' => 'v'])->assertStatus(403);
        $this->send($this->device, 'DELETE', self::URL.'/needs.reauth')->assertStatus(403);
        $this->assertSame(0, VaultAccessLog::query()->where('action', 'reveal')->count());
    }

    public function test_rollback_and_validation_through_the_api(): void
    {
        $this->actAs('admin');

        $this->send($this->device, 'POST', self::URL, ['name' => 'bad name!', 'value' => 'v'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->send($this->device, 'POST', self::URL, ['name' => 'ok.name', 'value' => ''])->assertStatus(422)->assertJsonValidationErrors('value');
        $this->send($this->device, 'POST', self::URL, ['name' => 'ok.name', 'value' => 'first'])->assertCreated();
        $this->send($this->device, 'POST', self::URL, ['name' => 'ok.name', 'value' => 'again'])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/ok.name/rotate', ['value' => 'second'])->assertOk()->assertJsonPath('data.versions.0.version', 1);

        $this->send($this->device, 'POST', self::URL.'/ok.name/rollback', ['version' => 9])->assertStatus(422)->assertJsonPath('error', 'unknown_version');
        $this->send($this->device, 'POST', self::URL.'/ok.name/rollback', ['version' => 1])->assertOk()->assertJsonPath('data.version', 3);
        $this->assertSame('first', $this->vault()->get('ok.name'));
        $this->send($this->device, 'POST', self::URL.'/missing/rotate', ['value' => 'x'])->assertNotFound();
    }

    public function test_the_platform_settings_store_their_secrets_in_the_vault_and_still_work(): void
    {
        $settings = $this->app->make(PlatformSettings::class);
        $settings->update(['captcha_secret' => 'captcha-secret-value']);

        $this->assertSame('vault:platform.captcha_secret', PlatformSetting::query()->where('key', 'captcha_secret')->value('value'));
        $this->assertSame('captcha-secret-value', $this->vault()->get('platform.captcha_secret'));
        $this->assertSame('captcha-secret-value', config('supabase-auth.captcha.secret'));

        config(['supabase-auth.captcha.secret' => null]);
        $settings->flush();
        $settings->apply();
        $this->assertSame('captcha-secret-value', config('supabase-auth.captcha.secret'));

        $settings->update([], reset: ['captcha_secret']);
        $this->assertNull(VaultSecret::query()->where('name', 'platform.captcha_secret')->first());
    }

    public function test_the_data_migration_moves_the_legacy_encrypted_secrets_and_can_be_reversed(): void
    {
        PlatformSetting::query()->create(['key' => 'captcha_secret', 'value' => Crypt::encryptString('legacy-value')]);
        PlatformSetting::query()->create(['key' => 'sms_twilio_auth_token', 'value' => '']);
        PlatformSetting::query()->create(['key' => 'metrics_interval_unrelated', 'value' => '"x"']);

        $migration = require database_path('migrations/2026_11_20_140100_move_platform_secrets_to_vault.php');
        $migration->up();

        $this->assertSame('vault:platform.captcha_secret', PlatformSetting::query()->where('key', 'captcha_secret')->value('value'));
        $this->assertSame('', PlatformSetting::query()->where('key', 'sms_twilio_auth_token')->value('value'));
        $this->assertSame('legacy-value', $this->vault()->get('platform.captcha_secret'));

        $settings = $this->app->make(PlatformSettings::class);
        $settings->flush();
        $settings->apply();
        $this->assertSame('legacy-value', config('supabase-auth.captcha.secret'));

        $migration->up();
        $this->assertSame(1, VaultSecret::query()->count());

        $migration->down();
        $this->assertSame('legacy-value', Crypt::decryptString((string) PlatformSetting::query()->where('key', 'captcha_secret')->value('value')));
        $this->assertSame(0, VaultSecret::query()->count());
    }

    public function test_a_secret_used_by_a_component_cannot_be_deleted(): void
    {
        $this->actAs('admin');
        $this->app->make(PlatformSettings::class)->update(['captcha_secret' => 'in-use']);

        $list = $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->assertSame(['platform_settings:captcha_secret'], $list->json('data.secrets.0.used_by'));

        $this->send($this->device, 'DELETE', self::URL.'/platform.captcha_secret')->assertStatus(409)->assertJsonPath('error', 'in_use');
        $this->assertSame(1, VaultSecret::query()->count());

        $this->vault()->put('free.one', 'x');
        $this->send($this->device, 'DELETE', self::URL.'/free.one')->assertOk();
        $this->assertNull(VaultSecret::query()->where('name', 'free.one')->first());
        $this->assertTrue(VaultAccessLog::query()->where('secret_name', 'free.one')->where('action', 'delete')->exists());
    }

    public function test_system_reads_are_logged_once_per_window(): void
    {
        $this->vault()->put('cached.one', 'x');
        $this->vault()->get('cached.one', 'sms');
        $this->vault()->get('cached.one', 'sms');
        $this->vault()->get('cached.one', 'payments');

        $this->assertSame(2, VaultAccessLog::query()->where('action', 'read')->count());
        $this->assertNotNull(VaultSecret::query()->firstOrFail()->last_accessed_at);
    }
}
