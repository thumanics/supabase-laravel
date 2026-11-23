<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Publications\StoredPublications;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * /realtime/v1/admin: the Studio screen of the publications. Administrators
 * only; the config stays read-only; the package's own tables and unknown
 * tables are refused; a stored publication is captured and broadcast like a
 * declared one.
 */
class PublicationAdminTest extends RealtimeTestCase
{
    private const BASE = '/realtime/v1/admin';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createNotesTable();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson(self::BASE.'/publications')->assertUnauthorized();
        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES])->assertUnauthorized();
        $this->deleteJson(self::BASE.'/publications/'.self::NOTES)->assertUnauthorized();
        $this->getJson(self::BASE.'/outbox/stats')->assertUnauthorized();
    }

    public function test_a_member_and_a_blocked_administrator_are_refused(): void
    {
        Sanctum::actingAs($this->makeUser('user'));

        $this->getJson(self::BASE.'/publications')->assertForbidden();
        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES])->assertForbidden();
        $this->deleteJson(self::BASE.'/publications/'.self::NOTES)->assertForbidden();
        $this->getJson(self::BASE.'/outbox/stats')->assertForbidden();

        $this->assertSame([], Realtime::published());

        $blocked = $this->makeUser('admin');
        $blocked->forceFill(['is_blocked' => true])->save();
        Sanctum::actingAs($blocked);

        $this->getJson(self::BASE.'/publications')->assertForbidden();
    }

    public function test_an_administrator_publishes_a_table_and_its_changes_are_captured(): void
    {
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($admin);

        $this->postJson(self::BASE.'/publications', [
            'table' => self::NOTES,
            'events' => ['update', 'insert'],
            'visibility' => 'row',
            'hidden' => ['secret'],
        ])
            ->assertCreated()
            ->assertJsonPath('data.table', self::NOTES)
            ->assertJsonPath('data.events', ['insert', 'update'])
            ->assertJsonPath('data.hidden', ['secret'])
            ->assertJsonPath('data.source', 'database')
            ->assertJsonPath('data.read_only', false);

        $this->assertSame(['insert', 'update'], Realtime::published()[self::NOTES]);
        $this->assertSame('database', app(PublicationRegistry::class)->source(self::NOTES));
        $this->assertDatabaseHas(StoredPublications::TABLE, ['table_name' => self::NOTES, 'created_by' => $admin->id]);

        $id = $this->insertNote($admin, 'hello', 'do not store');
        DB::table(self::NOTES)->where('id', $id)->delete();

        $rows = $this->outboxRows(self::NOTES);
        $this->assertCount(1, $rows, 'insert captured, delete not published');
        $this->assertStringNotContainsString('do not store', (string) $rows[0]->record);

        $this->subscribe($admin, self::NOTES);

        $this->getJson(self::BASE.'/publications')
            ->assertOk()
            ->assertJsonPath('data.0.table', self::NOTES)
            ->assertJsonPath('data.0.trigger_events', ['insert', 'update'])
            ->assertJsonPath('data.0.table_exists', true)
            ->assertJsonPath('data.0.subscribers', 1)
            ->assertJsonMissing(['publishable' => [self::NOTES]]);
    }

    public function test_the_publishable_tables_exclude_the_reserved_and_the_published_ones(): void
    {
        config(['realtime.rooms.open' => ['lobby', 'support-*']]);
        Sanctum::actingAs($this->makeUser('admin'));

        $meta = $this->getJson(self::BASE.'/publications')->assertOk()->assertJsonPath('data', [])->json('meta');

        $this->assertContains(self::NOTES, $meta['publishable']);
        $this->assertNotContains('realtime_outbox', $meta['publishable']);
        $this->assertNotContains('realtime_subscriptions', $meta['publishable']);
        $this->assertNotContains(StoredPublications::TABLE, $meta['publishable']);
        $this->assertSame(['lobby', 'support-*'], $meta['rooms']);
    }

    public function test_reserved_unknown_and_already_published_tables_are_refused(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        foreach (['realtime_outbox', 'realtime_subscriptions', StoredPublications::TABLE, 'no_such_table', 'pg_catalog.pg_class', 'notes; drop table users'] as $table) {
            $this->postJson(self::BASE.'/publications', ['table' => $table])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('table');
        }

        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES, 'events' => ['truncate']])
            ->assertUnprocessable()->assertJsonValidationErrors('events.0');
        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES, 'visibility' => 'public'])
            ->assertUnprocessable()->assertJsonValidationErrors('visibility');
        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES, 'hidden' => ['nope']])
            ->assertUnprocessable()->assertJsonValidationErrors('hidden');

        $this->assertSame([], Realtime::published());
        $this->assertDatabaseCount(StoredPublications::TABLE, 0);

        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES])->assertCreated();
        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES])
            ->assertUnprocessable()->assertJsonValidationErrors('table');
    }

    public function test_secret_tables_are_refused_and_never_offered(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        foreach (['personal_access_tokens', 'password_reset_tokens', 'sessions', 'migrations', 'jobs', 'failed_jobs', 'cache', 'auth_refresh_tokens', 'otps', 'sync_changes', 'sync_meta'] as $table) {
            $this->postJson(self::BASE.'/publications', ['table' => $table])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('table');
        }

        $this->assertSame([], Realtime::published());
        $this->assertDatabaseCount(StoredPublications::TABLE, 0);

        $publishable = $this->getJson(self::BASE.'/publications')->assertOk()->json('meta.publishable');
        $this->assertContains('users', $publishable);
        $this->assertSame([], array_values(array_intersect($publishable, ['personal_access_tokens', 'password_reset_tokens', 'sessions', 'migrations', 'jobs', 'cache', 'auth_refresh_tokens', 'sync_changes', 'sync_meta'])));

        // A row written by hand is ignored: never captured nor broadcast.
        app(StoredPublications::class)->store('personal_access_tokens', ['insert'], 'table', [], null);
        app(PublicationRegistry::class)->flush();
        $this->assertFalse(app(PublicationRegistry::class)->has('personal_access_tokens'));
    }

    public function test_the_password_of_a_published_users_table_never_reaches_the_outbox(): void
    {
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($admin);

        $hidden = $this->postJson(self::BASE.'/publications', ['table' => 'users'])
            ->assertCreated()
            ->json('data.hidden');

        $this->assertContains('password', $hidden);
        $this->assertContains('remember_token', $hidden);

        $admin->forceFill(['password' => bcrypt('a-new-password'), 'remember_token' => 'remember-me-not'])->save();

        $rows = $this->outboxRows('users');
        $this->assertNotEmpty($rows);

        foreach ($rows as $row) {
            $record = (array) json_decode((string) $row->record, true);
            $this->assertArrayHasKey('email', $record);
            $this->assertArrayNotHasKey('password', $record);
            $this->assertArrayNotHasKey('remember_token', $record);
            $this->assertStringNotContainsString('remember-me-not', (string) $row->record.(string) $row->old_record);
        }
    }

    public function test_a_column_named_like_a_secret_is_always_hidden(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES, 'hidden' => ['title']])
            ->assertCreated()
            ->assertJsonPath('data.hidden', ['title', 'secret']);
    }

    public function test_a_table_with_row_policies_cannot_be_broadcast_to_the_whole_table(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        foreach ([self::NOTES, 'users'] as $table) {
            $this->postJson(self::BASE.'/publications', ['table' => $table, 'visibility' => 'table'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('visibility');
        }

        $this->assertDatabaseCount(StoredPublications::TABLE, 0);

        Schema::create('realtime_open_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });

        $this->postJson(self::BASE.'/publications', ['table' => 'realtime_open_notes', 'visibility' => 'table'])->assertCreated();
    }

    public function test_the_listener_reads_the_stored_publications_again_only_after_the_ttl(): void
    {
        $registry = app(PublicationRegistry::class);
        config(['realtime.publications_ttl' => 3600]);
        $this->assertFalse($registry->has(self::NOTES));

        app(StoredPublications::class)->store(self::NOTES, ['insert'], 'row', [], null);
        DB::enableQueryLog();
        $registry->refresh();
        $this->assertFalse($registry->has(self::NOTES));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        config(['realtime.publications_ttl' => 0]);
        $registry->refresh();
        $this->assertTrue($registry->has(self::NOTES));
    }

    public function test_a_publication_of_the_config_is_read_only(): void
    {
        $this->publishNotes(['visibility' => 'table']);
        Sanctum::actingAs($this->makeUser('admin'));

        $this->getJson(self::BASE.'/publications')
            ->assertOk()
            ->assertJsonPath('data.0.source', 'config')
            ->assertJsonPath('data.0.read_only', true)
            ->assertJsonPath('data.0.visibility', 'table');

        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES])->assertUnprocessable();
        $this->deleteJson(self::BASE.'/publications/'.self::NOTES)->assertStatus(409);

        $this->assertArrayHasKey(self::NOTES, Realtime::published());
    }

    public function test_an_administrator_unpublishes_a_table(): void
    {
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($admin);

        $this->deleteJson(self::BASE.'/publications/'.self::NOTES)->assertNotFound();

        $this->postJson(self::BASE.'/publications', ['table' => self::NOTES])->assertCreated();
        $this->deleteJson(self::BASE.'/publications/'.self::NOTES)->assertNoContent();

        $this->assertSame([], Realtime::published());
        $this->assertDatabaseCount(StoredPublications::TABLE, 0);
        $this->assertFalse(app(PublicationRegistry::class)->has(self::NOTES));

        $this->insertNote($admin, 'silent');
        $this->assertCount(0, $this->outboxRows(self::NOTES));
    }

    public function test_the_outbox_stats_count_pending_failed_and_published_changes(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $row = ['table_schema' => 'public', 'table_name' => self::NOTES, 'operation' => 'INSERT', 'row_key' => '{"id": 1}', 'record' => '{"id": 1, "secret": "s3cret"}', 'created_at' => now()];
        DB::table('realtime_outbox')->insert([
            $row + ['published_at' => null, 'attempts' => 0, 'last_error' => null],
            $row + ['published_at' => null, 'attempts' => 2, 'last_error' => 'RuntimeException: soketi down'],
            $row + ['published_at' => null, 'attempts' => 5, 'last_error' => 'RuntimeException: gave up'],
            $row + ['published_at' => now(), 'attempts' => 0, 'last_error' => null],
        ]);

        $response = $this->getJson(self::BASE.'/outbox/stats')
            ->assertOk()
            ->assertJsonPath('data.pending', 2)
            ->assertJsonPath('data.failed', 1)
            ->assertJsonPath('data.published', 1)
            ->assertJsonPath('data.max_attempts', 5)
            ->assertJsonPath('data.broadcasts.stored', 0)
            ->assertJsonPath('data.broadcasts.retention_days', 3)
            ->assertJsonCount(2, 'data.failures')
            ->assertJsonPath('data.failures.0.last_error', 'RuntimeException: gave up')
            ->assertJsonPath('data.failures.0.abandoned', true)
            ->assertJsonPath('data.failures.1.abandoned', false);

        $this->assertStringNotContainsString('s3cret', (string) $response->getContent());
    }

    public function test_only_administrators_see_the_stored_publications_under_rls(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');
        app(StoredPublications::class)->store(self::NOTES, ['insert'], 'row', [], $admin->id);

        $count = static fn (): int => DB::table(StoredPublications::TABLE)->count();

        $this->assertSame(1, Rls::asUser($admin, $count));
        $this->assertSame(0, Rls::asUser($member, $count));
    }
}
