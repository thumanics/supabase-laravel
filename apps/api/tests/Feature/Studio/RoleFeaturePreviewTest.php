<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Services\Studio\PlatformFeatures;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Modules de la plateforme > "Ce que voit chaque rôle": read-only
 * preview of the bricks a role reaches and of its sidebar, which must be
 * exactly what GET /api/user-menus returns for a user of that role.
 */
class RoleFeaturePreviewTest extends AuthTestCase
{
    private const URL = '/api/studio/features/preview';

    /** @var array<string, mixed> */
    private array $admin = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->admin = $this->browserLogin($this->makeUser('admin'));
    }

    /**
     * @param  list<string>  $roles
     */
    private function menu(string $slug, array $roles, int $categoryId, int $order = 0): void
    {
        DB::table('menus')->insert([
            'name' => $slug, 'slug' => $slug, 'icon' => 'x', 'color' => '#000', 'route' => '/index/'.$slug,
            'roles' => json_encode($roles), 'disable' => 1, 'category_id' => $categoryId, 'order' => $order,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedMenus(): void
    {
        $general = DB::table('categories')->insertGetId(['name' => 'General', 'slug' => 'general', 'order' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $studio = DB::table('categories')->insertGetId(['name' => 'Studio', 'slug' => 'studio', 'order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->menu('dashboard', ['admin', 'user'], $general, 1);
        $this->menu('chat', ['admin', 'user'], $general, 2);
        $this->menu('studio-storage', ['admin'], $studio, 3);
        $this->menu('studio-realtime', ['admin'], $studio, 4);
        $this->menu('studio-alerts', ['admin'], $studio, 5);
    }

    private function preview(?string $role = null): TestResponse
    {
        return $this->send($this->admin, 'GET', self::URL.($role === null ? '' : '?role='.$role));
    }

    private function toggle(string $key, bool $enabled): void
    {
        $this->send($this->admin, 'PUT', '/api/studio/features/'.$key, ['enabled' => $enabled, 'cascade' => true])->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function brick(TestResponse $response, string $key): array
    {
        return collect($response->json('data.bricks'))->firstWhere('key', $key);
    }

    public function test_the_preview_of_a_role_is_what_user_menus_returns_for_a_user_of_that_role(): void
    {
        $this->seedMenus();
        $this->toggle('realtime', false);

        foreach (['user', 'admin'] as $role) {
            $device = $this->browserLogin($this->makeUser($role));
            $expected = $this->send($device, 'GET', '/api/user-menus')->assertOk()->json('data');

            $preview = $this->preview($role)->assertOk()->assertJsonPath('data.role', $role);

            $this->assertEquals($expected, $preview->json('data.menus'), 'the sidebar of '.$role);
            $grouped = array_merge(...array_column($preview->json('data.groups'), 'slugs'));
            $this->assertEqualsCanonicalizing(array_column($expected, 'slug'), $grouped);
        }
    }

    public function test_the_sidebar_is_grouped_by_category_in_the_order_of_the_categories(): void
    {
        $this->seedMenus();

        $groups = $this->preview('admin')->assertOk()->json('data.groups');

        $this->assertSame(['studio', 'general'], array_column(array_column($groups, 'category'), 'slug'));
        $this->assertSame(['studio-storage', 'studio-realtime', 'studio-alerts'], $groups[0]['slugs']);
        $this->assertSame(['dashboard', 'chat'], $groups[1]['slugs']);

        $user = $this->preview('user')->json('data.groups');
        $this->assertCount(1, $user);
        $this->assertSame(['dashboard', 'chat'], $user[0]['slugs']);
    }

    public function test_a_brick_that_is_off_is_hidden_for_everybody_with_its_reason(): void
    {
        $this->seedMenus();
        $this->toggle('realtime', false);

        foreach (['user', 'admin'] as $role) {
            $response = $this->preview($role)->assertOk();

            $realtime = $this->brick($response, 'realtime');
            $this->assertFalse($realtime['enabled']);
            $this->assertFalse($realtime['reachable']);
            $this->assertSame('brick_off', $realtime['reason']);

            $chat = $this->brick($response, 'chat');
            $this->assertSame('brick_off', $chat['reason'], 'chat needs realtime: cascaded off');
        }

        $hidden = collect($this->preview('admin')->json('data.hidden'));
        $this->assertTrue($hidden->contains(fn (array $item): bool => $item === ['kind' => 'menu', 'key' => 'studio-realtime', 'brick' => 'realtime', 'reason' => 'brick_off']));
        $this->assertTrue($hidden->contains(fn (array $item): bool => $item === ['kind' => 'menu', 'key' => 'chat', 'brick' => 'chat', 'reason' => 'brick_off']));
    }

    public function test_an_administrator_brick_is_hidden_from_a_user_as_admin_only(): void
    {
        $this->seedMenus();

        $user = $this->preview('user')->assertOk();
        $alerts = $this->brick($user, 'alerts');
        $this->assertTrue($alerts['enabled']);
        $this->assertTrue($alerts['admin_only']);
        $this->assertFalse($alerts['reachable']);
        $this->assertSame('admin_only', $alerts['reason']);
        $this->assertContains(['kind' => 'brick', 'key' => 'alerts', 'brick' => 'alerts', 'reason' => 'admin_only'], $user->json('data.hidden'));

        $admin = $this->brick($this->preview('admin')->assertOk(), 'alerts');
        $this->assertTrue($admin['reachable']);
        $this->assertTrue($admin['in_sidebar']);
        $this->assertNull($admin['reason']);
    }

    public function test_a_reachable_brick_whose_entries_do_not_list_the_role_says_so(): void
    {
        $this->seedMenus();

        $user = $this->preview('user')->assertOk();

        $storage = $this->brick($user, 'storage');
        $this->assertTrue($storage['reachable'], 'the storage API serves every signed-in role');
        $this->assertFalse($storage['in_sidebar']);
        $this->assertSame('role_not_allowed', $storage['reason']);

        $chat = $this->brick($user, 'chat');
        $this->assertTrue($chat['in_sidebar']);
        $this->assertNull($chat['reason']);

        $graphql = $this->brick($user, 'graphql');
        $this->assertTrue($graphql['reachable']);
        $this->assertNull($graphql['reason'], 'no sidebar entry at all: nothing to hide');
    }

    public function test_every_brick_of_the_catalogue_is_described(): void
    {
        $response = $this->preview('user')->assertOk();

        $this->assertSame(array_keys(PlatformFeatures::catalogue()), array_column($response->json('data.bricks'), 'key'));
        $this->assertContains('admin', $response->json('data.roles'));
        $this->assertContains('user', $response->json('data.roles'));
    }

    public function test_the_default_role_is_user_and_an_unknown_one_is_refused(): void
    {
        $this->preview()->assertOk()->assertJsonPath('data.role', 'user');
        $this->preview('nobody')->assertStatus(422)->assertJsonValidationErrors('role');
    }

    public function test_only_an_administrator_uses_the_preview_and_it_changes_nothing(): void
    {
        $this->seedMenus();
        $before = DB::table('platform_settings')->count();

        $this->preview('user')->assertOk();
        $this->assertSame($before, DB::table('platform_settings')->count());

        $guest = ['jar' => []];
        $this->send($guest, 'GET', self::URL)->assertUnauthorized();

        $device = $this->browserLogin($this->makeUser('user'));
        $this->send($device, 'GET', self::URL)->assertForbidden();
    }
}
