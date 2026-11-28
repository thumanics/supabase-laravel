<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Logging\LogDrainHandler;
use App\Models\LogDrain;
use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\HostResolver;
use App\Services\Studio\LogDrains\LogDrainBuffer;
use App\Services\Studio\LogDrains\LogDrainDisks;
use App\Services\Studio\LogDrains\LogRedactor;
use App\Services\Studio\LogDrains\UnsafeDestination;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Monolog\Level;
use Monolog\LogRecord;
use SupabaseLaravel\Auth\Models\AuditLog;
use Tests\TestCase;

/**
 * The buffer, the log handler, the redaction, the delivery to each type of
 * destination (HTTP faked, S3 on a fake disk), the cursor, the backoff and
 * the guard against recursion.
 */
class LogDrainDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'tok-very-secret-777';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return $host === 'sink.example.com' ? ['93.184.216.34'] : [];
            }
        });
        config(['studio.log_drains.settle_seconds' => 0]);
        LogDrainBuffer::forgetActive();
    }

    public function test_the_default_stack_carries_the_handler_and_the_command_is_scheduled(): void
    {
        $this->assertContains('log_drain', config('logging.channels.stack.channels'));
        $this->assertSame(LogDrainHandler::class, config('logging.channels.log_drain.handler'));
        Artisan::call('schedule:list');
        $this->assertStringContainsString('logs:drain', Artisan::output());
    }

    public function test_nothing_is_buffered_without_an_enabled_drain_and_only_what_it_wants(): void
    {
        $this->log('error', 'nobody listens');
        $this->assertSame(0, DB::table('log_drain_events')->count());

        $this->drain(['enabled' => false]);
        $this->log('error', 'disabled drain');
        $this->assertSame(0, DB::table('log_drain_events')->count());

        $this->drain(['name' => 'on', 'min_level' => 'warning', 'sources' => ['application']]);
        $this->log('info', 'too quiet');
        $this->log('warning', 'loud enough');
        $this->log('critical', 'very loud');

        $this->assertSame(['loud enough', 'very loud'], DB::table('log_drain_events')->orderBy('id')->pluck('message')->all());
        $this->assertSame('application', DB::table('log_drain_events')->value('source'));
    }

    public function test_the_handler_is_safe_when_the_table_is_missing_or_the_database_fails(): void
    {
        $this->drain();
        Schema::drop('log_drain_events');
        LogDrainBuffer::forgetActive();

        $this->log('error', 'no table');
        $this->assertFalse(Schema::hasTable('log_drain_events'));

        LogDrainBuffer::forgetActive();
        $handler = new LogDrainHandler;
        $this->assertFalse($handler->handle($this->record('error', 'direct', ['exception' => new \RuntimeException('boom')])));
    }

    public function test_the_buffer_has_its_own_session_so_a_log_never_breaks_nor_loses_to_the_callers_transaction(): void
    {
        config(['studio.log_drains.connection' => 'pgsql_log']);
        $log = DB::connection('pgsql_log');

        try {
            $this->drain(['name' => 'isolated']);
            $this->assertTrue($log->table('log_drains')->where('name', 'isolated')->exists());

            // Under the role of a row level security request, which has no
            // privilege on the buffer: the handler must not abort the transaction.
            DB::statement('SET LOCAL ROLE authenticated');
            $this->log('error', 'under a role');
            $this->assertSame(1, (int) DB::selectOne('select 1 as one')->one);
            DB::statement('RESET ROLE');

            // A transaction that rolls back keeps its log.
            DB::beginTransaction();
            $this->log('error', 'before a rollback');
            DB::rollBack();

            $this->assertSame(['under a role', 'before a rollback'], $log->table('log_drain_events')->orderBy('id')->pluck('message')->all());
        } finally {
            $log->table('log_drain_events')->delete();
            $log->table('log_drains')->delete();
        }
    }

    public function test_the_activity_log_and_the_audit_trail_are_sources(): void
    {
        $this->drain(['sources' => ['activity', 'auth']]);

        activity('studio')->event('thing.done')->withProperties(['name' => 'x', 'password' => 'hunter2'])->log('studio thing');
        AuditLog::query()->create(['event' => 'login_failed', 'ip' => '10.0.0.1', 'payload' => ['email' => 'a@b.c', 'token' => 'abc']]);
        AuditLog::query()->create(['event' => 'login', 'ip' => '10.0.0.1']);

        $rows = DB::table('log_drain_events')->orderBy('id')->get();
        $this->assertSame(['activity', 'auth', 'auth'], $rows->pluck('source')->all());
        $this->assertSame('studio thing', $rows[0]->message);
        $this->assertSame([200, 300, 200], $rows->pluck('level')->map(fn ($l) => (int) $l)->all());
        $this->assertStringNotContainsString('hunter2', $rows[0]->context);
        $this->assertStringNotContainsString('"abc"', $rows[1]->context);
        $this->assertStringContainsString('"properties"', $rows[0]->context);
    }

    public function test_secrets_are_masked_before_they_reach_the_buffer(): void
    {
        $this->drain();

        $this->log('error', "alter role app password 'hunter2'; Authorization: Bearer abcdef1234567890", [
            'password' => 'hunter2',
            'user' => ['api_key' => 'k-1', 'Authorization' => 'Bearer xyz', 'name' => 'Zoé', 'cookie' => 'a=b', 'client_secret' => 's', 'nested' => ['token' => 't']],
            'url' => 'https://x.test/cb?access_token=abc123&ok=1',
            'headers' => ['Cookie' => 'session=1', 'Accept' => 'json'],
        ]);

        $row = DB::table('log_drain_events')->first();
        $context = json_decode($row->context, true);

        $this->assertStringNotContainsString('hunter2', $row->message.$row->context);
        $this->assertStringNotContainsString('abcdef1234567890', $row->message);
        $this->assertSame('***', $context['password']);
        $this->assertSame('***', $context['user']['api_key']);
        $this->assertSame('***', $context['user']['Authorization']);
        $this->assertSame('***', $context['user']['cookie']);
        $this->assertSame('***', $context['user']['client_secret']);
        $this->assertSame('***', $context['user']['nested']['token']);
        $this->assertSame('Zoé', $context['user']['name']);
        $this->assertSame('***', $context['headers']['Cookie']);
        $this->assertSame('json', $context['headers']['Accept']);
        $this->assertStringContainsString('access_token=***', $context['url']);
        $this->assertStringContainsString('ok=1', $context['url']);
    }

    public function test_the_redactor_describes_exceptions_and_scrubs_invalid_utf8(): void
    {
        $clean = LogRedactor::context(['exception' => new \RuntimeException('failed with password=abc123'), 'bad' => "caf\xE9", 'obj' => new \stdClass]);

        $this->assertSame(\RuntimeException::class, $clean['exception']['class']);
        $this->assertStringNotContainsString('abc123', $clean['exception']['message']);
        $this->assertNotEmpty($clean['exception']['trace']);
        $this->assertTrue(mb_check_encoding($clean['bad'], 'UTF-8'));
        $this->assertSame('[stdClass]', $clean['obj']);
        $this->assertNotFalse(json_encode($clean));
    }

    public function test_a_http_drain_ships_a_batch_advances_its_cursor_and_the_buffer_is_purged(): void
    {
        $drain = $this->drain(['settings' => ['url' => 'https://sink.example.com/in', 'header_name' => 'X-Api-Key'], 'secrets' => ['header_value' => self::SECRET]]);
        Http::fake(['sink.example.com/*' => Http::response('', 202)]);

        $this->log('error', 'first', ['order' => 1]);
        $this->log('warning', 'second', ['order' => 2]);

        $this->artisan('logs:drain')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->method() === 'POST'
                && $request->hasHeader('X-Api-Key', self::SECRET)
                && array_column($body, 'message') === ['first', 'second']
                && $body[0]['level'] === 'error' && $body[0]['source'] === 'application'
                && $body[0]['context']['order'] === 1;
        });

        $drain->refresh();
        $this->assertSame(2, $drain->delivered_total);
        $this->assertNotNull($drain->last_success_at);
        $this->assertNull($drain->last_error);
        $this->assertSame(0, $drain->consecutive_failures);
        $this->assertSame(0, DB::table('log_drain_events')->count());

        $this->artisan('logs:drain')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_a_drain_that_starts_later_does_not_replay_and_events_wait_for_each_drain(): void
    {
        $a = $this->drain(['name' => 'a']);
        Http::fake(['sink.example.com/*' => Http::response('', 200)]);
        $this->log('error', 'early');

        $b = $this->drain(['name' => 'b', 'cursor_id' => (int) DB::table('log_drain_events')->max('id')]);
        $this->log('error', 'late');

        $this->artisan('logs:drain')->assertSuccessful();

        $this->assertSame(2, $a->refresh()->delivered_total);
        $this->assertSame(1, $b->refresh()->delivered_total);
        $this->assertSame(0, DB::table('log_drain_events')->count());
    }

    public function test_each_run_ships_at_most_one_batch_per_drain(): void
    {
        config(['studio.log_drains.batch_size' => 5]);
        $drain = $this->drain();
        Http::fake(['sink.example.com/*' => Http::response('', 200)]);

        for ($i = 1; $i <= 12; $i++) {
            $this->log('error', 'event '.$i);
        }

        $this->artisan('logs:drain')->assertSuccessful();
        $this->assertSame(5, $drain->refresh()->delivered_total);
        $this->assertSame(7, DB::table('log_drain_events')->count());

        $this->artisan('logs:drain')->assertSuccessful();
        $this->artisan('logs:drain')->assertSuccessful();
        $this->assertSame(12, $drain->refresh()->delivered_total);
        $this->assertSame(0, DB::table('log_drain_events')->count());
        Http::assertSentCount(3);
    }

    public function test_the_levels_and_sources_of_each_drain_filter_what_it_receives(): void
    {
        $quiet = $this->drain(['name' => 'quiet', 'min_level' => 'error', 'sources' => ['application']]);
        $chatty = $this->drain(['name' => 'chatty', 'min_level' => 'debug', 'sources' => ['application', 'activity']]);
        Http::fake(['sink.example.com/*' => Http::response('', 200)]);

        $this->log('debug', 'tiny');
        $this->log('error', 'big');
        activity('studio')->log('audited');

        $this->artisan('logs:drain')->assertSuccessful();

        $this->assertSame(1, $quiet->refresh()->delivered_total);
        $this->assertSame(3, $chatty->refresh()->delivered_total);
    }

    public function test_a_failure_backs_off_exponentially_then_recovers(): void
    {
        $drain = $this->drain(['settings' => ['url' => 'https://sink.example.com/in', 'header_name' => 'X-Api-Key'], 'secrets' => ['header_value' => self::SECRET]]);
        $status = 503;
        Http::fake(function () use (&$status) {
            return Http::response('echo '.self::SECRET, $status);
        });
        $this->log('error', 'will wait');

        $this->artisan('logs:drain')->assertSuccessful();
        $drain->refresh();
        $this->assertSame(1, $drain->consecutive_failures);
        $this->assertSame(0, $drain->cursor_id);
        $this->assertStringContainsString('HTTP 503', $drain->last_error);
        $this->assertStringNotContainsString(self::SECRET, $drain->last_error);
        $this->assertEqualsWithDelta(30, now()->diffInSeconds($drain->next_attempt_at, false), 2);
        $this->assertSame(1, DB::table('log_drain_events')->count());

        // Still waiting: no new request.
        $this->artisan('logs:drain')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travel(31)->seconds();
        $this->artisan('logs:drain')->assertSuccessful();
        $drain->refresh();
        $this->assertSame(2, $drain->consecutive_failures);
        $this->assertEqualsWithDelta(60, now()->diffInSeconds($drain->next_attempt_at, false), 2);

        $status = 200;
        $this->travel(61)->seconds();
        $this->artisan('logs:drain')->assertSuccessful();

        $drain->refresh();
        $this->assertSame(0, $drain->consecutive_failures);
        $this->assertNull($drain->next_attempt_at);
        $this->assertNull($drain->last_error);
        $this->assertSame(1, $drain->delivered_total);
        $this->assertSame(0, DB::table('log_drain_events')->count());
    }

    public function test_the_backoff_is_capped(): void
    {
        config(['studio.log_drains.max_backoff_seconds' => 100]);
        $drain = $this->drain(['consecutive_failures' => 20]);
        Http::fake(['sink.example.com/*' => Http::response('', 500)]);
        $this->log('error', 'x');

        $this->artisan('logs:drain')->assertSuccessful();

        $this->assertEqualsWithDelta(100, now()->diffInSeconds($drain->refresh()->next_attempt_at, false), 2);
    }

    public function test_a_batch_the_destination_rejects_for_good_is_dropped(): void
    {
        $drain = $this->drain();
        Http::fake(['sink.example.com/*' => Http::response('invalid payload', 400)]);
        $this->log('error', 'poison');

        $this->artisan('logs:drain')->assertSuccessful();

        $drain->refresh();
        $this->assertSame(1, $drain->dropped_total);
        $this->assertSame(0, $drain->consecutive_failures);
        $this->assertNull($drain->next_attempt_at);
        $this->assertStringContainsString('HTTP 400', $drain->last_error);
        $this->assertSame(0, DB::table('log_drain_events')->count());
    }

    public function test_what_a_delivery_logs_is_not_exported_again(): void
    {
        $drain = $this->drain();
        Http::fake(function (Request $request) {
            // A destination (or the HTTP stack) that logs while it delivers.
            Log::channel('log_drain')->error('logged during the delivery');
            Log::channel('log_drain')->error('and again');

            return Http::response('', 500);
        });
        $this->log('error', 'the only one');

        $this->artisan('logs:drain')->assertSuccessful();
        $this->artisan('logs:drain', ['--force' => true])->assertSuccessful();

        $this->assertSame(['the only one'], DB::table('log_drain_events')->pluck('message')->all());
        $this->assertSame(2, $drain->refresh()->consecutive_failures);
    }

    public function test_a_destination_exception_never_reaches_the_command(): void
    {
        $drain = $this->drain();
        Http::fake(fn () => throw new \RuntimeException('socket exploded '.self::SECRET));
        $this->log('error', 'x');

        $this->artisan('logs:drain')->assertSuccessful();

        $this->assertSame(1, $drain->refresh()->consecutive_failures);
        $this->assertStringContainsString('Request failed', $drain->last_error);
    }

    public function test_the_buffer_never_holds_more_than_its_cap(): void
    {
        config(['studio.log_drains.buffer_max' => 100]);
        $drain = $this->drain(['enabled' => false]);
        $drain->enabled = true;
        $drain->consecutive_failures = 1;
        $drain->next_attempt_at = now()->addHour();
        $drain->save();

        for ($i = 1; $i <= 260; $i++) {
            $this->log('error', 'event '.$i);
        }

        // The push only trims by lottery; the run of the command always does.
        $this->artisan('logs:drain')->assertSuccessful();

        $this->assertSame(100, DB::table('log_drain_events')->count());
        $this->assertSame('event 260', DB::table('log_drain_events')->orderByDesc('id')->value('message'));
        $this->assertSame('event 161', DB::table('log_drain_events')->orderBy('id')->value('message'));
    }

    public function test_loki_receives_labelled_streams_with_basic_auth(): void
    {
        config(['app.name' => 'Studio App', 'app.env' => 'testing']);
        $drain = $this->drain([
            'type' => 'loki',
            'settings' => ['url' => 'https://sink.example.com', 'auth' => 'basic', 'username' => 'grafana', 'tenant_id' => 'acme'],
            'secrets' => ['password' => self::SECRET],
            'sources' => ['application', 'activity'],
        ]);
        Http::fake(['sink.example.com/*' => Http::response('', 204)]);

        $this->log('error', 'broke', ['k' => 'v']);
        $this->log('info', 'fine');
        activity('studio')->log('audited');

        $this->artisan('logs:drain')->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            $streams = collect($request->data()['streams']);
            $labels = $streams->pluck('stream');

            return $request->url() === 'https://sink.example.com/loki/api/v1/push'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('grafana:'.self::SECRET))
                && $request->hasHeader('X-Scope-OrgID', 'acme')
                && $streams->count() === 3
                && $labels->contains(['app' => 'Studio_App', 'env' => 'testing', 'source' => 'application', 'level' => 'error'])
                && $labels->contains(['app' => 'Studio_App', 'env' => 'testing', 'source' => 'activity', 'level' => 'info'])
                && preg_match('/^\d{19}$/', $streams[0]['values'][0][0]) === 1
                && str_contains($streams->firstWhere('stream.level', 'error')['values'][0][1], '"message":"broke"');
        });
        $this->assertSame(3, $drain->refresh()->delivered_total);
    }

    public function test_loki_with_a_bearer_token_and_a_full_push_url(): void
    {
        $this->drain([
            'type' => 'loki',
            'settings' => ['url' => 'https://sink.example.com/loki/api/v1/push', 'auth' => 'bearer'],
            'secrets' => ['token' => self::SECRET],
        ]);
        Http::fake(['sink.example.com/*' => Http::response('', 204)]);
        $this->log('error', 'x');

        $this->artisan('logs:drain')->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sink.example.com/loki/api/v1/push'
            && $request->hasHeader('Authorization', 'Bearer '.self::SECRET));
    }

    public function test_sentry_receives_envelopes_for_errors_only(): void
    {
        $drain = $this->drain([
            'type' => 'sentry',
            'min_level' => 'error',
            'secrets' => ['dsn' => 'https://publickey123@sink.example.com/sentry/42'],
        ]);
        Http::fake(['sink.example.com/*' => Http::response('{"id":"x"}', 200)]);

        $this->log('warning', 'ignored');
        $this->log('error', 'kaboom', ['exception' => new \RuntimeException('bad thing')]);
        $this->log('critical', 'worse');

        $this->assertSame(2, DB::table('log_drain_events')->count());

        $this->artisan('logs:drain')->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            $lines = explode("\n", $request->body());
            $event = json_decode($lines[2], true);

            return $request->url() === 'https://sink.example.com/sentry/api/42/envelope/'
                && str_contains($request->header('X-Sentry-Auth')[0], 'sentry_key=publickey123')
                && $request->hasHeader('Content-Type', 'application/x-sentry-envelope')
                && json_decode($lines[1], true) === ['type' => 'event']
                && $event['message']['formatted'] === 'kaboom'
                && $event['level'] === 'error'
                && (($event['exception']['values'][0]['type'] ?? null) === \RuntimeException::class || $event['message']['formatted'] === 'worse');
        });
        $this->assertSame(2, $drain->refresh()->delivered_total);
    }

    public function test_sentry_keeps_the_events_it_could_not_send_for_the_next_run(): void
    {
        $drain = $this->drain(['type' => 'sentry', 'min_level' => 'error', 'secrets' => ['dsn' => 'https://k@sink.example.com/7']]);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            return ++$calls === 1 ? Http::response('', 200) : Http::response('', 503);
        });

        $this->log('error', 'one');
        $this->log('error', 'two');
        $this->log('error', 'three');

        $this->artisan('logs:drain')->assertSuccessful();

        $drain->refresh();
        $this->assertSame(1, $drain->delivered_total);
        $this->assertSame(1, $drain->consecutive_failures);
        $this->assertSame(2, DB::table('log_drain_events')->count());
        $this->assertSame(2, DB::table('log_drain_events')->where('id', '>', $drain->cursor_id)->count());
    }

    public function test_s3_files_are_gzipped_ndjson_under_a_dated_path(): void
    {
        $this->travelTo('2026-11-19 14:30:00');
        $disk = Storage::fake('drain-test');
        $configs = [];
        $this->app->instance(LogDrainDisks::class, new class($disk, $configs) extends LogDrainDisks
        {
            /** @param  array<int, array<string, mixed>>  $configs */
            public function __construct(private readonly Filesystem $disk, public array &$configs) {}

            public function s3(array $config): Filesystem
            {
                $this->configs[] = $config;

                return $this->disk;
            }
        });

        $drain = $this->drain([
            'type' => 's3',
            'min_level' => 'info',
            'sources' => ['application', 'activity'],
            'settings' => ['endpoint' => 'https://sink.example.com', 'region' => 'eu-west-1', 'bucket' => 'bkt', 'path_style' => true],
            'secrets' => ['key' => 'AKIA1', 'secret' => self::SECRET],
        ]);
        $this->log('error', 'to the bucket', ['n' => 1]);
        $this->log('info', 'second line');
        activity('studio')->log('audited');

        $this->artisan('logs:drain')->assertSuccessful();

        $application = $disk->allFiles('logs/application/2026/11/19/14');
        $activity = $disk->allFiles('logs/activity/2026/11/19/14');
        $this->assertCount(1, $application);
        $this->assertCount(1, $activity);
        $this->assertMatchesRegularExpression('#^logs/application/2026/11/19/14/[0-9a-f-]{36}\.ndjson\.gz$#', $application[0]);

        $lines = explode("\n", trim((string) gzdecode((string) $disk->get($application[0]))));
        $this->assertCount(2, $lines);
        $this->assertSame('to the bucket', json_decode($lines[0], true)['message']);
        $this->assertSame(1, json_decode($lines[0], true)['context']['n']);
        $this->assertSame('second line', json_decode($lines[1], true)['message']);

        $this->assertSame('s3', $configs[0]['driver']);
        $this->assertSame('bkt', $configs[0]['bucket']);
        $this->assertSame('eu-west-1', $configs[0]['region']);
        $this->assertTrue($configs[0]['use_path_style_endpoint']);
        $this->assertSame(self::SECRET, $configs[0]['secret']);
        $this->assertSame(3, $drain->refresh()->delivered_total);
    }

    public function test_an_s3_failure_is_a_retryable_failure_without_the_secret(): void
    {
        $this->app->instance(LogDrainDisks::class, new class extends LogDrainDisks
        {
            public function s3(array $config): Filesystem
            {
                throw new \RuntimeException('AccessDenied for '.$config['secret']);
            }
        });
        $drain = $this->drain(['type' => 's3', 'settings' => ['region' => 'r', 'bucket' => 'bkt'], 'secrets' => ['key' => 'k', 'secret' => self::SECRET]]);
        $this->log('error', 'x');

        $this->artisan('logs:drain')->assertSuccessful();

        $drain->refresh();
        $this->assertSame(1, $drain->consecutive_failures);
        $this->assertStringNotContainsString(self::SECRET, (string) $drain->last_error);
    }

    public function test_a_custom_s3_endpoint_is_always_path_style_and_pinned(): void
    {
        $configs = [];
        $this->app->instance(LogDrainDisks::class, new class($configs) extends LogDrainDisks
        {
            /** @param  array<int, array<string, mixed>>  $configs */
            public function __construct(public array &$configs) {}

            public function s3(array $config): Filesystem
            {
                $this->configs[] = $config;

                return Storage::fake('drain-pin');
            }
        });
        $this->drain([
            'type' => 's3',
            'settings' => ['endpoint' => 'https://sink.example.com:9000', 'region' => 'r', 'bucket' => 'x-169-254-169-254', 'path_style' => false],
            'secrets' => ['key' => 'k', 'secret' => self::SECRET],
        ]);
        $this->log('error', 'x');

        $this->artisan('logs:drain')->assertSuccessful();

        $this->assertTrue($configs[0]['use_path_style_endpoint']);
        $this->assertSame([CURLOPT_RESOLVE => ['sink.example.com:9000:93.184.216.34']], $configs[0]['http']['curl']);
    }

    public function test_a_s3_endpoint_that_resolves_to_the_metadata_address_is_refused(): void
    {
        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['169.254.169.254'];
            }
        });
        $drain = $this->drain(['type' => 's3', 'settings' => ['endpoint' => 'http://nip.io', 'region' => 'r', 'bucket' => 'x-169-254-169-254'], 'secrets' => ['key' => 'k', 'secret' => self::SECRET]]);
        $this->log('error', 'x');

        $this->artisan('logs:drain')->assertSuccessful();

        $this->assertStringContainsString('refused', (string) $drain->refresh()->last_error);
    }

    public function test_the_exception_of_a_failed_query_is_exported_without_its_bindings(): void
    {
        $e = new QueryException('pgsql', 'select * from users where email = ? and otp = ?', ['a@b.test', '991122'], new \PDOException('boom', 0));
        $this->assertStringContainsString('a@b.test', $e->getMessage());

        $clean = LogRedactor::context(['exception' => $e]);
        $json = (string) json_encode($clean);

        $this->assertStringNotContainsString('a@b.test', $json);
        $this->assertStringNotContainsString('991122', $json);
        $this->assertStringContainsString('select * from users where email = ? and otp = ?', $clean['exception']['message']);
        $this->assertStringContainsString('connection pgsql', $clean['exception']['message']);
    }

    public function test_a_message_that_carries_the_sql_suffix_or_a_detail_is_masked(): void
    {
        $text = LogRedactor::text('SQLSTATE[23505]: duplicate key (Connection: pgsql, SQL: insert into users (email) values (a@b.test))');

        $this->assertStringNotContainsString('a@b.test', $text);
        $this->assertStringContainsString('(Connection: pgsql, SQL: ***)', $text);

        $detail = LogRedactor::text("ERROR: duplicate key\nDETAIL: Key (email)=(a@b.test) already exists.");

        $this->assertStringNotContainsString('a@b.test', $detail);
    }

    public function test_the_thresholds_are_cached_and_a_request_without_a_drain_does_not_touch_the_database(): void
    {
        LogDrainBuffer::forgetActive();
        $this->assertSame([], LogDrainBuffer::thresholds());

        $this->forgetMemo();
        $connection = LogDrainBuffer::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();

        $this->assertSame([], LogDrainBuffer::thresholds());
        $this->log('error', 'nobody');
        $this->assertSame([], $connection->getQueryLog());

        $this->drain(['min_level' => 'error']);
        $this->assertSame(['application' => 400], LogDrainBuffer::thresholds());
        $this->forgetMemo();
        $this->assertSame(['application' => 400], LogDrainBuffer::thresholds());

        $drain = LogDrain::query()->firstOrFail();
        $drain->cursor_id = 5;
        $drain->save();
        $this->assertNotNull(Cache::get('studio:log_drains:thresholds'));

        $drain->enabled = false;
        $drain->save();
        $this->assertNull(Cache::get('studio:log_drains:thresholds'));
        $this->assertSame([], LogDrainBuffer::thresholds());
    }

    public function test_a_failing_cache_does_not_break_the_thresholds(): void
    {
        $this->drain(['min_level' => 'error']);
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('put')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('forget')->andThrow(new \RuntimeException('redis down'));

        $this->forgetMemo();

        $this->assertSame(['application' => 400], LogDrainBuffer::thresholds());
        LogDrainBuffer::forgetActive();
    }

    public function test_the_buffer_is_trimmed_by_a_lottery_on_push(): void
    {
        config(['studio.log_drains.buffer_max' => 100]);
        $this->drain(['min_level' => 'debug']);

        for ($i = 0; $i < 1500; $i++) {
            LogDrainBuffer::push('application', 200, 'm'.$i);
        }

        $this->assertLessThan(1500, DB::table('log_drain_events')->count());
    }

    public function test_events_that_have_not_settled_are_held_back(): void
    {
        config(['studio.log_drains.settle_seconds' => 5]);
        $drain = $this->drain(['min_level' => 'error']);
        Http::fake(['sink.example.com/*' => Http::response('', 200)]);
        $this->log('error', 'young');

        $this->artisan('logs:drain')->assertSuccessful();
        $this->assertSame(0, $drain->refresh()->delivered_total);
        $this->assertSame(0, $drain->cursor_id);

        DB::table('log_drain_events')->update(['created_at' => now()->subSeconds(30)]);
        $this->artisan('logs:drain')->assertSuccessful();

        $this->assertSame(1, $drain->refresh()->delivered_total);
    }

    public function test_the_log_connection_has_a_connect_timeout(): void
    {
        $this->assertSame(2, config('database.connections.pgsql_log.options')[\PDO::ATTR_TIMEOUT]);
    }

    public function test_the_guard_judges_the_ipv4_embedded_in_ipv6_addresses(): void
    {
        $guard = app(DestinationGuard::class);

        foreach (['64:ff9b::a9fe:a9fe', '64:ff9b::169.254.169.254', '2002:a9fe:a9fe::1', '::169.254.169.254', '::a9fe:a9fe'] as $address) {
            $this->assertRefused($guard, $address, 'forbidden', true);
        }

        foreach (['64:ff9b::a00:1', '2002:c0a8:1::1', '::10.0.0.1'] as $address) {
            $this->assertRefused($guard, $address, null, true);
            $this->assertRefused($guard, $address, 'private', false);
        }

        $this->assertRefused($guard, '64:ff9b::808:808', null, false);
        $this->assertRefused($guard, '::1', null, true);

        // Transition ranges whose embedded IPv4 is not decoded: always refused.
        foreach (['64:ff9b:1::a9fe:a9fe', '::ffff:0:a9fe:a9fe', '2001:0:4136:e378:8000:63bf:3fff:fdd2', '100::1', '2001:db8::1'] as $address) {
            $this->assertRefused($guard, $address, 'forbidden', true);
        }
    }

    public function test_secret_looking_query_parameters_are_masked(): void
    {
        $text = LogRedactor::text('GET https://x.example/cb?code=abc123&state=ok&dd-api-key=K1&token_hash=T2&X-Amz-Signature=S3&page=2');

        foreach (['abc123', 'K1', 'T2', 'S3'] as $secret) {
            $this->assertStringNotContainsString('='.$secret, $text);
        }
        $this->assertStringContainsString('state=ok', $text);
        $this->assertStringContainsString('page=2', $text);

        // A huge text is cut before the passes and still redacted.
        $long = LogRedactor::text(str_repeat('a', 50000).' ?token=zzz '.str_repeat('b', 50000));
        $this->assertLessThanOrEqual(4001, mb_strlen($long));
        $this->assertStringNotContainsString('zzz', $long);
        $this->assertStringContainsString('?'.str_repeat('a', 10), LogRedactor::text('?'.str_repeat('a', 300).'=v'));

        // An SQL text cut before its closing parenthesis keeps no binding.
        $cutSql = LogRedactor::text(str_repeat('x', 3900).' (Connection: pgsql, SQL: insert into otps values (\'secret-otp-value\', '.str_repeat('1, ', 5000).')');
        $this->assertStringNotContainsString('secret-otp-value', $cutSql);
        $this->assertStringContainsString('SQL: ***', $cutSql);

        // A token cut at the end of the text is masked too.
        $this->assertStringNotContainsString('abc', LogRedactor::text('Authorization: Bearer abc'));
    }

    public function test_the_model_does_not_mass_assign_its_key_or_secrets(): void
    {
        $drain = new LogDrain;
        $drain->fill(['id' => 99, 'secrets' => 'x', 'name' => 'n']);

        $this->assertNull($drain->id);
        $this->assertNull($drain->getAttributes()['secrets'] ?? null);
        $this->assertSame('n', $drain->name);
    }

    private function forgetMemo(): void
    {
        $property = new \ReflectionProperty(LogDrainBuffer::class, 'thresholds');
        $property->setValue(null, null);
    }

    public function test_the_address_guard(): void
    {
        $guard = app(DestinationGuard::class);

        foreach (['169.254.169.254', '169.254.0.1', 'fd00:ec2::254', 'fe80::1', '::ffff:169.254.169.254', '0.0.0.0', '224.0.0.1', '100.100.100.200'] as $address) {
            $this->assertRefused($guard, $address, 'forbidden', true);
            $this->assertRefused($guard, $address, 'forbidden', false);
        }

        foreach (['127.0.0.1', '10.255.255.255', '172.16.5.5', '172.31.255.255', '192.168.0.1', '100.64.0.1', '::1', 'fc00::1', 'fd12:3456::1', '::ffff:10.0.0.1'] as $address) {
            $this->assertRefused($guard, $address, null, true);
            $this->assertRefused($guard, $address, 'private', false);
        }

        foreach (['93.184.216.34', '8.8.8.8', '172.32.0.1', '172.15.255.255', '2606:2800:220:1::1', '100.128.0.1'] as $address) {
            $this->assertRefused($guard, $address, null, true);
            $this->assertRefused($guard, $address, null, false);
        }
    }

    public function test_the_address_is_pinned_for_a_host_name_but_not_for_a_literal(): void
    {
        // The installation allows private networks here (STUDIO_LOG_DRAINS_ALLOW_PRIVATE, off by default).
        config(['studio.log_drains.allow_private_networks' => true]);
        $guard = app(DestinationGuard::class);

        $this->assertSame(['sink.example.com:443:93.184.216.34'], $guard->pinnedAddress($guard->check('https://sink.example.com/x')));
        $this->assertSame(['sink.example.com:8080:93.184.216.34'], $guard->pinnedAddress($guard->check('http://sink.example.com:8080/x')));
        $this->assertNull($guard->pinnedAddress($guard->check('http://10.0.0.1/x')));
    }

    public function test_a_stored_destination_that_became_unsafe_is_refused_at_delivery(): void
    {
        $drain = $this->drain(['settings' => ['url' => 'http://169.254.169.254/latest', 'header_name' => '']]);
        Http::fake();
        $this->log('error', 'x');

        $this->artisan('logs:drain')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertStringContainsString('refused', (string) $drain->refresh()->last_error);
        $this->assertSame(1, $drain->consecutive_failures);
    }

    public function test_redirects_are_not_followed(): void
    {
        $drain = $this->drain();
        Http::fake(['sink.example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])]);
        $this->log('error', 'x');

        $this->artisan('logs:drain')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertStringContainsString('HTTP 302', (string) $drain->refresh()->last_error);
    }

    private function assertRefused(DestinationGuard $guard, string $address, ?string $reason, bool $allowPrivate): void
    {
        config(['studio.log_drains.allow_private_networks' => $allowPrivate]);

        try {
            $guard->assertAddress($address);
            $this->assertNull($reason, "{$address} should be refused ({$reason})");
        } catch (UnsafeDestination $e) {
            $this->assertSame($reason, $e->reason, $address);
        }
    }

    /**
     * Writes through the handler of the stack, like Log::error() would.
     *
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        (new LogDrainHandler)->handle($this->record($level, $message, $context));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function record(string $level, string $message, array $context = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable, 'testing', Level::fromName(ucfirst($level)), $message, $context);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function drain(array $attributes = []): LogDrain
    {
        $drain = new LogDrain;
        $drain->name = $attributes['name'] ?? 'drain-'.(LogDrain::query()->count() + 1);
        $drain->type = $attributes['type'] ?? 'http';
        $drain->enabled = $attributes['enabled'] ?? true;
        $drain->sources = $attributes['sources'] ?? ['application'];
        $drain->min_level = $attributes['min_level'] ?? 'info';
        $drain->settings = $attributes['settings'] ?? ['url' => 'https://sink.example.com/in'];
        $drain->cursor_id = $attributes['cursor_id'] ?? 0;
        $drain->consecutive_failures = $attributes['consecutive_failures'] ?? 0;
        $drain->setSecretValues($attributes['secrets'] ?? []);
        $drain->save();

        return $drain;
    }
}
