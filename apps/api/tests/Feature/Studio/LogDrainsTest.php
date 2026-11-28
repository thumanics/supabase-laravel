<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\LogDrain;
use App\Models\User;
use App\Services\Studio\LogDrains\HostResolver;
use App\Services\Studio\LogDrains\LogDrainBuffer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Log drains (/api/studio/log-drains): who may use it, what is
 * validated (addresses included), that secrets never come back and are
 * encrypted at rest, and the audit of every write.
 */
class LogDrainsTest extends AuthTestCase
{
    private const URL = '/api/studio/log-drains';

    private const SECRET = 'sup3r-secret-value-123';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'collector.example.com' => ['93.184.216.34'],
                    'loki.lan' => ['10.0.0.5'],
                    'meta.example.com' => ['169.254.169.254'],
                    'rebind.example.com' => ['93.184.216.34', '169.254.169.254'],
                    default => [],
                };
            }
        });
        LogDrainBuffer::forgetActive();
    }

    public function test_only_an_administrator_uses_the_screen(): void
    {
        $this->assertSame(401, $this->send($this->device, 'GET', self::URL)->status());
        $this->assertSame(401, $this->send($this->device, 'POST', self::URL, $this->http())->status());

        $this->actAs('user');

        $this->send($this->device, 'GET', self::URL)->assertForbidden();
        $this->send($this->device, 'POST', self::URL, $this->http())->assertForbidden();
        $this->assertSame(0, LogDrain::query()->count());
    }

    public function test_the_list_starts_empty_and_describes_the_options(): void
    {
        // The installation allows private networks here (STUDIO_LOG_DRAINS_ALLOW_PRIVATE, off by default).
        config(['studio.log_drains.allow_private_networks' => true]);
        $this->actAs('admin');

        $this->send($this->device, 'GET', self::URL)->assertOk()
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.meta.types', ['http', 'loki', 'sentry', 's3'])
            ->assertJsonPath('data.meta.sources', ['application', 'activity', 'auth'])
            ->assertJsonPath('data.meta.allow_private_networks', true)
            ->assertJsonPath('data.meta.buffer.max', 50000);
    }

    public function test_a_drain_is_created_without_ever_returning_its_secret(): void
    {
        $admin = $this->actAs('admin');

        $response = $this->send($this->device, 'POST', self::URL, $this->http())->assertCreated()
            ->assertJsonPath('data.name', 'Collector')
            ->assertJsonPath('data.type', 'http')
            ->assertJsonPath('data.secrets_configured', ['header_value'])
            ->assertJsonPath('data.settings.header_name', 'Authorization')
            ->assertJsonPath('data.status.state', 'idle');

        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertArrayNotHasKey('secrets', $response->json('data'));

        $list = $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $list->getContent());

        $stored = DB::table('log_drains')->first();
        $this->assertStringNotContainsString(self::SECRET, json_encode($stored));
        $this->assertNotNull($stored->secrets);
        $this->assertSame(['header_value' => self::SECRET], LogDrain::query()->first()->secretValues());

        $logged = Activity::query()->where('event', 'log_drain.created')->first();
        $this->assertNotNull($logged);
        $this->assertSame($admin->id, $logged->causer_id);
        $this->assertStringNotContainsString(self::SECRET, json_encode($logged->properties));
        $this->assertSame(['header_value'], $logged->properties['secrets_set']);
    }

    public function test_writes_need_a_recent_authentication(): void
    {
        $this->actAs('admin');
        $this->send($this->device, 'POST', self::URL, $this->http())->assertCreated();
        $id = LogDrain::query()->value('id');

        $this->travel(10)->minutes();

        $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->send($this->device, 'POST', self::URL, $this->http(['name' => 'Other']))->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->send($this->device, 'PUT', self::URL.'/'.$id, ['enabled' => false])->assertStatus(403);
        $this->send($this->device, 'POST', self::URL.'/'.$id.'/test')->assertStatus(403);
        $this->send($this->device, 'DELETE', self::URL.'/'.$id)->assertStatus(403);

        $this->assertSame(1, LogDrain::query()->count());
        $this->assertTrue(LogDrain::query()->first()->enabled);
    }

    public function test_an_update_keeps_the_secret_unless_it_is_sent_or_cleared(): void
    {
        $this->actAs('admin');
        $id = (int) $this->send($this->device, 'POST', self::URL, $this->http())->assertCreated()->json('data.id');

        $this->send($this->device, 'PUT', self::URL.'/'.$id, ['name' => 'Renamed'])
            ->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.secrets_configured', ['header_value']);
        $this->assertSame(self::SECRET, LogDrain::query()->find($id)->secretValues()['header_value']);

        // Another destination never inherits the stored credential.
        $this->send($this->device, 'PUT', self::URL.'/'.$id, ['settings' => ['url' => 'https://collector.example.com/v2']])
            ->assertStatus(422)->assertJsonValidationErrors('secrets.header_value');
        $this->assertSame('https://collector.example.com/ingest', LogDrain::query()->find($id)->settings['url']);

        $this->send($this->device, 'PUT', self::URL.'/'.$id, ['settings' => ['url' => 'https://collector.example.com/v2'], 'secrets' => ['header_value' => 'rotated-value-456']])
            ->assertOk()->assertJsonPath('data.settings.url', 'https://collector.example.com/v2');
        $this->assertSame('rotated-value-456', LogDrain::query()->find($id)->secretValues()['header_value']);

        $this->send($this->device, 'PUT', self::URL.'/'.$id, ['settings' => ['header_name' => ''], 'clear_secrets' => ['header_value']])
            ->assertOk()->assertJsonPath('data.secrets_configured', []);

        $this->send($this->device, 'PUT', self::URL.'/'.$id, ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.status.state', 'disabled');

        $this->send($this->device, 'PUT', self::URL.'/'.$id, ['type' => 'loki'])->assertStatus(422)->assertJsonValidationErrors('type');

        $updates = Activity::query()->where('event', 'log_drain.updated')->get();
        $this->assertCount(4, $updates);
        $this->assertStringNotContainsString('rotated-value-456', json_encode($updates->map->properties));
    }

    public function test_a_drain_is_deleted_and_an_unknown_one_is_not_found(): void
    {
        $this->actAs('admin');
        $id = (int) $this->send($this->device, 'POST', self::URL, $this->http())->assertCreated()->json('data.id');

        $this->send($this->device, 'DELETE', self::URL.'/'.$id)->assertNoContent();
        $this->assertSame(0, LogDrain::query()->count());
        $this->assertNotNull(Activity::query()->where('event', 'log_drain.deleted')->first());

        $this->send($this->device, 'DELETE', self::URL.'/'.$id)->assertNotFound();
        $this->send($this->device, 'PUT', self::URL.'/999999', ['enabled' => true])->assertNotFound();
        $this->send($this->device, 'POST', self::URL.'/999999/test')->assertNotFound();
    }

    public function test_the_fields_of_each_type_are_validated(): void
    {
        // The installation allows private networks here (STUDIO_LOG_DRAINS_ALLOW_PRIVATE, off by default).
        config(['studio.log_drains.allow_private_networks' => true]);
        $this->actAs('admin');

        $this->send($this->device, 'POST', self::URL, ['name' => 'x', 'type' => 'carrier-pigeon', 'sources' => ['application'], 'min_level' => 'info'])
            ->assertStatus(422)->assertJsonValidationErrors('type');
        $this->send($this->device, 'POST', self::URL, $this->http(['sources' => ['nope']]))->assertStatus(422)->assertJsonValidationErrors('sources.0');
        $this->send($this->device, 'POST', self::URL, $this->http(['sources' => []]))->assertStatus(422)->assertJsonValidationErrors('sources');
        $this->send($this->device, 'POST', self::URL, $this->http(['min_level' => 'loud']))->assertStatus(422)->assertJsonValidationErrors('min_level');
        $this->send($this->device, 'POST', self::URL, $this->http(['secrets' => []]))->assertStatus(422)->assertJsonValidationErrors('secrets.header_value');

        $this->send($this->device, 'POST', self::URL, $this->loki(['settings' => ['url' => 'http://loki.lan:3100', 'auth' => 'basic']]))
            ->assertStatus(422)->assertJsonValidationErrors(['settings.username', 'secrets.password']);
        $this->send($this->device, 'POST', self::URL, $this->loki(['settings' => ['url' => 'http://loki.lan:3100', 'auth' => 'bearer']]))
            ->assertStatus(422)->assertJsonValidationErrors('secrets.token');

        $this->send($this->device, 'POST', self::URL, $this->sentry('not a dsn'))->assertStatus(422)->assertJsonValidationErrors('secrets.dsn');
        $this->send($this->device, 'POST', self::URL, $this->sentry('https://abc@collector.example.com/42', ['sources' => ['activity']]))
            ->assertStatus(422)->assertJsonValidationErrors('sources.0');
        $this->send($this->device, 'POST', self::URL, $this->sentry('https://abc@collector.example.com/42', ['min_level' => 'info']))
            ->assertStatus(422)->assertJsonValidationErrors('min_level');

        $this->send($this->device, 'POST', self::URL, $this->s3(['secrets' => []]))->assertStatus(422)->assertJsonValidationErrors(['secrets.key', 'secrets.secret']);
        $this->send($this->device, 'POST', self::URL, $this->s3(['settings' => ['bucket' => 'UPPER', 'region' => 'eu-west-1']]))->assertStatus(422)->assertJsonValidationErrors('settings.bucket');

        $this->assertSame(0, LogDrain::query()->count());

        $this->send($this->device, 'POST', self::URL, $this->loki(['settings' => ['url' => 'http://loki.lan:3100', 'auth' => 'basic', 'username' => 'u'], 'secrets' => ['password' => 'p-123456']]))->assertCreated();
        $this->send($this->device, 'POST', self::URL, $this->sentry('https://abc@collector.example.com/42'))->assertCreated();
        $this->send($this->device, 'POST', self::URL, $this->s3())->assertCreated()->assertJsonPath('data.secrets_configured', ['key', 'secret']);
        $this->send($this->device, 'POST', self::URL, $this->http())->assertCreated();
        $this->send($this->device, 'POST', self::URL, $this->http())->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_addresses_of_the_metadata_service_are_always_refused(): void
    {
        $this->actAs('admin');

        foreach ([
            'http://169.254.169.254/latest/meta-data',
            'http://[fd00:ec2::254]/',
            'http://[fe80::1]/',
            'http://[::ffff:169.254.169.254]/',
            'https://meta.example.com/x',
            'https://rebind.example.com/x',
        ] as $url) {
            $this->send($this->device, 'POST', self::URL, $this->http(['settings' => ['url' => $url]]))
                ->assertStatus(422)->assertJsonValidationErrors('settings.url');
        }

        config(['studio.log_drains.allow_private_networks' => false]);

        foreach (['http://169.254.169.254/', 'http://127.0.0.1:8080/', 'http://10.1.2.3/', 'http://192.168.1.10/', 'http://172.16.0.1/', 'http://[::1]/', 'http://100.64.0.1/', 'http://loki.lan/'] as $url) {
            $response = $this->send($this->device, 'POST', self::URL, $this->http(['settings' => ['url' => $url]]))->assertStatus(422);
            $this->assertArrayHasKey('settings.url', $response->json('errors'), $url);
        }

        $this->send($this->device, 'POST', self::URL, $this->http(['settings' => ['url' => 'https://collector.example.com/x']]))->assertCreated();
    }

    public function test_private_networks_are_allowed_when_switched_on_but_not_other_schemes_nor_unknown_hosts(): void
    {
        // The installation allows private networks here (STUDIO_LOG_DRAINS_ALLOW_PRIVATE, off by default).
        config(['studio.log_drains.allow_private_networks' => true]);
        $this->actAs('admin');

        $this->send($this->device, 'POST', self::URL, $this->http(['name' => 'lan', 'settings' => ['url' => 'http://10.1.2.3:8080/in']]))->assertCreated();
        $this->send($this->device, 'POST', self::URL, $this->http(['name' => 'lan2', 'settings' => ['url' => 'http://loki.lan/in']]))->assertCreated();

        foreach (['ftp://collector.example.com/x', 'file:///etc/passwd', 'collector.example.com', 'https://user:pw@collector.example.com/', 'https://nowhere.example.com/'] as $url) {
            $this->send($this->device, 'POST', self::URL, $this->http(['name' => 'bad', 'settings' => ['url' => $url]]))
                ->assertStatus(422)->assertJsonValidationErrors('settings.url');
        }
    }

    public function test_the_test_event_reports_success_and_the_header(): void
    {
        $this->actAs('admin');
        $id = (int) $this->send($this->device, 'POST', self::URL, $this->http())->assertCreated()->json('data.id');
        Http::fake(['collector.example.com/*' => Http::response('', 204)]);

        $this->send($this->device, 'POST', self::URL.'/'.$id.'/test')->assertOk()->assertJsonPath('data.ok', true);

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->url() === 'https://collector.example.com/ingest'
                && $request->hasHeader('Authorization', self::SECRET)
                && is_array($body) && array_is_list($body) && count($body) === 1
                && $body[0]['message'] === 'Test event sent from Studio > Log drains';
        });
        $this->assertNotNull(Activity::query()->where('event', 'log_drain.tested')->first());
    }

    public function test_a_failed_test_event_says_why_without_leaking_the_secret(): void
    {
        $this->actAs('admin');
        $id = (int) $this->send($this->device, 'POST', self::URL, $this->http())->assertCreated()->json('data.id');
        Http::fake(['collector.example.com/*' => Http::response('bad token '.self::SECRET, 401)]);

        $response = $this->send($this->device, 'POST', self::URL.'/'.$id.'/test')->assertOk()->assertJsonPath('data.ok', false);

        $this->assertStringContainsString('HTTP 401', $response->json('data.message'));
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertStringNotContainsString(self::SECRET, json_encode(Activity::query()->where('event', 'log_drain.tested')->first()->properties));
    }

    public function test_an_address_with_a_query_string_or_a_fragment_is_refused(): void
    {
        $this->actAs('admin');

        foreach (['https://collector.example.com/in?api_key=abc', 'https://collector.example.com/in#frag', 'https://collector.example.com/in?'] as $url) {
            $this->send($this->device, 'POST', self::URL, $this->http(['settings' => ['url' => $url]]))
                ->assertStatus(422)->assertJsonValidationErrors('settings.url');
        }

        $s3 = ['type' => 's3', 'settings' => ['endpoint' => 'https://collector.example.com?X-Amz-Signature=1', 'region' => 'r', 'bucket' => 'bkt'], 'secrets' => ['key' => 'k', 'secret' => 's']];
        $this->send($this->device, 'POST', self::URL, $this->http($s3))->assertStatus(422)->assertJsonValidationErrors('settings.endpoint');
        $this->assertSame(0, LogDrain::query()->count());
    }

    public function test_the_bucket_name_follows_the_s3_rules(): void
    {
        $this->actAs('admin');
        $base = ['type' => 's3', 'settings' => ['region' => 'r'], 'secrets' => ['key' => 'k', 'secret' => 's']];

        foreach (['a..b', '192.168.1.1', 'xn--abc', 'sthree-abc', 'my-bucket-s3alias', 'x--ol-s3', 'AB', 'Upper'] as $bucket) {
            $this->send($this->device, 'POST', self::URL, $this->http(array_merge($base, ['settings' => ['region' => 'r', 'bucket' => $bucket]])))
                ->assertStatus(422)->assertJsonValidationErrors('settings.bucket');
        }

        $this->send($this->device, 'POST', self::URL, $this->http(array_merge($base, ['settings' => ['region' => 'r', 'bucket' => 'my.bucket-01']])))->assertCreated();
    }

    public function test_the_activity_entry_logs_the_address_without_a_stored_query(): void
    {
        $this->actAs('admin');
        $id = (int) $this->send($this->device, 'POST', self::URL, $this->http())->assertCreated()->json('data.id');
        $drain = LogDrain::query()->findOrFail($id);
        $drain->settings = ['url' => 'https://collector.example.com/in?api_key=LEAK#x'];
        $drain->save();

        $this->send($this->device, 'DELETE', self::URL.'/'.$id)->assertNoContent();

        $logged = Activity::query()->where('event', 'log_drain.deleted')->firstOrFail();
        $this->assertStringNotContainsString('LEAK', json_encode($logged->properties));
        $this->assertSame('https://collector.example.com/in', $logged->properties['settings']['url']);
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            $base[$key] = $key === 'settings' ? array_merge($base['settings'] ?? [], $value) : $value;
        }

        return $base;
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function http(array $override = []): array
    {
        return $this->merge([
            'name' => 'Collector',
            'type' => 'http',
            'enabled' => true,
            'sources' => ['application', 'activity'],
            'min_level' => 'warning',
            'settings' => ['url' => 'https://collector.example.com/ingest', 'header_name' => 'Authorization'],
            'secrets' => ['header_value' => self::SECRET],
        ], $override);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function loki(array $override = []): array
    {
        return $this->merge([
            'name' => 'Loki',
            'type' => 'loki',
            'sources' => ['application'],
            'min_level' => 'info',
            'settings' => ['url' => 'http://loki.lan:3100', 'auth' => 'none'],
        ], $override);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function sentry(string $dsn, array $override = []): array
    {
        return $this->merge([
            'name' => 'Sentry',
            'type' => 'sentry',
            'sources' => ['application'],
            'min_level' => 'error',
            'secrets' => ['dsn' => $dsn],
        ], $override);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function s3(array $override = []): array
    {
        return $this->merge([
            'name' => 'Archive',
            'type' => 's3',
            'sources' => ['application', 'activity', 'auth'],
            'min_level' => 'info',
            'settings' => ['endpoint' => 'https://collector.example.com', 'region' => 'eu-west-1', 'bucket' => 'logs-bucket', 'path_style' => true],
            'secrets' => ['key' => 'AKIAEXAMPLE', 'secret' => 'sekret-key-value'],
        ], $override);
    }
}
