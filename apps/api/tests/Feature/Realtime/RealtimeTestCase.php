<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;
use Tests\TestCase;

/**
 * Shared fixture of the realtime tests: a `realtime_notes` table protected
 * by an owner policy (plus a read-all permission), created inside the test
 * transaction and published to the outbox.
 */
abstract class RealtimeTestCase extends TestCase
{
    use RefreshDatabase;

    public const NOTES = 'realtime_notes';

    public const READ_ALL = 'realtime_notes.read-all';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // These tests describe the package on an application that publishes
        // nothing yet: what the application itself declares (the chat
        // tables, config/realtime.php) is put aside for the test.
        foreach (array_keys((array) config('realtime.publications', [])) as $table) {
            Realtime::unpublish((string) $table);
        }
        $this->setPublications([]);
    }

    protected function createNotesTable(): void
    {
        Schema::create(self::NOTES, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('title');
            $table->string('secret')->nullable();

            $table->enableRowLevelSecurity();
            $table->grantTo(['anon', 'authenticated']);
            $table->policy('realtime_notes_owner')
                ->for('all')
                ->to('authenticated')
                ->usingAndCheck('(select auth.uid()) = user_id');
            $table->policy('realtime_notes_read_all')
                ->for('select')
                ->to('authenticated')
                ->using("auth.has_permission('".self::READ_ALL."')");
        });
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function publishNotes(array $options = ['visibility' => 'row']): void
    {
        $this->setPublications([self::NOTES => $options]);
        Realtime::publish(self::NOTES, $options['events'] ?? null);
    }

    /**
     * @param  array<string, string|array<string, mixed>>  $publications
     */
    protected function setPublications(array $publications): void
    {
        config(['realtime.publications' => $publications]);
        app(PublicationRegistry::class)->flush();
    }

    protected function makeUser(string $role = 'user', bool $verified = true): User
    {
        $user = User::factory()->create([
            'email_verified_at' => $verified ? now() : null,
            'otp_enabled' => false,
        ]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    protected function grantReadAll(User $user): void
    {
        Permission::findOrCreate(self::READ_ALL, 'api');
        $user->givePermissionTo(self::READ_ALL);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->unsetRelation('permissions');
    }

    protected function insertNote(User $owner, string $title, ?string $secret = null): int
    {
        return (int) DB::table(self::NOTES)->insertGetId(['user_id' => $owner->id, 'title' => $title, 'secret' => $secret]);
    }

    protected function subscribe(User $user, string $table, ?string $socketId = null): void
    {
        app(SubscriptionStore::class)->record($user->id, $table, $socketId ?? "1000.{$user->id}");
    }

    /**
     * @return list<object>
     */
    protected function outboxRows(?string $table = null): array
    {
        return DB::table('realtime_outbox')
            ->when($table !== null, fn ($query) => $query->where('table_name', $table))
            ->orderBy('id')
            ->get()
            ->all();
    }

    protected function userChannel(User $user): string
    {
        return "private-realtime.user.{$user->id}";
    }
}
