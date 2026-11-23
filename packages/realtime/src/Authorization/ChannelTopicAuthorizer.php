<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Authorization;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Http\Request;
use ReflectionMethod;
use ReflectionProperty;
use SupabaseLaravel\Realtime\Contracts\TopicAuthorizer;
use Throwable;

/**
 * Default rule of the replay: the channel callbacks of the application
 * (routes/channels.php), on the default broadcaster, exactly what decides
 * a join (/broadcasting/auth, the Phoenix grant).
 *
 * Closed by default: no signed-in active account, a broadcaster that keeps
 * no channel rule, no callback matching the name, a callback that returns
 * false or throws - all refuse. The broadcaster's own auth() is NOT used:
 * a null / log broadcaster answers nothing, whatever the callback said.
 */
class ChannelTopicAuthorizer implements TopicAuthorizer
{
    public function __construct(private readonly Factory $broadcast) {}

    public function allows(Request $request, string $channel): bool
    {
        $user = $request->user();

        if ($user === null || ! AccountState::isActive($user)) {
            return false;
        }

        $name = preg_replace('/^(private-encrypted-|private-|presence-)/', '', $channel, 1, $guarded);

        if (! is_string($name) || $name === '' || $guarded !== 1) {
            return false;
        }

        $broadcaster = $this->broadcast->connection();

        if (! $broadcaster instanceof Broadcaster) {
            return false;
        }

        try {
            return $this->callbackGrants($broadcaster, $request, $name);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The loop of Broadcaster::verifyUserCanAccessChannel(), without its
     * last step (the answer signed for a socket, which a null or log
     * broadcaster leaves empty): the first matching callback decides, a
     * truthy result grants.
     */
    private function callbackGrants(Broadcaster $broadcaster, Request $request, string $name): bool
    {
        $call = static fn (string $method, mixed ...$arguments): mixed => (new ReflectionMethod($broadcaster, $method))->invoke($broadcaster, ...$arguments);

        /** @var array<string, mixed> $channels */
        $channels = (new ReflectionProperty(Broadcaster::class, 'channels'))->getValue($broadcaster);

        foreach ($channels as $pattern => $callback) {
            if (! $call('channelNameMatchesPattern', $name, $pattern)) {
                continue;
            }

            /** @var array<int, mixed> $parameters */
            $parameters = $call('extractAuthParameters', $pattern, $name, $callback);
            /** @var callable $handler */
            $handler = $call('normalizeChannelHandlerToCallable', $callback);
            $result = $handler($call('retrieveUser', $request, $name), ...$parameters);

            return $result !== false && $result !== null && (bool) $result;
        }

        return false;
    }
}
