<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Shared fixtures of the chat tests. Rows are prepared as the connection
 * role (owner of the tables, not subject to RLS); the requests then run
 * under the `rls` middleware, as the acting account.
 */
abstract class ChatTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeUser(array $attributes = [], string $role = 'user'): User
    {
        $user = User::factory()->create($attributes + ['otp_enabled' => false]);
        $user->assignRole($role);

        return $user;
    }

    protected function actingAsUser(User $user): static
    {
        // A new request: nothing memoised for the previous account survives.
        $this->app->forgetScopedInstances();
        Sanctum::actingAs($user);

        return $this;
    }

    /**
     * A channel owned by $owner (membership created by the trigger), with
     * the other accounts as plain members.
     */
    protected function makeChannel(User $owner, string $type = Channel::TYPE_PUBLIC, User ...$members): Channel
    {
        $channel = Channel::factory()->ownedBy($owner)->create(['type' => $type]);

        foreach ($members as $member) {
            $this->addMember($channel, $member);
        }

        return $channel;
    }

    protected function addMember(Channel $channel, User $user, string $role = Member::ROLE_MEMBER): Member
    {
        return Member::query()->create(['channel_id' => $channel->id, 'user_id' => $user->id, 'role' => $role]);
    }

    protected function say(Channel $channel, User $author, string $body = 'hello', ?string $parentId = null): Message
    {
        return Message::query()->create([
            'channel_id' => $channel->id,
            'user_id' => $author->id,
            'parent_id' => $parentId,
            'body' => $body,
        ])->refresh();
    }
}
