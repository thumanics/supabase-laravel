<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use App\Events\MenuTreeChanged;
use App\Events\PartnerBlockStatusUpdated;
use App\Models\Category;
use App\Models\Conversation;
use App\Models\Country;
use App\Models\Menu;
use App\Models\Module;
use App\Models\User;
use App\Notifications\sendEmailNotification;
use App\Notifications\UserBlockedNotification;
use App\Notifications\UserSpecificNotification;
use App\Services\Modules\ModuleMenuSynchronizer;
use Database\Seeders\MenuDescriptionSeeder;
use Database\Seeders\MenuSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * Notifications tied to a row change are sent by model observers
 * (App\Observers\MenuObserver, App\Observers\UserObserver) instead of
 * controller hooks and API Resources: the classic /api endpoints and
 * /rest/v1/{table} send them exactly once per changed row, after commit, and
 * seeding stays silent.
 *
 * Fixtures are created BEFORE authenticating: a row created by an
 * authenticated author is acknowledged to that author.
 */
class ModelNotificationsTest extends RestTestCase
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

    public function test_creating_a_menu_notifies_via_the_api(): void
    {
        $member = $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->postJson('/api/menus', $this->menu('reports'))->assertCreated();

        $this->assertMenuNotified('created', $admin);
        // One broadcast for everybody, no per-user notification.
        Notification::assertNothingSentTo($member);
    }

    public function test_creating_a_menu_notifies_via_rest(): void
    {
        $member = $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->rest('POST', 'menus', $this->menu('reports'))->assertCreated();

        $this->assertMenuNotified('created', $admin);
        Notification::assertNothingSentTo($member);
    }

    public function test_a_multi_row_rest_write_broadcasts_once_per_row(): void
    {
        $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->rest('POST', 'menus', [$this->menu('reports'), $this->menu('invoices')])->assertCreated();

        Event::assertDispatchedTimes(MenuTreeChanged::class, 2);
        Notification::assertSentToTimes($admin, UserSpecificNotification::class, 2);
    }

    public function test_updating_a_menu_notifies_via_the_api(): void
    {
        $this->existingMenu('reports');
        $admin = $this->actingAsUser('admin');

        $this->patchJson('/api/menus/reports', ['icon' => 'star'])->assertOk();

        $this->assertSame('star', Menu::where('slug', 'reports')->value('icon'));
        $this->assertMenuNotified('updated', $admin);
    }

    public function test_updating_a_menu_notifies_via_rest(): void
    {
        $this->existingMenu('reports');
        $admin = $this->actingAsUser('admin');

        $this->rest('PATCH', 'menus?slug=eq.reports', ['icon' => 'star'])->assertNoContent();

        $this->assertSame('star', Menu::where('slug', 'reports')->value('icon'));
        $this->assertMenuNotified('updated', $admin);
    }

    public function test_deleting_a_menu_notifies_via_the_api(): void
    {
        $this->existingMenu('reports');
        $admin = $this->actingAsUser('admin');

        $this->deleteJson('/api/menus/reports')->assertOk();

        $this->assertFalse(Menu::where('slug', 'reports')->exists());
        $this->assertMenuNotified('deleted', $admin);
    }

    public function test_deleting_a_menu_notifies_via_rest(): void
    {
        $this->existingMenu('reports');
        $admin = $this->actingAsUser('admin');

        $this->rest('DELETE', 'menus?slug=eq.reports')->assertNoContent();

        $this->assertFalse(Menu::where('slug', 'reports')->exists());
        $this->assertMenuNotified('deleted', $admin);
    }

    public function test_a_rolled_back_rest_write_notifies_nobody(): void
    {
        $this->actingAsUser('admin');

        // The second row fails MenuRequest: the whole request is rolled back.
        $this->rest('POST', 'menus', [$this->menu('reports'), ['name' => 'Incomplete']])->assertStatus(422);

        $this->assertFalse(Menu::where('slug', 'reports')->exists());
        Notification::assertNothingSent();
        Event::assertNotDispatched(MenuTreeChanged::class);
    }

    public function test_an_update_that_changes_nothing_notifies_nobody(): void
    {
        $this->existingMenu('reports');
        $this->actingAsUser('admin');

        $this->rest('PATCH', 'menus?slug=eq.reports', ['icon' => 'insights'])->assertNoContent();

        Notification::assertNothingSent();
        Event::assertNotDispatched(MenuTreeChanged::class);
    }

    public function test_the_module_menu_synchronisation_notifies_too(): void
    {
        $this->makeUser('admin');
        $module = Module::create([
            'slug' => 'invoices',
            'label' => 'Invoices',
            'label_singular' => 'Invoice',
            'category_id' => $this->category->id,
            'fields' => [['key' => 'reference', 'label' => 'Reference', 'type' => 'text', 'order' => 0]],
        ]);
        $synchronizer = app(ModuleMenuSynchronizer::class);

        $synchronizer->sync($module);
        Event::assertDispatched(MenuTreeChanged::class, fn (MenuTreeChanged $event): bool => $event->action === 'created');

        $synchronizer->remove($module);
        Event::assertDispatched(MenuTreeChanged::class, fn (MenuTreeChanged $event): bool => $event->action === 'deleted');
        Event::assertDispatchedTimes(MenuTreeChanged::class, 2);
        Notification::assertNothingSent();
    }

    /**
     * The module's own answer tells the administrator; the menu entry it
     * creates or updates is broadcast to the clients without a second
     * "menu created / updated" acknowledgement.
     */
    public function test_writing_a_module_broadcasts_its_menu_without_a_menu_acknowledgement(): void
    {
        $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->postJson('/api/modules', $this->module())
            ->assertCreated()
            ->assertJsonPath('message', __('modules.created'));

        $this->assertTrue(Menu::where('slug', 'invoices')->exists());
        Event::assertDispatchedTimes(MenuTreeChanged::class, 1);
        Event::assertDispatched(MenuTreeChanged::class, fn (MenuTreeChanged $event): bool => $event->action === 'created'
            && $event->excludeUserId === $admin->id);
        Notification::assertNothingSent();

        $this->patchJson('/api/modules/invoices', ['icon' => 'payments'])
            ->assertOk()
            ->assertJsonPath('message', __('modules.updated'));

        $this->assertSame('payments', Menu::where('slug', 'invoices')->value('icon'));
        Event::assertDispatchedTimes(MenuTreeChanged::class, 2);
        Event::assertDispatched(MenuTreeChanged::class, fn (MenuTreeChanged $event): bool => $event->action === 'updated'
            && $event->excludeUserId === $admin->id);
        Notification::assertNothingSent();

        $this->deleteJson('/api/modules/invoices')->assertSuccessful();

        $this->assertFalse(Menu::where('slug', 'invoices')->exists());
        Event::assertDispatchedTimes(MenuTreeChanged::class, 3);
        Event::assertDispatched(MenuTreeChanged::class, fn (MenuTreeChanged $event): bool => $event->action === 'deleted'
            && $event->excludeUserId === $admin->id);
        Notification::assertNothingSent();
    }

    public function test_seeding_sends_no_notification(): void
    {
        $this->makeUser('admin');
        foreach (['Général', 'Données', 'Accès', 'Automatisation', 'Exploitation'] as $order => $name) {
            Category::create(['name' => $name, 'order' => $order + 2]);
        }

        $this->seed([MenuSeeder::class, MenuDescriptionSeeder::class]);
        User::factory()->blocked()->create();

        $this->assertGreaterThan(0, Menu::count());
        Notification::assertNothingSent();
        Event::assertNotDispatched(MenuTreeChanged::class);
    }

    // ------------------------------------------------------- users: profile --

    public function test_creating_a_user_notifies_the_author_via_the_api(): void
    {
        $admin = $this->actingAsUser('admin');

        $this->postJson('/api/users', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test'])->assertCreated();

        $this->assertAuthorNotified($admin, __('user.created'));
    }

    public function test_creating_a_user_notifies_the_author_via_rest(): void
    {
        $admin = $this->actingAsUser('admin');

        $this->rest('POST', 'users', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test'])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'ada@example.test']);
        $this->assertAuthorNotified($admin, __('user.created'));
        $created = User::where('email', 'ada@example.test')->firstOrFail();
        Notification::assertSentTo($created, sendEmailNotification::class, fn (sendEmailNotification $n): bool => $n->type === 'account_created');
    }

    /**
     * The generated password leaves once the account is committed: a rolled
     * back account receives no credentials.
     */
    public function test_a_rolled_back_user_creation_sends_no_credentials(): void
    {
        $this->actingAsUser('admin');

        // The second row fails UsersRequest: the whole request is rolled back.
        $this->rest('POST', 'users', [
            ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test'],
            ['first_name' => 'Charles', 'last_name' => 'Babbage', 'email' => 'not-an-email'],
        ])->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'ada@example.test']);
        Notification::assertSentTimes(sendEmailNotification::class, 0);
        Notification::assertNothingSent();
    }

    public function test_updating_a_user_notifies_the_author_once_via_the_api(): void
    {
        $target = $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        // The country used to be saved a second time (afterUpdate).
        $this->putJson("/api/users/{$target->slug}", ['first_name' => 'Renamed', 'country_id' => $this->country()] + $this->profile($target))->assertOk();

        $this->assertSame('Renamed', $target->fresh()->first_name);
        $this->assertAuthorNotified($admin, __('user.updated'));
    }

    public function test_updating_a_user_notifies_the_author_once_via_rest(): void
    {
        $target = $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", ['first_name' => 'Renamed', 'country_id' => $this->country()] + $this->profile($target))->assertNoContent();

        $this->assertSame('Renamed', $target->fresh()->first_name);
        $this->assertAuthorNotified($admin, __('user.updated'));
    }

    public function test_deleting_a_user_notifies_the_author_via_the_api(): void
    {
        $target = $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->deleteJson("/api/users/{$target->slug}")->assertOk();

        $this->assertNull($target->fresh());
        $this->assertAuthorNotified($admin, __('user.deleted'));
    }

    public function test_deleting_a_user_notifies_the_author_via_rest(): void
    {
        $target = $this->makeUser('user');
        $admin = $this->actingAsUser('admin');

        $this->rest('DELETE', "users?id=eq.{$target->id}")->assertNoContent();

        $this->assertNull($target->fresh());
        $this->assertAuthorNotified($admin, __('user.deleted'));
    }

    public function test_an_update_without_profile_change_notifies_nobody(): void
    {
        $target = $this->makeUser('user');
        $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", $this->profile($target) + ['is_blocked' => false])->assertNoContent();
        $this->putJson("/api/users/{$target->slug}", $this->profile($target))->assertOk();
        // Technical columns (login, OTP, password...) are not a profile update.
        $target->forceFill(['session_user_second' => 3600, 'remember_token' => 'x'])->save();

        Notification::assertNothingSent();
    }

    public function test_a_user_created_without_author_notifies_nobody(): void
    {
        $user = User::factory()->create();
        $user->update(['first_name' => 'Console']);
        $user->delete();

        Notification::assertNothingSent();
    }

    // -------------------------------------------------------- users: block --

    public function test_blocking_a_user_notifies_via_the_api(): void
    {
        $target = $this->signedInUser();
        $admin = $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/block")->assertOk();

        $this->assertTrue($target->fresh()->isBlocked());
        $this->assertBlockNotified($target, $admin, true);
    }

    public function test_blocking_a_user_notifies_via_rest(): void
    {
        $target = $this->signedInUser();
        $admin = $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", $this->profile($target) + ['is_blocked' => true])->assertNoContent();

        $this->assertTrue($target->fresh()->isBlocked());
        $this->assertBlockNotified($target, $admin, true);
    }

    /**
     * One write, one acknowledgement: "user blocked", not "user updated" on
     * top of it, even when the profile changes in the same write.
     */
    public function test_blocking_and_renaming_in_one_write_is_acknowledged_once_via_rest(): void
    {
        $target = $this->signedInUser();
        $admin = $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", ['first_name' => 'Renamed', 'is_blocked' => true] + $this->profile($target))->assertNoContent();

        $target = $target->fresh();
        $this->assertSame('Renamed', $target->first_name);
        $this->assertTrue($target->isBlocked());
        $this->assertBlockNotified($target, $admin, true);
    }

    public function test_blocking_and_renaming_in_one_write_is_acknowledged_once_via_the_api(): void
    {
        $target = $this->signedInUser();
        $admin = $this->actingAsUser('admin');

        $this->putJson("/api/users/{$target->slug}", ['first_name' => 'Renamed', 'is_blocked' => true] + $this->profile($target))->assertOk();

        $target = $target->fresh();
        $this->assertSame('Renamed', $target->first_name);
        $this->assertTrue($target->isBlocked());
        $this->assertBlockNotified($target, $admin, true);
    }

    /**
     * The consequences follow the committed state, not the value seen when
     * the row was written: blocked then unblocked again before the commit,
     * the account was never blocked.
     */
    public function test_the_block_consequences_follow_the_committed_state(): void
    {
        Event::fake([MenuTreeChanged::class, PartnerBlockStatusUpdated::class]);
        $target = $this->signedInUser();
        $admin = $this->actingAsUser('admin');

        DB::transaction(function () use ($target): void {
            $target->blockUser();
            $target->unblockUser();
        });

        $this->assertFalse($target->fresh()->isBlocked());
        $this->assertSame(1, $target->tokens()->count(), 'the account keeps its API tokens');
        $this->assertSame(1, (int) $target->fresh()->otp_status_auth);

        // No net change: neither "blocked" nor "unblocked", for anyone.
        Notification::assertNothingSentTo($target);
        Notification::assertNothingSentTo($admin);
        Event::assertNotDispatched(PartnerBlockStatusUpdated::class);
    }

    public function test_a_rolled_back_block_leaves_no_state_behind(): void
    {
        $target = $this->signedInUser();
        $admin = $this->actingAsUser('admin');

        try {
            DB::transaction(function () use ($target): void {
                $target->blockUser();

                throw new \RuntimeException('abandon');
            });
        } catch (\RuntimeException) {
        }

        $this->assertFalse($target->fresh()->isBlocked());
        Notification::assertNothingSentTo($target);

        // The next block of the same account, outside the abandoned
        // transaction, is notified normally.
        $target->refresh()->blockUser();

        $this->assertTrue($target->fresh()->isBlocked());
        $this->assertBlockNotified($target, $admin, true);
    }

    public function test_unblocking_a_user_notifies_via_the_api(): void
    {
        $target = $this->makeUser('user', ['is_blocked' => true]);
        $admin = $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/unblock")->assertOk();

        $this->assertFalse($target->fresh()->isBlocked());
        $this->assertBlockNotified($target, $admin, false);
    }

    public function test_unblocking_a_user_notifies_via_rest(): void
    {
        $target = $this->makeUser('user', ['is_blocked' => true]);
        $admin = $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", $this->profile($target) + ['is_blocked' => false])->assertNoContent();

        $this->assertFalse($target->fresh()->isBlocked());
        $this->assertBlockNotified($target, $admin, false);
    }

    public function test_toggle_block_notifies_once(): void
    {
        $target = $this->signedInUser();
        $admin = $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/toggle-block")->assertOk();

        $this->assertBlockNotified($target, $admin, true);
    }

    public function test_conversation_partners_are_told_through_rest_too(): void
    {
        Event::fake([PartnerBlockStatusUpdated::class]);
        $target = $this->makeUser('user');
        $conversation = Conversation::create(['name' => 'chat', 'type' => 'direct']);
        $conversation->participants()->attach([$target->id, $this->makeUser('user')->id]);
        $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", $this->profile($target) + ['is_blocked' => true])->assertNoContent();

        Event::assertDispatchedTimes(PartnerBlockStatusUpdated::class, 1);
        Event::assertDispatched(PartnerBlockStatusUpdated::class, fn (PartnerBlockStatusUpdated $event): bool => $event->isBlocked
            && $event->user->is($target)
            && $event->conversation->is($conversation));
    }

    public function test_conversation_partners_are_told_through_the_api_block_endpoint(): void
    {
        Event::fake([PartnerBlockStatusUpdated::class]);
        $target = $this->makeUser('user');
        $conversation = Conversation::create(['name' => 'chat', 'type' => 'direct']);
        $conversation->participants()->attach([$target->id, $this->makeUser('user')->id]);
        $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/block")->assertOk();

        Event::assertDispatchedTimes(PartnerBlockStatusUpdated::class, 1);
        Event::assertDispatched(PartnerBlockStatusUpdated::class, fn (PartnerBlockStatusUpdated $event): bool => $event->isBlocked
            && $event->user->is($target)
            && $event->conversation->is($conversation));
    }

    public function test_only_an_administrator_blocks_and_never_themselves(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->actingAsUser('user');

        // A member may update their own profile, not their block status.
        $this->rest('PATCH', "users?id=eq.{$member->id}", $this->profile($member) + ['is_blocked' => true])->assertNoContent();
        $this->assertFalse($member->fresh()->isBlocked());

        Sanctum::actingAs($admin, ['*'], 'sanctum');
        $this->rest('PATCH', "users?id=eq.{$admin->id}", $this->profile($admin) + ['is_blocked' => true])->assertNoContent();
        $this->assertFalse($admin->fresh()->isBlocked());

        Notification::assertNothingSent();
    }

    public function test_the_blocked_flag_is_validated(): void
    {
        $target = $this->makeUser('user');
        $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", $this->profile($target) + ['is_blocked' => 'soon'])->assertStatus(422);

        $this->assertFalse($target->fresh()->isBlocked());
    }

    // -------------------------------------------------------------- helpers --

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

    /**
     * A fixture row, written without model events: only the write under test
     * is broadcast.
     */
    private function existingMenu(string $slug): void
    {
        Menu::withoutEvents(fn (): Menu => Menu::create($this->menu($slug)));
    }

    private function country(): int
    {
        return (int) Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'x', 'dial_code' => '+225'])->id;
    }

    /**
     * @return array{first_name: string, last_name: string, email: string}
     */
    private function profile(User $user): array
    {
        return ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email];
    }

    /**
     * One MenuTreeChanged broadcast for every client, the acknowledgement to
     * the author, once each.
     */
    private function assertMenuNotified(string $action, User $author): void
    {
        Event::assertDispatchedTimes(MenuTreeChanged::class, 1);
        Event::assertDispatched(MenuTreeChanged::class, fn (MenuTreeChanged $event): bool => $event->action === $action
            && $event->excludeUserId === $author->id);

        $this->assertAuthorNotified($author, __('menus.'.$action));
    }

    /**
     * @return array<string, mixed>
     */
    private function module(): array
    {
        return [
            'slug' => 'invoices',
            'label' => 'Invoices',
            'label_singular' => 'Invoice',
            'description' => 'Customer invoices',
            'icon' => 'receipt',
            'color' => '#4f46e5',
            'data_source' => 'managed',
            'category_id' => $this->category->id,
            'menu_order' => 5,
            'page_size' => 10,
            'is_enabled' => true,
            'roles' => [],
            'fields' => [
                ['key' => 'reference', 'label' => 'Reference', 'type' => 'text', 'required' => true, 'showInTable' => true, 'order' => 0],
            ],
        ];
    }

    private function assertAuthorNotified(User $author, string $message): void
    {
        Notification::assertSentToTimes($author, UserSpecificNotification::class, 1);
        Notification::assertSentTo($author, UserSpecificNotification::class, fn (UserSpecificNotification $n): bool => ($n->payloadData['message'] ?? null) === $message);
    }

    private function assertBlockNotified(User $target, User $admin, bool $isBlocked): void
    {
        Notification::assertSentToTimes($target, UserBlockedNotification::class, 1);
        Notification::assertSentTo($target, UserBlockedNotification::class, fn (UserBlockedNotification $n): bool => $n->isBlocked === $isBlocked);

        Notification::assertSentToTimes($target, sendEmailNotification::class, 1);
        Notification::assertSentTo($target, sendEmailNotification::class, fn (sendEmailNotification $n): bool => $n->type === ($isBlocked ? 'account_blocked' : 'unaccount_blocked'));

        // The administrator's acknowledgement, and no "user updated" on top of it.
        $names = ['first_name' => $target->first_name, 'last_name' => $target->last_name];
        $this->assertAuthorNotified($admin, __($isBlocked ? 'user.blocked' : 'user.unblocked', $names));

        if ($isBlocked) {
            $this->assertSame(0, $target->tokens()->count(), 'a blocked user loses its API tokens');
            $this->assertSame(0, (int) $target->fresh()->otp_status_auth, 'a blocked user loses its second-factor state');
        }
    }

    /**
     * A signed-in account, second factor passed, with an API token.
     */
    private function signedInUser(): User
    {
        $user = $this->makeUser('user', ['otp_status_auth' => 1]);
        $user->createToken('session');

        return $user;
    }
}
