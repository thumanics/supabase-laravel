<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;
use Tests\TestCase;

/**
 * BROADCAST_CONNECTION=phoenix: what the application broadcasts goes to the
 * Supabase Realtime (Phoenix) server, and an account is given a token that
 * lists the channels the usual channel callbacks let it join.
 */
class PhoenixBroadcasterTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a-shared-secret-of-at-least-32-characters';

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../bootstrap/app.php';

        // Before routes/channels.php registers its callbacks on the driver.
        $app->booting(function () use ($app): void {
            $app['config']->set([
                'broadcasting.default' => 'phoenix',
                'chat.phoenix.enabled' => true,
                'chat.phoenix.url' => 'http://phoenix.test:4000',
                'chat.phoenix.host' => 'realtime-dev.test',
                'chat.phoenix.ws_url' => 'ws://realtime-dev.test:4000/socket',
                'chat.phoenix.jwt_secret' => self::SECRET,
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    public function test_a_broadcast_goes_to_the_topic_named_after_its_channel(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 202)]);

        Broadcast::connection()->broadcast(['private-user.7', 'news'], 'App\\Events\\Something', ['value' => 1, 'socket' => 'abc']);

        Http::assertSent(function (Request $request): bool {
            $messages = $request->data()['messages'];

            return $request->url() === 'http://phoenix.test:4000/api/broadcast'
                && $request->hasHeader('Host', 'realtime-dev.test')
                && $messages[0] === ['topic' => 'private-user.7', 'event' => 'App\\Events\\Something', 'payload' => ['value' => 1, '__socket' => 'abc'], 'private' => true]
                && $messages[1]['topic'] === 'news' && $messages[1]['private'] === false;
        });
    }

    public function test_the_token_lists_only_the_channels_the_account_may_join(): void
    {
        $user = $this->signIn('user');

        $data = $this->postJson('/api/broadcasting/phoenix', ['channels' => [
            "private-user.{$user->id}",
            'private-user.999999',
            "private-App.Models.User.{$user->id}",
            'presence-presence-online-users',
            'a-public-channel',
        ]])->assertOk()->assertJsonPath('data.enabled', true)->json('data');

        $this->assertEqualsCanonicalizing(
            ["private-user.{$user->id}", "private-App.Models.User.{$user->id}", 'presence-presence-online-users'],
            $data['topics'],
        );
        $this->assertArrayHasKey('presence-presence-online-users', $data['presence']);

        [$header, $payload, $signature] = explode('.', (string) $data['token']);
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);

        $this->assertSame(rtrim(strtr(base64_encode(hash_hmac('sha256', "{$header}.{$payload}", self::SECRET, true)), '+/', '-_'), '='), $signature);
        $this->assertSame('authenticated', $claims['role']);
        $this->assertSame((string) $user->id, $claims['sub']);
        $this->assertEqualsCanonicalizing($data['topics'], $claims['topics']);
    }

    public function test_asking_for_a_row_level_table_records_the_account_as_its_subscriber(): void
    {
        $user = $this->signIn('user');
        $channels = ['private-realtime.chat_members', "private-realtime.user.{$user->id}"];

        // No socket id, as a Phoenix client asks: the account is recorded all
        // the same, or the listener would have nobody to send an invitation
        // to a channel to.
        $this->postJson('/api/broadcasting/phoenix', ['channels' => $channels])
            ->assertOk()
            ->assertJsonPath('data.topics', $channels);

        $this->assertSame([$user->id], app(SubscriptionStore::class)->subscribers('chat_members'));

        // Asked again with each new token: still one row for the account.
        $this->postJson('/api/broadcasting/phoenix', ['channels' => $channels])->assertOk();
        $this->assertDatabaseCount('realtime_subscriptions', 1);
        $this->assertDatabaseHas('realtime_subscriptions', ['user_id' => $user->id, 'table_name' => 'chat_members', 'socket_id' => "phoenix.{$user->id}"]);
    }

    public function test_a_guest_gets_no_token(): void
    {
        $this->postJson('/api/broadcasting/phoenix', ['channels' => ['private-user.1']])->assertUnauthorized();
    }

    private function signIn(string $role): User
    {
        Role::findOrCreate($role, 'api');
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
