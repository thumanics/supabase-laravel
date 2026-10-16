<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use App\Models\Category;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Row Level Security through /rest/v1: the `directory` table serves `users`
 * with an Orion policy that allows everything, so only the PostgreSQL
 * policies of the users table decide which rows a caller reads or writes.
 */
class RestRowLevelSecurityTest extends RestTestCase
{
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        $app->booting(function () use ($app): void {
            $app['config']->set('rest.resources.directory', [
                'model' => User::class,
                'policy' => PermissiveUserPolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'filterable' => ['id', 'email', 'first_name'],
                'sortable' => ['id'],
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    public function test_a_member_lists_only_their_own_row_even_when_orion_allows_listing(): void
    {
        $member = $this->actingAsUser('user');
        $other = $this->makeUser('user');

        $this->rest('GET', 'directory?select=id&order=id')
            ->assertOk()
            ->assertExactJson([['id' => $member->id]]);

        $this->rest('GET', "directory?select=id,email&id=eq.{$other->id}")
            ->assertOk()
            ->assertExactJson([]);

        $this->rest('GET', "directory?select=id&email=eq.{$other->email}")
            ->assertOk()
            ->assertExactJson([]);

        $this->rest('GET', 'directory?select=id', null, ['Prefer' => 'count=exact'])
            ->assertOk()
            ->assertHeader('Content-Range', '0-0/1');
    }

    public function test_an_administrator_lists_everybody(): void
    {
        $admin = $this->actingAsUser('admin');
        $member = $this->makeUser('user');

        $this->assertSame(
            [$admin->id, $member->id],
            $this->column($this->rest('GET', 'directory?select=id&order=id')->assertOk(), 'id'),
        );
    }

    public function test_a_member_cannot_update_or_delete_another_row_even_when_orion_allows_it(): void
    {
        $member = $this->actingAsUser('user');
        $other = $this->makeUser('user');
        $before = $other->first_name;

        // The target is invisible to the member: nothing matches, nothing changes.
        $this->rest('PATCH', "directory?id=eq.{$other->id}&select=id", ['first_name' => 'Forged'], ['Prefer' => 'return=representation'])
            ->assertOk()
            ->assertExactJson([]);
        $this->rest('DELETE', "directory?id=eq.{$other->id}&select=id", null, ['Prefer' => 'return=representation'])
            ->assertOk()
            ->assertExactJson([]);

        // A member may still update their own row.
        $this->rest('PATCH', "directory?id=eq.{$member->id}&select=id,first_name", ['first_name' => 'Mine'], ['Prefer' => 'return=representation'])
            ->assertOk()
            ->assertExactJson([['id' => $member->id, 'first_name' => 'Mine']]);

        $rows = Rls::asService(fn () => User::query()->orderBy('id')->pluck('first_name', 'id')->all());
        $this->assertSame('Mine', $rows[$member->id]);
        $this->assertSame($before, $rows[$other->id]);
    }

    public function test_a_member_cannot_insert_an_account_even_when_orion_allows_it(): void
    {
        $this->actingAsUser('user');

        // WITH CHECK fails in PostgreSQL: 42501 like PostgREST, and the transaction is rolled back.
        $this->rest('POST', 'directory', ['first_name' => 'New', 'last_name' => 'Account', 'email' => 'new@example.test', 'slug' => 'new-account'])
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');

        $this->assertSame(0, Rls::asService(fn () => User::query()->where('email', 'new@example.test')->count()));
    }

    public function test_the_regular_rest_tables_keep_working_under_the_database_policies(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha']);

        $this->rest('GET', 'categories?select=name')->assertOk()->assertExactJson([['name' => 'Alpha']]);
        $this->rest('POST', 'categories?select=name', ['name' => 'Beta'], ['Prefer' => 'return=representation'])
            ->assertCreated()
            ->assertExactJson([['name' => 'Beta']]);
        $this->assertEqualsCanonicalizing(['admin', 'user'], $this->column($this->rest('GET', 'roles?select=name')->assertOk(), 'name'));

        $this->actingAsUser('user');
        $this->assertSame(['Alpha', 'Beta'], $this->column($this->rest('GET', 'categories?select=name&order=name')->assertOk(), 'name'));
        $this->rest('GET', 'roles?select=name')->assertOk()->assertJsonCount(2);
        $this->assertSame(2, Category::query()->count());
    }
}
