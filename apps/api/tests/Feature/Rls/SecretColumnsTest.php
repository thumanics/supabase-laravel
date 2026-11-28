<?php

declare(strict_types=1);

namespace Tests\Feature\Rls;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\RlsSchema;
use Tests\TestCase;

/**
 * `rls.grants.secret_columns`: anon and authenticated read every column of
 * users, personal_access_tokens and webhooks but the secret ones (advisor
 * rule secret_columns), as column privileges applied by the grant sync and
 * by Rls::expose(); the User model names the readable columns under those
 * roles (PermittedColumnsQuery), so the flows of the Data API keep working.
 */
class SecretColumnsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = [
        'users' => ['password', 'remember_token'],
        'personal_access_tokens' => ['token'],
        'webhooks' => ['secret'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_anon_and_authenticated_cannot_select_a_secret_column(): void
    {
        foreach (['anon' => ['users'], 'authenticated' => array_keys(self::SECRETS)] as $role => $tables) {
            foreach ($tables as $table) {
                foreach (self::SECRETS[$table] as $column) {
                    $error = $this->failureAs($role, "select {$column} from {$table}");
                    $this->assertNotNull($error, "{$role} must not read {$table}.{$column}");
                    $this->assertSame('42501', $error->getCode());
                }

                $this->assertNull($this->failureAs($role, "select id from {$table}"), "{$role} still reads {$table}.id");
            }

            $this->assertNotNull($this->failureAs($role, 'select * from users'), "{$role}: select * names the password");
        }

        $this->assertNull($this->failureAs('authenticated', 'select id, email, first_name, created_at from users'));
        $this->assertNull($this->failureAs('authenticated', 'select id, name, last_used_at from personal_access_tokens'));
        $this->assertNull($this->failureAs('authenticated', 'select id, url from webhooks'));
    }

    public function test_the_service_role_and_the_connection_role_still_read_every_column(): void
    {
        $user = $this->member();

        $this->assertSame($user->password, Rls::asService(fn () => DB::selectOne('select password from users where id = ?', [$user->id])->password));
        $this->assertNotNull(User::query()->find($user->id)?->password);
    }

    public function test_the_grants_name_every_other_column_and_the_sync_keeps_them_hidden(): void
    {
        $this->assertSecretsHidden();

        DB::unprepared('alter table users add column adv_nickname text');
        $this->artisan('rls:sync-grants')->assertSuccessful();

        $this->assertSecretsHidden();
        $this->assertTrue($this->readable('authenticated', 'users', 'adv_nickname'), 'a column added later is granted by the next sync');
        $this->assertTrue($this->readable('anon', 'users', 'adv_nickname'));
    }

    public function test_exposing_a_table_again_does_not_give_its_secret_columns_back(): void
    {
        Rls::expose('users', ['anon', 'authenticated'], ['select']);
        Rls::expose('webhooks', ['authenticated'], ['select', 'insert', 'update', 'delete']);

        $this->assertSecretsHidden();
        $this->assertTrue((bool) DB::selectOne("select has_table_privilege('authenticated', 'webhooks', 'INSERT') as ok")->ok, 'the other privileges stay');
    }

    public function test_hiding_is_idempotent_and_a_table_without_readable_secret_is_left_alone(): void
    {
        $this->assertSame([], app(RlsSchema::class)->hideSecretColumns());
        $this->assertSecretsHidden();
    }

    public function test_eloquent_reads_the_users_under_the_role_of_a_member(): void
    {
        $member = $this->member();
        $member->assignRole('user');

        [$found, $refreshed, $exists, $roles] = Rls::asUser($member, function () use ($member): array {
            $found = User::query()->find($member->id);
            $copy = clone $member;
            $copy->refresh();

            return [
                $found,
                $copy,
                User::query()->whereKey($member->id)->exists(),
                Role::query()->whereHas('users', fn ($query) => $query->whereKey($member->id))->with('users')->pluck('name')->all(),
            ];
        });

        $this->assertInstanceOf(User::class, $found);
        $this->assertSame($member->email, $found->email);
        $this->assertNull($found->getAttributes()['password'] ?? null, 'the password is not loaded under the role');
        $this->assertSame($member->email, $refreshed->email);
        $this->assertTrue($exists);
        $this->assertSame(['user'], $roles);
    }

    public function test_a_member_reads_their_row_through_the_data_api(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);

        $this->getJson('/rest/v1/users?select=id,email&id=eq.'.$member->id)
            ->assertOk()
            ->assertExactJson([['id' => $member->id, 'email' => $member->email]]);
    }

    private function assertSecretsHidden(): void
    {
        foreach (['anon', 'authenticated'] as $role) {
            foreach (self::SECRETS as $table => $columns) {
                foreach ($columns as $column) {
                    $this->assertFalse($this->readable($role, $table, $column), "{$role} must not read {$table}.{$column}");
                }
            }
        }

        $this->assertTrue($this->readable('anon', 'users', 'email'));
        $this->assertTrue($this->readable('authenticated', 'users', 'email'));
        $this->assertTrue($this->readable('authenticated', 'personal_access_tokens', 'abilities'));
        $this->assertTrue($this->readable('authenticated', 'webhooks', 'url'));
        $this->assertTrue($this->readable('service_role', 'users', 'password'));
    }

    private function readable(string $role, string $table, string $column): bool
    {
        return (bool) DB::selectOne('select has_column_privilege(?, ?, ?, ?) as ok', [$role, $table, $column, 'SELECT'])->ok;
    }

    /**
     * The error of $sql run as $role (SET LOCAL ROLE in a savepoint), or null.
     */
    private function failureAs(string $role, string $sql): ?QueryException
    {
        try {
            Rls::as($role, [], fn () => DB::select($sql));
        } catch (QueryException $exception) {
            return $exception;
        }

        return null;
    }

    private function member(): User
    {
        return User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
    }
}
