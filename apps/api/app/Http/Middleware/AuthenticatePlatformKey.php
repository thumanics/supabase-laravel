<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Platform\PlatformApiKey;
use App\Platform\PlatformApiKeys;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Authorization: Bearer sl_plk_…` of the platform management API. Anything
 * else (a personal or OAuth token included) is a 401. The key is never logged.
 */
class AuthenticatePlatformKey
{
    public const ATTRIBUTE = 'platform_api_key';

    public function __construct(private readonly PlatformApiKeys $keys) {}

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        $key = PlatformApiKeys::looksLikeKey($bearer) ? $this->keys->find((string) $bearer) : null;

        // Only failures count against an address: a valid key is never locked
        // out by anonymous traffic coming through the same proxy.
        if ($key === null || $key->isRevoked() || $key->isExpired()) {
            $failures = 'platform-api-failures|'.$request->ip();
            if (RateLimiter::tooManyAttempts($failures, max(1, (int) config('projects.api_failure_limit', 30)))) {
                return response()->json(['error' => 'too_many_attempts', 'message' => 'Too many failed attempts.'], 429, [
                    'Retry-After' => (string) RateLimiter::availableIn($failures),
                ]);
            }
            RateLimiter::hit($failures, 60);

            return $this->unauthorized();
        }

        $perKey = 'platform-api-key|'.$key->getKey();
        if (RateLimiter::tooManyAttempts($perKey, max(1, (int) config('projects.api_rate_limit', 60)))) {
            return response()->json(['error' => 'too_many_requests', 'message' => 'Too many requests.'], 429, [
                'Retry-After' => (string) RateLimiter::availableIn($perKey),
            ]);
        }
        RateLimiter::hit($perKey, 60);

        // At most one write per minute and key.
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set(self::ATTRIBUTE, $key);

        return $next($request);
    }

    public static function keyOf(Request $request): ?PlatformApiKey
    {
        $key = $request->attributes->get(self::ATTRIBUTE);

        return $key instanceof PlatformApiKey ? $key : null;
    }

    private function unauthorized(): Response
    {
        return response()->json([
            'error' => 'unauthenticated',
            'message' => 'A valid platform API key is required.',
        ], 401, ['WWW-Authenticate' => 'Bearer']);
    }
}
