<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Language;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * IDOR closures on endpoints that act on another account's data.
 */
class OwnershipHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    protected array $headers = ['Accept-Language' => 'fr'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUser(string $role = 'user'): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => false,
        ]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function language(): Language
    {
        return Language::create(['code' => 'pt', 'name' => 'Portuguese', 'flag' => 'pt.svg']);
    }

    private function notificationFor(User $user): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\UserSpecificNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['message' => 'x']),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    // ---- users/{user}/languages and users/{user}/country --------------------

    public function test_a_user_can_change_their_own_language(): void
    {
        $me = $this->makeUser();
        Sanctum::actingAs($me);

        $this->postJson("/api/users/{$me->id}/languages/associate", ['related_key' => $this->language()->id], $this->headers)
            ->assertOk();
    }

    public function test_a_user_cannot_read_or_change_another_users_relations(): void
    {
        $victim = $this->makeUser();
        Sanctum::actingAs($this->makeUser());

        $this->postJson("/api/users/{$victim->id}/languages/associate", ['related_key' => $this->language()->id], $this->headers)
            ->assertStatus(403);
        $this->getJson("/api/users/{$victim->id}/languages", $this->headers)->assertStatus(403);
        $this->getJson("/api/users/{$victim->id}/country", $this->headers)->assertStatus(403);
    }

    public function test_an_admin_keeps_access_to_other_users_relations(): void
    {
        $target = $this->makeUser();
        Sanctum::actingAs($this->makeUser('admin'));

        $this->postJson("/api/users/{$target->id}/languages/associate", ['related_key' => $this->language()->id], $this->headers)
            ->assertOk();
        $this->getJson("/api/users/{$target->id}/languages", $this->headers)->assertOk();
    }

    // ---- notifications ------------------------------------------------------

    public function test_mark_all_received_only_touches_the_callers_notifications(): void
    {
        $me = $this->makeUser();
        $other = $this->makeUser();
        $mine = $this->notificationFor($me);
        $theirs = $this->notificationFor($other);

        Sanctum::actingAs($me);

        $this->postJson('/api/read-all-others-notifications', [], $this->headers)->assertOk();

        $this->assertNotNull(DB::table('notifications')->where('id', $mine)->value('read_at'));
        $this->assertNull(DB::table('notifications')->where('id', $theirs)->value('read_at'));
    }

    public function test_the_debug_notification_endpoint_is_gone(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri());

        $this->assertFalse($uris->contains('api/sendmessage'));
    }

    // ---- documents ----------------------------------------------------------

    private function document(User $owner, string $alias): Document
    {
        return Document::create([
            'user_id' => $owner->id,
            'name' => $alias,
            'description' => $alias,
            'allias_name' => $alias,
        ]);
    }

    public function test_a_user_cannot_read_or_delete_another_users_documents(): void
    {
        $victim = $this->makeUser();
        $doc = $this->document($victim, 'dir_victim');

        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/documents/dir_victim', $this->headers)
            ->assertOk()->assertJsonPath('data.files_info', []);
        $this->deleteJson("/api/documents/{$doc->slug}", [], $this->headers)->assertStatus(404);
        $this->deleteJson('/api/documents/batch', ['resources' => [$doc->slug]], $this->headers)->assertOk();
        $this->putJson('/api/documents/dir_victim', [], $this->headers)->assertStatus(404);

        $this->assertNotNull($doc->fresh(), 'a foreign document must survive');
    }

    public function test_the_owner_can_delete_their_document(): void
    {
        $me = $this->makeUser();
        $doc = $this->document($me, 'dir_mine');

        Sanctum::actingAs($me);

        $this->deleteJson("/api/documents/{$doc->slug}", [], $this->headers)->assertOk();
        $this->assertNull($doc->fresh());
    }
}
