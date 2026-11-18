<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Says WHY a synchronisation endpoint refused the caller, in a way a device
 * can act on without parsing sentences (step 6).
 *
 * It sits OUTSIDE `rest.errors`, so it sees the final Data API error body
 * `{code, details, hint, message}` and adds one key, `reason`, plus the
 * `X-Sync-Refusal` header:
 *
 *  - `blocked`    403, the account was blocked by an administrator;
 *  - `banned`     403, a temporary ban is running (`banned_until` is copied);
 *  - `signed_out` 401, the credential is not accepted any more (session revoked or
 *                 expired, signed out elsewhere, account deleted);
 *  - `forbidden`  403 `42501`, signed in but not allowed (a table whose permission
 *                 was taken away, for a pull).
 *
 * A 403 that asks for a second factor (`otp_required`, `aal_required`) gets no
 * reason: the person is not refused, they have a step to take. Nothing else about
 * the answer changes, and nothing was applied or recorded by the request that
 * got it: the gates run before the endpoint.
 */
class RefusalReason
{
    public const HEADER = 'X-Sync-Refusal';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();

        if (($status !== 401 && $status !== 403) || ! $response instanceof JsonResponse) {
            return $response;
        }

        $payload = json_decode((string) $response->getContent(), true);
        if (! is_array($payload)) {
            return $response;
        }

        $extra = [];
        if (is_string($payload['details'] ?? null)) {
            $decoded = json_decode($payload['details'], true);
            $extra = is_array($decoded) ? $decoded : [];
        }

        $reason = $this->reason($status, $payload, $extra);
        if ($reason === null) {
            return $response;
        }

        $payload['reason'] = $reason;
        if ($reason === 'banned' && is_string($extra['banned_until'] ?? null)) {
            $payload['banned_until'] = $extra['banned_until'];
        }

        $response->setJson((string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        $response->headers->set(self::HEADER, $reason);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $extra  the decoded `details`
     */
    private function reason(int $status, array $payload, array $extra): ?string
    {
        if ($status === 401) {
            return 'signed_out';
        }

        return match (true) {
            ($extra['is_blocked'] ?? false) === true => 'blocked',
            ($extra['code'] ?? null) === 'user_banned' => 'banned',
            ($extra['otp_required'] ?? false) === true,
            ($extra['aal_required'] ?? false) === true,
            ($extra['reauthentication_required'] ?? false) === true => null,
            ($payload['code'] ?? null) === '42501' => 'forbidden',
            default => null,
        };
    }
}
