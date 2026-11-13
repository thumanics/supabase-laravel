<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use Illuminate\Support\Facades\Route;

/**
 * Channels of /api/chat: gates of the routes, creation, visibility of
 * public and private channels, direct conversations, settings, deletion.
 */
class ChannelApiTest extends ChatTestCase
{
    public function test_every_chat_route_carries_the_gates_of_the_data_api_and_runs_under_rls(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/chat'));

        $this->assertGreaterThan(10, $routes->count());

        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            foreach (['auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified', 'rls'] as $gate) {
                $this->assertContains($gate, $middleware, "{$route->uri()} lacks {$gate}");
            }
        }
    }

    public function test_a_guest_an_unverified_and_a_blocked_account_are_refused(): void
    {
        $this->getJson('/api/chat/channels')->assertUnauthorized();

        // EnsureEmailIsVerified answers 400 in this application.
        $this->actingAsUser($this->makeUser(['email_verified_at' => null]))
            ->getJson('/api/chat/channels')->assertStatus(400);

        $this->actingAsUser($this->makeUser(['is_blocked' => true]))
            ->getJson('/api/chat/channels')->assertForbidden();
    }

    public function test_the_staff_sets_and_removes_the_image_of_the_channel(): void
    {
        $owner = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC);
        $url = "/api/chat/channels/{$channel->id}";

        $this->actingAsUser($owner)->patchJson($url, ['avatar_path' => "{$channel->id}/avatar.png"])
            ->assertOk()->assertJsonPath('data.avatar_path', "{$channel->id}/avatar.png");
        $this->patchJson($url, ['avatar_path' => 'another-channel/avatar.png'])->assertStatus(422);
        $this->patchJson($url, ['avatar_path' => "{$channel->id}/notes.pdf"])->assertStatus(422);
        $this->patchJson($url, ['avatar_path' => null])->assertOk()->assertJsonPath('data.avatar_path', null);
        $this->postJson('/api/chat/channels', ['name' => 'with image', 'avatar_path' => 'x/y.png'])->assertStatus(422);
    }

    public function test_creating_a_channel_makes_its_creator_the_owner_and_invites_the_listed_accounts(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $blocked = $this->makeUser(['is_blocked' => true]);

        $id = $this->actingAsUser($alice)->postJson('/api/chat/channels', [
            'name' => '  Projet   Alpha ',
            'type' => 'private',
            'topic' => 'Launch',
            'members' => [$bob->id, $blocked->id, $alice->id],
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Projet Alpha')
            ->assertJsonPath('data.type', 'private')
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.member_count', 2)
            ->json('data.id');

        $this->assertDatabaseHas('chat_members', ['channel_id' => $id, 'user_id' => $alice->id, 'role' => 'owner']);
        $this->assertDatabaseHas('chat_members', ['channel_id' => $id, 'user_id' => $bob->id, 'role' => 'member']);
        $this->assertDatabaseMissing('chat_members', ['channel_id' => $id, 'user_id' => $blocked->id]);
    }

    public function test_channel_input_is_validated_and_names_are_unique_whatever_the_case(): void
    {
        $alice = $this->makeUser();
        $this->makeChannel($this->makeUser(), Channel::TYPE_PRIVATE)->update(['name' => 'Secret']);

        $this->actingAsUser($alice);
        $this->postJson('/api/chat/channels', [])->assertJsonValidationErrors('name');
        $this->postJson('/api/chat/channels', ['name' => '<script>'])->assertJsonValidationErrors('name');
        $this->postJson('/api/chat/channels', ['name' => 'ok', 'type' => 'direct'])->assertJsonValidationErrors('type');
        $this->postJson('/api/chat/channels', ['name' => 'secret'])->assertJsonValidationErrors('name');

        // The refused insert did not poison the request: the next one works.
        $this->postJson('/api/chat/channels', ['name' => 'general'])->assertCreated();
    }

    public function test_the_list_only_holds_the_channels_of_the_account_and_the_directory_the_public_ones_it_has_not_joined(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $mine = $this->makeChannel($bob, Channel::TYPE_PRIVATE, $alice);
        $open = $this->makeChannel($bob, Channel::TYPE_PUBLIC);
        $hidden = $this->makeChannel($bob, Channel::TYPE_PRIVATE);

        $this->actingAsUser($alice);

        $this->getJson('/api/chat/channels')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('data.0.role', 'member');

        $this->getJson('/api/chat/channels/directory')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $open->id)
            ->assertJsonPath('data.0.is_member', false);

        $this->getJson("/api/chat/channels/{$open->id}")->assertOk()->assertJsonPath('data.is_member', false);
        $this->getJson("/api/chat/channels/{$hidden->id}")->assertNotFound();
        $this->getJson('/api/chat/channels/not-a-uuid')->assertNotFound();
    }

    public function test_a_direct_conversation_is_opened_once_per_pair_and_shows_the_other_account(): void
    {
        $alice = $this->makeUser(['first_name' => 'Alice']);
        $bob = $this->makeUser(['first_name' => 'Bob']);

        $id = $this->actingAsUser($alice)->postJson('/api/chat/direct', ['user_id' => $bob->id])
            ->assertOk()
            ->assertJsonPath('data.type', 'direct')
            ->assertJsonPath('data.peer.first_name', 'Bob')
            ->json('data.id');

        $this->actingAsUser($bob)->postJson('/api/chat/direct', ['user_id' => $alice->id])
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.peer.first_name', 'Alice');

        $this->assertSame(1, Channel::query()->where('type', 'direct')->count());
        $this->assertSame(2, Member::query()->where('channel_id', $id)->count());
    }

    public function test_a_direct_conversation_needs_another_reachable_account_and_cannot_be_changed(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $blocked = $this->makeUser(['is_blocked' => true]);

        $this->actingAsUser($alice);
        $this->postJson('/api/chat/direct', ['user_id' => $alice->id])->assertJsonValidationErrors('user_id');
        $this->postJson('/api/chat/direct', ['user_id' => $blocked->id])->assertJsonValidationErrors('user_id');
        $this->postJson('/api/chat/direct', ['user_id' => 999999])->assertJsonValidationErrors('user_id');

        $id = $this->postJson('/api/chat/direct', ['user_id' => $bob->id])->json('data.id');

        $this->patchJson("/api/chat/channels/{$id}", ['name' => 'renamed'])->assertForbidden();
        $this->deleteJson("/api/chat/channels/{$id}")->assertForbidden();
        $this->postJson("/api/chat/channels/{$id}/leave")->assertForbidden();
        $this->postJson("/api/chat/channels/{$id}/members", ['user_ids' => [$this->makeUser()->id]])->assertForbidden();
    }

    public function test_owners_and_moderators_change_the_settings_and_only_an_owner_deletes(): void
    {
        $owner = $this->makeUser();
        $moderator = $this->makeUser();
        $member = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC, $member);
        $this->addMember($channel, $moderator, Member::ROLE_MODERATOR);

        $this->actingAsUser($member)->patchJson("/api/chat/channels/{$channel->id}", ['topic' => 'x'])->assertForbidden();
        $this->deleteJson("/api/chat/channels/{$channel->id}")->assertForbidden();

        $this->actingAsUser($moderator)->patchJson("/api/chat/channels/{$channel->id}", ['topic' => 'New topic', 'type' => 'private'])
            ->assertOk()
            ->assertJsonPath('data.topic', 'New topic')
            ->assertJsonPath('data.type', 'private');
        $this->deleteJson("/api/chat/channels/{$channel->id}")->assertForbidden();

        $this->actingAsUser($owner)->deleteJson("/api/chat/channels/{$channel->id}")->assertNoContent();
        $this->assertDatabaseMissing('chat_channels', ['id' => $channel->id]);
        $this->assertDatabaseMissing('chat_members', ['channel_id' => $channel->id]);
    }

    public function test_the_people_picker_returns_names_of_reachable_accounts_only(): void
    {
        $alice = $this->makeUser(['first_name' => 'Alice', 'last_name' => 'Martin']);
        $this->makeUser(['first_name' => 'Bob', 'last_name' => 'Martin']);
        $this->makeUser(['first_name' => 'Carl', 'last_name' => 'Martin', 'is_blocked' => true]);
        $this->makeUser(['first_name' => 'Dora', 'last_name' => 'Martin', 'email_verified_at' => null]);

        $response = $this->actingAsUser($alice)->getJson('/api/chat/users?q=martin')->assertOk();

        $response->assertJsonCount(1, 'data')->assertJsonPath('data.0.first_name', 'Bob');
        $this->assertSame(['id', 'first_name', 'last_name', 'active'], array_keys($response->json('data.0')));
    }
}
