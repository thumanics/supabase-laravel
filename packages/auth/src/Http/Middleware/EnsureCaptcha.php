<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use SupabaseLaravel\Auth\Exceptions\CaptchaUnavailable;
use SupabaseLaravel\Auth\Services\Captcha\CaptchaManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `auth.captcha`, on the public forms (sign-in with a password,
 * sign-up, forgot password, magic link, code by text message, resend of the
 * verification e-mail). Does nothing while an administrator keeps the
 * CAPTCHA off. Otherwise the token comes from the `X-Captcha-Token` header
 * or the `captcha_token` field:
 *   - none: 422 `captcha_required`;
 *   - wrong, expired or already used: 422 `captcha_invalid`;
 *   - the provider cannot answer: 503 `captcha_unavailable` (the request
 *     goes through only when `supabase-auth.captcha.fail_open` is on).
 *
 * The parameter `password-grant` limits it to the password grant of
 * /auth/v1/token: the refresh of a session is never asked for a CAPTCHA.
 */
class EnsureCaptcha
{
    public const HEADER = 'X-Captcha-Token';

    public const FIELD = 'captcha_token';

    public function __construct(private readonly CaptchaManager $captcha) {}

    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        if (! $this->captcha->enabled()) {
            return $next($request);
        }

        if (in_array('password-grant', $options, true) && $this->grant($request) !== 'password') {
            return $next($request);
        }

        $token = $request->header(self::HEADER);
        if (! is_string($token) || trim($token) === '') {
            $token = $request->input(self::FIELD);
        }
        // Where supabase-js puts it: `gotrue_meta_security: { captcha_token }`.
        if (! is_string($token) || trim($token) === '') {
            $token = $request->input('gotrue_meta_security.'.self::FIELD);
        }
        if (! is_string($token) || trim($token) === '') {
            return $this->refuse($request, 'captcha_required', 422);
        }

        try {
            if ($this->captcha->verifier()->verify(trim($token), $request->ip())) {
                return $next($request);
            }
        } catch (CaptchaUnavailable $e) {
            Log::warning('CAPTCHA provider unavailable: '.$e->getMessage());

            return $this->captcha->failOpen() ? $next($request) : $this->refuse($request, 'captcha_unavailable', 503);
        }

        return $this->refuse($request, 'captcha_invalid', 422);
    }

    private function grant(Request $request): string
    {
        return (string) ($request->query('grant_type') ?: $request->input('grant_type', 'password'));
    }

    private function refuse(Request $request, string $code, int $status): Response
    {
        return response()->json(['message' => $this->message($request, $code), 'code' => $code], $status);
    }

    /**
     * The message in the language of the request (fr / en / pt API lang
     * files, `auth.captcha_*`), in English when the application has none.
     */
    private function message(Request $request, string $code): string
    {
        $fallback = [
            'captcha_required' => 'Please complete the verification.',
            'captcha_invalid' => 'The verification failed or expired. Please try again.',
            'captcha_unavailable' => 'The verification service is unavailable. Please try again later.',
        ][$code];

        $locale = strtolower(substr((string) $request->header('Accept-Language', ''), 0, 2));
        $locale = in_array($locale, ['fr', 'en', 'pt'], true) ? $locale : app()->getLocale();
        $key = 'auth.'.$code;

        return Lang::has($key, $locale) ? (string) Lang::get($key, [], $locale) : $fallback;
    }
}
