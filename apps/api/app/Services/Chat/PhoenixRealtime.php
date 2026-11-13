<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Supabase Realtime (Phoenix) server, for the chat: the changes of the
 * messages are sent ONCE to the room of their channel (`chat:{channel id}`),
 * whatever its number of members, instead of once per subscriber over the
 * Pusher path. Joining a room is decided by the server itself, from a row
 * policy on realtime.messages (migration add_chat_rooms_policy): only the
 * members of the channel.
 *
 * Off unless config chat.phoenix.enabled; nothing else changes then.
 */
class PhoenixRealtime
{
    public const EVENT = 'postgres_changes';

    public function enabled(): bool
    {
        return (bool) config('chat.phoenix.enabled') && $this->secret() !== '' && (string) config('chat.phoenix.url') !== '';
    }

    public static function topic(string $channelId): string
    {
        return 'chat:'.$channelId;
    }

    /**
     * Short-lived token a signed-in account presents to the server: the
     * role `authenticated` and its id, which the row policy reads.
     *
     * @return array{token: string, expires_in: int}
     */
    public function tokenFor(User $user): array
    {
        $ttl = max(60, (int) config('chat.phoenix.token_ttl', 600));

        return ['token' => $this->sign(['role' => 'authenticated', 'sub' => (string) $user->getKey()], $ttl), 'expires_in' => $ttl];
    }

    /**
     * Sends a change to the room of its channel. A failure is logged and
     * never interrupts the caller (the listener, the other consumers).
     *
     * @param  array<string, mixed>  $payload
     */
    public function broadcast(string $channelId, array $payload): bool
    {
        try {
            $request = Http::timeout((int) config('chat.phoenix.timeout', 3))
                ->withToken($this->sign(['role' => 'service_role'], 60))
                ->acceptJson();

            // The server picks its tenant from the first label of the host.
            if (($host = (string) config('chat.phoenix.host')) !== '') {
                $request = $request->withHeaders(['Host' => $host]);
            }

            $response = $request->post(rtrim((string) config('chat.phoenix.url'), '/').'/api/broadcast', [
                'messages' => [[
                    'topic' => self::topic($channelId),
                    'event' => self::EVENT,
                    'payload' => $payload,
                    'private' => true,
                ]],
            ]);

            if ($response->failed()) {
                Log::warning('chat: the realtime server refused a broadcast', ['status' => $response->status()]);
            }

            return $response->successful();
        } catch (Throwable $exception) {
            Log::warning('chat: the realtime server could not be reached', ['error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * HS256 token with the secret shared with the server (API_JWT_SECRET).
     *
     * @param  array<string, mixed>  $claims
     */
    public function sign(array $claims, int $ttl): string
    {
        $now = now()->getTimestamp();
        $segments = [
            $this->encode(['alg' => 'HS256', 'typ' => 'JWT']),
            $this->encode($claims + ['iss' => 'supabase-laravel', 'iat' => $now, 'exp' => $now + $ttl]),
        ];
        $signature = hash_hmac('sha256', implode('.', $segments), $this->secret(), true);

        return implode('.', $segments).'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function encode(array $data): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($data, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }

    private function secret(): string
    {
        return (string) config('chat.phoenix.jwt_secret');
    }
}
