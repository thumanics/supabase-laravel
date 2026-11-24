<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Platform\ProjectApiKey;
use App\Platform\ProjectApiKeys;
use App\Projects\ProjectContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * API keys of the projects (registry mode), after ResolveProject and
 * HandleCors: a request that presents a project key (`apikey` header, or
 * `Authorization: Bearer sl_pk_…` / `sl_sk_…`) is only served when the key is
 * a live key of the project of the host. The key of another project, a
 * revoked or an expired one is a 401, whatever else the request carries.
 *
 * A key is not required unless `projects.api_keys.required`; it identifies
 * the client, it is not a user. Single mode: does nothing, reads nothing.
 */
class VerifyProjectApiKey
{
    /** The verified key of the request (an App\Models\Platform\ProjectApiKey). */
    public const ATTRIBUTE = 'project.api_key';

    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectApiKeys $keys,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->context->isRegistry()
            || $this->context->depth() === 0
            || $request->attributes->get(ResolveProject::CONSOLE) === true) {
            return $next($request);
        }

        $presented = $this->presented($request);

        if ($presented === null) {
            return config('projects.api_keys.required') === true && ! $request->isMethod('OPTIONS')
                ? $this->refuse('api_key_required')
                : $next($request);
        }

        $key = $this->keys->verify($presented, $this->context->current());

        if ($key === null) {
            // Only failures count against an address, as for the platform keys.
            $failures = 'project-api-key-failures|'.$request->ip();

            if (RateLimiter::tooManyAttempts($failures, max(1, (int) config('projects.api_failure_limit', 30)))) {
                return response()->json(['message' => __('projects.invalid_api_key'), 'code' => 'too_many_attempts'], 429, [
                    'Retry-After' => (string) RateLimiter::availableIn($failures),
                ]);
            }

            RateLimiter::hit($failures, 60);

            return $this->refuse('invalid_api_key');
        }

        // At most one write per minute and key.
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set(self::ATTRIBUTE, $key);

        return $next($request);
    }

    public static function keyOf(Request $request): ?ProjectApiKey
    {
        $key = $request->attributes->get(self::ATTRIBUTE);

        return $key instanceof ProjectApiKey ? $key : null;
    }

    /**
     * The project key of the request. A value that does not claim to be one
     * (the `apikey` of an older client) is ignored, not refused.
     */
    private function presented(Request $request): ?string
    {
        foreach ([$request->headers->get('apikey'), $request->bearerToken()] as $value) {
            if (ProjectApiKeys::claimsToBeKey($value)) {
                return $value;
            }
        }

        return null;
    }

    private function refuse(string $code): Response
    {
        return response()->json(['message' => __('projects.'.$code), 'code' => $code], 401);
    }
}
