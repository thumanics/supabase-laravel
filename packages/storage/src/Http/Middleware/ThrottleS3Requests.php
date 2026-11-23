<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use SupabaseLaravel\Storage\S3\S3Exception;
use SupabaseLaravel\Storage\S3\Xml;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rate limit of the S3 endpoint, in place of the `api` limiter (whose guest
 * budget is shared with every anonymous page of one address).
 *
 * - A request signed with an access key counts on the budget of that key
 *   AND the client address (`s3.rate_limit.per_minute`).
 * - A request that is not signed counts on a lower budget per address
 *   (`s3.rate_limit.unsigned_per_minute`).
 * - A key id only earns its own budget once a signature made with it was
 *   verified (the controller says so with the ATTRIBUTE): until then, and
 *   whenever the signature fails, the request counts on the low budget of
 *   the address. Naming a new key id in each request buys nothing.
 *
 * Over the budget: the S3 XML error `SlowDown`, HTTP 503, which S3 clients
 * retry with a back-off.
 */
class ThrottleS3Requests
{
    /** Set by the controller to the access key id once the signature is verified. */
    public const ATTRIBUTE = 'supabase-storage.s3.access_key_id';

    private const DECAY = 60;

    private const VERIFIED_TTL = 600;

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly Cache $cache,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ip = (string) $request->ip();
        $keyId = self::accessKeyId($request);
        $addressBucket = 's3|address|'.$ip;
        $addressBudget = max(1, (int) config('supabase-storage.s3.rate_limit.unsigned_per_minute', 60));
        $keyBucket = $keyId === null ? null : 's3|key|'.sha1($keyId).'|'.$ip;
        $keyBudget = max(1, (int) config('supabase-storage.s3.rate_limit.per_minute', 1200));
        // Earned by THIS address with a verified signature of THIS key: a key
        // id is not a secret, so another address naming it gets nothing, and
        // a refused signature takes the flag back.
        $verifiedFlag = $keyId === null ? null : 's3|verified|'.sha1($keyId.'|'.$ip);

        if ($keyBucket !== null && $this->limiter->tooManyAttempts($keyBucket, $keyBudget)) {
            return $this->slowDown($request, $this->limiter->availableIn($keyBucket));
        }

        if (($verifiedFlag === null || ! $this->cache->has($verifiedFlag)) && $this->limiter->tooManyAttempts($addressBucket, $addressBudget)) {
            return $this->slowDown($request, $this->limiter->availableIn($addressBucket));
        }

        if ($keyBucket !== null) {
            $this->limiter->hit($keyBucket, self::DECAY);
        }

        $response = $next($request);

        if ($verifiedFlag !== null && $request->attributes->get(self::ATTRIBUTE) === $keyId) {
            $this->cache->put($verifiedFlag, true, self::VERIFIED_TTL);
        } else {
            // Not signed, or signed with a key or a signature that was refused.
            if ($verifiedFlag !== null) {
                $this->cache->forget($verifiedFlag);
            }
            $this->limiter->hit($addressBucket, self::DECAY);
        }

        return $response;
    }

    /**
     * The access key id the request claims, read as the verifier reads it:
     * the Authorization header, else the `X-Amz-Credential` of a presigned
     * URL. Null when there is none or when it cannot be an access key id.
     */
    public static function accessKeyId(Request $request): ?string
    {
        $authorization = (string) $request->headers->get('Authorization', '');
        $credential = null;

        if (str_starts_with($authorization, 'AWS4-HMAC-SHA256')) {
            if (preg_match('/(?:^AWS4-HMAC-SHA256|,)\s*Credential=([^,\s]*)/', $authorization, $matches) === 1) {
                $credential = $matches[1];
            }
        } else {
            $uri = $request->server('REQUEST_URI');
            $rawQuery = explode('?', is_string($uri) && $uri !== '' ? $uri : $request->getRequestUri(), 2)[1] ?? '';

            foreach (explode('&', $rawQuery) as $part) {
                [$name, $value] = array_pad(explode('=', $part, 2), 2, '');

                if (rawurldecode(str_replace('+', ' ', $name)) === 'X-Amz-Credential') {
                    $credential = rawurldecode(str_replace('+', ' ', $value));

                    break;
                }
            }
        }

        if ($credential === null) {
            return null;
        }

        $keyId = explode('/', $credential, 2)[0];

        return preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $keyId) === 1 ? $keyId : null;
    }

    private function slowDown(Request $request, int $retryAfter): Response
    {
        $requestId = strtoupper(bin2hex(random_bytes(8)));
        $response = Xml::error(new S3Exception('SlowDown', 'Please reduce your request rate.', 503), '/', $requestId);
        $response->headers->set('Retry-After', (string) max(1, $retryAfter));

        if ($request->getRealMethod() === 'HEAD') {
            $response->setContent('');
        }

        return $response;
    }
}
