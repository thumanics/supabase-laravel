<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use App\Models\Category;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Publications\Publication;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * The transactional outbox: the AFTER trigger of a published table writes
 * the change in the writer's transaction (gone with a rollback), with the
 * Supabase conventions for the old record, and only for published tables
 * and the events they opted in to.
 */
class OutboxCaptureTest extends RealtimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createNotesTable();
        $this->publishNotes();
    }

    public function test_an_insert_is_captured_in_the_same_transaction_and_gone_with_a_rollback(): void
    {
        $owner = $this->makeUser();

        DB::beginTransaction();
        $id = $this->insertNote($owner, 'Draft');

        $rows = $this->outboxRows(self::NOTES);
        $this->assertCount(1, $rows, 'the change is visible to the writing transaction before it commits');
        $this->assertSame('INSERT', $rows[0]->operation);
        $this->assertSame('public', $rows[0]->table_schema);
        $this->assertSame(['id' => $id], json_decode((string) $rows[0]->row_key, true));
        $this->assertSame('Draft', json_decode((string) $rows[0]->record, true)['title']);
        $this->assertNull($rows[0]->old_record);
        $this->assertNull($rows[0]->published_at);

        DB::rollBack();

        $this->assertCount(0, $this->outboxRows(self::NOTES), 'a rolled back write leaves nothing to broadcast');
        $this->assertSame(0, DB::table(self::NOTES)->count());
    }

    public function test_an_update_carries_the_primary_key_only_unless_replica_identity_full(): void
    {
        $owner = $this->makeUser();
        $id = $this->insertNote($owner, 'Before');

        DB::table(self::NOTES)->where('id', $id)->update(['title' => 'After']);

        $update = $this->outboxRows(self::NOTES)[1];
        $this->assertSame('UPDATE', $update->operation);
        $this->assertSame('After', json_decode((string) $update->record, true)['title']);
        $this->assertSame(['id' => $id], json_decode((string) $update->old_record, true));

        DB::statement('alter table '.self::NOTES.' replica identity full');
        DB::table(self::NOTES)->where('id', $id)->update(['title' => 'Full']);

        $full = $this->outboxRows(self::NOTES)[2];
        $this->assertSame('After', json_decode((string) $full->old_record, true)['title']);
        $this->assertSame($owner->id, json_decode((string) $full->old_record, true)['user_id']);
    }

    public function test_a_delete_carries_the_primary_key_of_the_deleted_row(): void
    {
        $owner = $this->makeUser();
        $id = $this->insertNote($owner, 'Gone');

        DB::table(self::NOTES)->where('id', $id)->delete();

        $delete = $this->outboxRows(self::NOTES)[1];
        $this->assertSame('DELETE', $delete->operation);
        $this->assertNull($delete->record);
        $this->assertSame(['id' => $id], json_decode((string) $delete->old_record, true));
        $this->assertSame(['id' => $id], json_decode((string) $delete->row_key, true));
    }

    public function test_an_unpublished_table_is_not_captured(): void
    {
        Category::create(['name' => 'Silent', 'order' => 1]);

        $this->assertSame([], $this->outboxRows('categories'));
    }

    public function test_only_the_events_a_table_opted_in_to_are_captured(): void
    {
        $this->publishNotes(['visibility' => 'row', 'events' => ['insert']]);
        $owner = $this->makeUser();

        $id = $this->insertNote($owner, 'Only inserts');
        DB::table(self::NOTES)->where('id', $id)->update(['title' => 'Updated silently']);
        DB::table(self::NOTES)->where('id', $id)->delete();

        $this->assertSame(['INSERT'], array_map(fn (object $row): string => $row->operation, $this->outboxRows(self::NOTES)));
        $this->assertSame([self::NOTES => ['insert']], Realtime::published());
    }

    public function test_a_write_under_the_user_role_is_captured_but_the_outbox_stays_out_of_reach(): void
    {
        $owner = $this->makeUser();

        Rls::asUser($owner, fn () => $this->insertNote($owner, 'Mine'));

        $this->assertCount(1, $this->outboxRows(self::NOTES), 'SECURITY DEFINER: the trigger writes the outbox on behalf of a role that cannot');

        try {
            Rls::asUser($owner, fn () => DB::table('realtime_outbox')->count());
            $this->fail('authenticated must not read the outbox (it holds full rows of every table)');
        } catch (QueryException $exception) {
            $this->assertSame('42501', $exception->getCode());
        }

        try {
            Rls::asAnonymous(fn () => DB::table('realtime_subscriptions')->count());
            $this->fail('anon must not read the subscriptions');
        } catch (QueryException $exception) {
            $this->assertSame('42501', $exception->getCode());
        }
    }

    public function test_the_package_tables_can_never_be_published(): void
    {
        try {
            Realtime::publish('realtime_outbox');
            $this->fail('a trigger on the outbox would fire on its own insert, without end');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('realtime_outbox', $exception->getMessage());
        }

        $this->assertArrayNotHasKey('realtime_outbox', Realtime::published());

        $this->setPublications(['realtime_subscriptions' => ['visibility' => 'table']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('realtime_subscriptions');
        app(PublicationRegistry::class)->all();
    }

    public function test_the_hidden_columns_of_the_model_are_never_stored(): void
    {
        $publication = Publication::fromConfig('users', ['model' => User::class, 'hidden' => ['otp_status_auth']]);
        $this->assertSame(['password', 'remember_token', 'raw_user_meta_data', 'raw_app_meta_data', 'email_verification_nonce', 'otp_status_auth'], $publication->hidden, "the model's \$hidden joins the list");

        $this->setPublications(['users' => ['visibility' => 'row', 'model' => User::class, 'hidden' => ['otp_status_auth']]]);
        Realtime::publish('users');

        $user = User::factory()->create(['remember_token' => 'token-never-stored']);

        $record = json_decode((string) $this->outboxRows('users')[0]->record, true);
        $this->assertSame($user->email, $record['email']);
        $this->assertArrayNotHasKey('password', $record);
        $this->assertArrayNotHasKey('remember_token', $record);
        $this->assertArrayNotHasKey('otp_status_auth', $record);
    }

    public function test_realtime_sync_applies_the_configured_publications(): void
    {
        $this->setPublications(['categories' => ['visibility' => 'table', 'events' => ['insert', 'delete']], 'missing_table' => 'missing_table']);

        $this->artisan('realtime:sync')
            ->expectsOutputToContain('published: categories')
            ->expectsOutputToContain('missing table (not published): missing_table')
            ->assertSuccessful();

        $this->assertSame(['insert', 'delete'], Realtime::published()['categories']);
        $this->assertArrayHasKey(self::NOTES, Realtime::published(), 'without --prune an undeclared trigger stays');

        $this->artisan('realtime:sync', ['--prune' => true])->assertSuccessful();

        $this->assertSame(['categories'], array_keys(Realtime::published()));
    }
}
