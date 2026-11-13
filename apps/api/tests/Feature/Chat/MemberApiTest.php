<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;

/**
 * Members and roles of a channel: joining, inviting, changing roles,
 * removing and leaving.
 */
class MemberApiTest extends ChatTestCase
{
    public function test_anybody_joins_a_public_channel_and_a_private_one_is_by_invitation(): void
    {
        $owner = $this->makeUser();
        $alice = $this->makeUser();
        $public = $this->makeChannel($owner);
        $private = $this->makeChannel($owner, Channel::TYPE_PRIVATE);

        $this->actingAsUser($alice);
        $this->postJson("/api/chat/channels/{$public->id}/join")->assertOk()->assertJsonPath('data.role', 'member');
        $this->postJson("/api/chat/channels/{$public->id}/join")->assertOk();
        $this->assertSame(1, Member::query()->where('channel_id', $public->id)->where('user_id', $alice->id)->count());

        $this->postJson("/api/chat/channels/{$private->id}/join")->assertNotFound();
    }

    public function test_members_are_listed_to_the_members_of_a_private_channel_only(): void
    {
        $owner = $this->makeUser(['first_name' => 'Olga']);
        $alice = $this->makeUser();
        $outsider = $this->makeUser();
        $private = $this->makeChannel($owner, Channel::TYPE_PRIVATE, $alice);

        $this->actingAsUser($alice)->getJson("/api/chat/channels/{$private->id}/members")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.role', 'owner')
            ->assertJsonPath('data.0.first_name', 'Olga');

        $this->actingAsUser($outsider)->getJson("/api/chat/channels/{$private->id}/members")->assertNotFound();
    }

    public function test_owners_and_moderators_invite_reachable_accounts(): void
    {
        $owner = $this->makeUser();
        $member = $this->makeUser();
        $guest = $this->makeUser();
        $blocked = $this->makeUser(['is_blocked' => true]);
        $channel = $this->makeChannel($owner, Channel::TYPE_PRIVATE, $member);

        $this->actingAsUser($member)->postJson("/api/chat/channels/{$channel->id}/members", ['user_ids' => [$guest->id]])->assertForbidden();

        $this->actingAsUser($owner);
        $this->postJson("/api/chat/channels/{$channel->id}/members", ['user_ids' => [$blocked->id]])->assertJsonValidationErrors('user_ids');
        $this->postJson("/api/chat/channels/{$channel->id}/members", ['user_ids' => [$guest->id, $member->id]])
            ->assertCreated()
            ->assertJsonCount(3, 'data');

        // The newcomer now sees the private channel.
        $this->actingAsUser($guest)->getJson("/api/chat/channels/{$channel->id}")->assertOk()->assertJsonPath('data.role', 'member');
    }

    public function test_only_an_owner_changes_roles_and_a_channel_keeps_an_owner(): void
    {
        $owner = $this->makeUser();
        $member = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC, $member);
        $url = "/api/chat/channels/{$channel->id}/members";

        $this->actingAsUser($member)->patchJson("{$url}/{$owner->id}", ['role' => 'member'])->assertForbidden();

        $this->actingAsUser($owner);
        $this->patchJson("{$url}/{$member->id}", ['role' => 'admin'])->assertJsonValidationErrors('role');
        $this->patchJson("{$url}/{$owner->id}", ['role' => 'member'])->assertJsonValidationErrors('role');
        $this->patchJson("{$url}/{$member->id}", ['role' => 'moderator'])->assertOk()->assertJsonPath('data.role', 'moderator');
        $this->patchJson("{$url}/{$member->id}", ['role' => 'owner'])->assertOk();
        $this->patchJson("{$url}/{$owner->id}", ['role' => 'member'])->assertOk()->assertJsonPath('data.role', 'member');
        $this->patchJson("{$url}/999999", ['role' => 'member'])->assertForbidden();
    }

    public function test_an_owner_removes_anybody_and_a_moderator_plain_members_only(): void
    {
        $owner = $this->makeUser();
        $moderator = $this->makeUser();
        $member = $this->makeUser();
        $other = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC, $member, $other);
        $this->addMember($channel, $moderator, Member::ROLE_MODERATOR);
        $url = "/api/chat/channels/{$channel->id}/members";

        $this->actingAsUser($member)->deleteJson("{$url}/{$other->id}")->assertForbidden();

        $this->actingAsUser($moderator);
        $this->deleteJson("{$url}/{$owner->id}")->assertForbidden();
        $this->deleteJson("{$url}/{$member->id}")->assertNoContent();

        $this->actingAsUser($owner)->deleteJson("{$url}/{$moderator->id}")->assertNoContent();
        $this->assertSame(2, Member::query()->where('channel_id', $channel->id)->count());
    }

    public function test_a_member_leaves_and_the_last_owner_hands_over_first(): void
    {
        $owner = $this->makeUser();
        $member = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC, $member);

        $this->actingAsUser($owner)->postJson("/api/chat/channels/{$channel->id}/leave")->assertStatus(409);

        $this->actingAsUser($member)->postJson("/api/chat/channels/{$channel->id}/leave")->assertNoContent();
        $this->assertDatabaseMissing('chat_members', ['channel_id' => $channel->id, 'user_id' => $member->id]);
        $this->assertDatabaseMissing('chat_reads', ['channel_id' => $channel->id, 'user_id' => $member->id]);

        // Alone in the channel: leaving closes it.
        $this->actingAsUser($owner)->postJson("/api/chat/channels/{$channel->id}/leave")->assertNoContent();
        $this->assertDatabaseMissing('chat_channels', ['id' => $channel->id]);
    }
}
