<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use App\Events\MenuTreeChanged;
use App\Http\Resources\MenuResource;
use App\Http\Resources\UsersResource;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Module;
use App\Models\User;
use App\Services\Modules\ModuleMenuSynchronizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;

/**
 * The activity log of a row change (spatie/laravel-activitylog) is written
 * by the model observers (App\Observers\UserObserver, App\Observers\MenuObserver)
 * through App\Actions\Activity\RecordModelActivity, with the author as
 * causer, instead of UsersResource / MenuResource: the classic /api
 * endpoints and /rest/v1/{table} log exactly once per changed row, after
 * commit, a rolled back write logs nothing, and rendering a Resource writes
 * nothing to the database (rule 2 of the programme).
 *
 * Fixtures are created BEFORE authenticating: a row created by an
 * authenticated author is logged to that author.
 */
class ModelActivityLogTest extends RestTestCase
{
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Event::fake([MenuTreeChanged::class]);
        $this->category = Category::create(['name' => 'Administration', 'order' => 1]);
    }

    // ---------------------------------------------------------------- menus --

    public function test_creating_a_menu_logs_once_via_the_api(): void
    {
        $admin = $this->actingAsUser('admin');

        $this->postJson('/api/menus', $this->menu('reports'))->assertCreated();

        $this->assertLoggedOnce('created', Menu::where('slug', 'reports')->firstOrFail(), $admin, __('menus.created'));
    }

    public function test_creating_a_menu_logs_once_via_rest(): void
    {
        $admin = $this->actingAsUser('admin');

        $this->rest('POST', 'menus', $this->menu('reports'))->assertCreated();

        $this->assertLoggedOnce('created', Menu::where('slug', 'reports')->firstOrFail(), $admin, __('menus.created'));
    }

    public function test_updating_and_deleting_a_menu_log_once_via_the_api_and_rest(): void
    {
        $this->existingMenu('reports');
        $this->existingMenu('invoices');
        $admin = $this->actingAsUser('admin');

        $this->patchJson('/api/menus/reports', ['icon' => 'star'])->assertOk();
        $this->rest('PATCH', 'menus?slug=eq.invoices', ['icon' => 'star'])->assertNoContent();

        $this->assertLoggedOnce('updated', Menu::where('slug', 'reports')->firstOrFail(), $admin, __('menus.updated'));
        $this->assertLoggedOnce('updated', Menu::where('slug', 'invoices')->firstOrFail(), $admin, __('menus.updated'));

        $reports = Menu::where('slug', 'reports')->firstOrFail();
        $invoices = Menu::where('slug', 'invoices')->firstOrFail();
        $this->deleteJson('/api/menus/reports')->assertOk();
        $this->rest('DELETE', 'menus?slug=eq.invoices')->assertNoContent();

        $this->assertLoggedOnce('deleted', $reports, $admin, __('menus.deleted'));
        $this->assertLoggedOnce('deleted', $invoices, $admin, __('menus.deleted'));
        $this->assertSame(4, Activity::query()->count());
    }

    public function test_a_rolled_back_rest_write_logs_nothing(): void
    {
        $this->actingAsUser('admin');

        // The second row fails MenuRequest: the whole request is rolled back.
        $this->rest('POST', 'menus', [$this->menu('reports'), ['name' => 'Incomplete']])->assertStatus(422);

        $this->assertFalse(Menu::where('slug', 'reports')->exists());
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_an_update_that_changes_nothing_and_the_module_synchronisation_log_nothing(): void
    {
        $this->existingMenu('reports');
        $this->actingAsUser('admin');

        $this->rest('PATCH', 'menus?slug=eq.reports', ['icon' => 'insights'])->assertNoContent();

        $module = Module::create([
            'slug' => 'invoices',
            'label' => 'Invoices',
            'label_singular' => 'Invoice',
            'category_id' => $this->category->id,
            'fields' => [['key' => 'reference', 'label' => 'Reference', 'type' => 'text', 'order' => 0]],
        ]);
        app(ModuleMenuSynchronizer::class)->sync($module);

        $this->assertTrue(Menu::where('slug', 'invoices')->exists());
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_rendering_a_menu_resource_for_a_write_request_logs_nothing(): void
    {
        $this->existingMenu('reports');
        $this->actingAsUser('admin');
        $menu = Menu::where('slug', 'reports')->firstOrFail();

        foreach (['POST' => 'created', 'PATCH' => 'updated', 'DELETE' => 'deleted'] as $method => $action) {
            $rendered = (new MenuResource($menu))->toArray(Request::create('/api/menus/reports', $method));
            $this->assertSame(__('menus.'.$action), $rendered['message']);
        }

        $this->assertSame(0, Activity::query()->count());
    }

    // ---------------------------------------------------------------- users --

    public function test_creating_a_user_logs_once_via_the_api_and_rest(): void
    {
        $admin = $this->actingAsUser('admin');

        $this->postJson('/api/users', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test'])->assertCreated();
        $this->rest('POST', 'users', ['first_name' => 'Charles', 'last_name' => 'Babbage', 'email' => 'charles@example.test'])->assertCreated();

        $this->assertLoggedOnce('created', User::where('email', 'ada@example.test')->firstOrFail(), $admin, __('user.created'));
        $this->assertLoggedOnce('created', User::where('email', 'charles@example.test')->firstOrFail(), $admin, __('user.created'));
        $this->assertSame(2, Activity::query()->count());
    }

    public function test_a_rolled_back_user_creation_logs_nothing(): void
    {
        $this->actingAsUser('admin');

        // The second row fails UsersRequest: the whole request is rolled back.
        $this->rest('POST', 'users', [
            ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test'],
            ['first_name' => 'Charles', 'last_name' => 'Babbage', 'email' => 'not-an-email'],
        ])->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'ada@example.test']);
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_updating_and_deleting_a_user_log_once_via_the_api_and_rest(): void
    {
        $first = $this->makeUser('user');
        $second = $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->putJson("/api/users/{$first->slug}", ['first_name' => 'Renamed'] + $this->profile($first))->assertOk();
        $this->rest('PATCH', "users?id=eq.{$second->id}", ['first_name' => 'Renamed'] + $this->profile($second))->assertNoContent();

        $this->assertLoggedOnce('updated', $first, $admin, __('user.updated'));
        $this->assertLoggedOnce('updated', $second, $admin, __('user.updated'));

        $this->deleteJson("/api/users/{$first->slug}")->assertOk();
        $this->rest('DELETE', "users?id=eq.{$second->id}")->assertNoContent();

        $this->assertLoggedOnce('deleted', $first, $admin, __('user.deleted'));
        $this->assertLoggedOnce('deleted', $second, $admin, __('user.deleted'));
        $this->assertSame(4, Activity::query()->count());
    }

    public function test_an_update_without_profile_change_logs_nothing(): void
    {
        $target = $this->makeUser('user');
        $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", $this->profile($target) + ['is_blocked' => false])->assertNoContent();
        $this->putJson("/api/users/{$target->slug}", $this->profile($target))->assertOk();
        // Technical columns (login, OTP, password...) are not a profile update.
        $target->forceFill(['session_user_second' => 3600, 'remember_token' => 'x'])->save();

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_blocking_and_unblocking_a_user_log_the_author_via_the_api_and_rest(): void
    {
        $target = $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/block")->assertOk();
        $this->assertLoggedOnce('blocked', $target, $admin, __('user.blocked'));

        $this->rest('PATCH', "users?id=eq.{$target->id}", $this->profile($target) + ['is_blocked' => false])->assertNoContent();
        $this->assertLoggedOnce('unblocked', $target, $admin, __('user.unblocked'));

        // A block is neither "user updated" nor "user created".
        $this->assertSame(0, Activity::query()->whereIn('event', ['created', 'updated'])->count());
        // The forced logout of the blocked account is logged to that account (HandleBlockStatusChange).
        $this->assertSame(1, Activity::query()->where('event', 'logout')->where('causer_id', $target->id)->count());
    }

    public function test_a_write_without_author_logs_nothing(): void
    {
        $user = User::factory()->create();
        $user->update(['first_name' => 'Console']);
        $user->blockUser();
        $user->delete();
        Menu::create($this->menu('reports'));

        $this->assertSame(0, Activity::query()->whereIn('event', ['created', 'updated', 'deleted', 'blocked', 'unblocked'])->count());
    }

    public function test_rendering_a_users_resource_for_a_write_request_logs_nothing(): void
    {
        $target = $this->makeUser('user');
        $this->actingAsUser('admin');

        foreach ([['POST', '/api/users'], ['PATCH', "/api/users/{$target->slug}"], ['DELETE', "/api/users/{$target->slug}"], ['POST', "/api/users/{$target->slug}/block"]] as [$method, $path]) {
            $rendered = (new UsersResource($target))->toArray(Request::create($path, $method));
            $this->assertArrayHasKey('message', $rendered, $path);
        }

        $this->assertSame(0, Activity::query()->count());
    }

    // -------------------------------------------------------------- helpers --

    private function assertLoggedOnce(string $event, Model $subject, User $causer, string $description): void
    {
        $entries = Activity::query()
            ->where('subject_type', $subject::class)
            ->where('subject_id', $subject->getKey())
            ->where('event', $event)
            ->get();

        $this->assertCount(1, $entries, "one '{$event}' entry for ".$subject::class." #{$subject->getKey()}");
        $entry = $entries->first();
        $this->assertSame(User::class, $entry->causer_type);
        $this->assertSame($causer->id, (int) $entry->causer_id);
        $this->assertSame($description, $entry->description);
    }

    /**
     * @return array<string, mixed>
     */
    private function menu(string $slug): array
    {
        return [
            'name' => ucfirst($slug),
            'slug' => $slug,
            'icon' => 'insights',
            'color' => '#4f46e5',
            'route' => '/index/'.$slug,
            'roles' => ['admin'],
            'category_id' => $this->category->id,
            'order' => 9,
        ];
    }

    private function existingMenu(string $slug): void
    {
        Menu::withoutEvents(fn (): Menu => Menu::create($this->menu($slug)));
    }

    /**
     * @return array{first_name: string, last_name: string, email: string}
     */
    private function profile(User $user): array
    {
        return ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email];
    }
}
