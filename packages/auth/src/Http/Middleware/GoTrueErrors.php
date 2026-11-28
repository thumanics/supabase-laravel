<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware of /auth/v1: every JSON error also carries the fields
 * the GoTrue clients read, next to the `message` and `code` of this project
 * (which stay as they are for its own front end):
 *   - `error_code`: the GoTrue code (supabase-js `AuthApiError.code`);
 *   - `msg`, `error_description`: the message;
 *   - `error`: the OAuth style code.
 *
 * `code` keeps the value of this project (`invalid_grant`...): supabase-js
 * only reads it from an answer carrying `X-Supabase-Api-Version`, a header
 * this API never sends, and reads `error_code` otherwise.
 */
class GoTrueErrors
{
    /** Code of this project => GoTrue error code. */
    public const CODES = [
        'invalid_grant' => 'invalid_credentials',
        'invalid_credentials' => 'invalid_credentials',
        'email_not_verified' => 'email_not_confirmed',
        'user_blocked' => 'user_banned',
        'user_banned' => 'user_banned',
        'invalid_token' => 'otp_expired',
        'signup_disabled' => 'signup_disabled',
        'captcha_required' => 'captcha_failed',
        'captcha_invalid' => 'captcha_failed',
        'already_registered' => 'user_already_exists',
        'invalid_code' => 'mfa_verification_failed',
        'challenge_expired' => 'mfa_challenge_expired',
        'reauth_required' => 'reauthentication_needed',
        'no_session' => 'session_not_found',
        'disabled' => 'otp_disabled',
        'sms_failed' => 'sms_send_failed',
        'invalid_phone' => 'validation_failed',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $response instanceof JsonResponse || $response->getStatusCode() < 400) {
            return $response;
        }

        $data = $response->getData(true);

        if (! is_array($data) || array_is_list($data) && $data !== []) {
            return $response;
        }

        $status = $response->getStatusCode();
        $code = $this->errorCode($request, $data, $status);
        $message = is_string($data['message'] ?? null) ? $data['message'] : (string) (Response::$statusTexts[$status] ?? 'Error');

        if ($code !== null) {
            $data['error_code'] ??= $code;
        }
        $data['msg'] ??= $message;
        $data['error_description'] ??= $message;
        if (! isset($data['error'])) {
            $legacy = $data['code'] ?? null;
            $data['error'] = is_string($legacy) && $legacy !== '' ? $legacy : ($data['error_code'] ?? 'error');
        }
        if (($data['error_code'] ?? null) === 'weak_password' && ! isset($data['weak_password'])) {
            $data['weak_password'] = ['reasons' => $this->weakPasswordReasons($request)];
        }

        return $response->setData($data);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function errorCode(Request $request, array $data, int $status): ?string
    {
        if (is_string($data['error_code'] ?? null)) {
            return $data['error_code'];
        }

        foreach (['code', 'error'] as $field) {
            $own = $data[$field] ?? null;
            if (is_string($own) && $own !== '') {
                return self::CODES[$own] ?? $own;
            }
        }

        if (! empty($data['reauthentication_required'])) {
            return 'reauthentication_needed';
        }
        if (isset($data['aal_required'])) {
            return 'insufficient_aal';
        }

        return match (true) {
            $status === 429 => 'over_request_rate_limit',
            $status === 422 && is_array($data['errors'] ?? null) => $this->validationCode($request, $data['errors']),
            $status === 401 && ! empty($data['session_expired']) => 'session_not_found',
            $status === 401 => $request->bearerToken() === null ? 'no_authorization' : 'bad_jwt',
            $status === 403 && $request->routeIs('supabase-auth.admin.*') => 'not_admin',
            $status === 404 => 'not_found',
            $status >= 500 => 'unexpected_failure',
            default => null,
        };
    }

    /**
     * A refused NEW password is `weak_password` for GoTrue (sign-up, update
     * of the user); every other refused field is `validation_failed`.
     *
     * @param  array<array-key, mixed>  $errors
     */
    private function validationCode(Request $request, array $errors): string
    {
        $password = $request->input('password');

        if (array_keys($errors) === ['password'] && is_string($password) && $password !== ''
            && $request->routeIs('supabase-auth.signup', 'supabase-auth.user.update')) {
            return 'weak_password';
        }

        return 'validation_failed';
    }

    /**
     * @return list<string>
     */
    private function weakPasswordReasons(Request $request): array
    {
        $minimum = (int) config('supabase-auth.settings.password_min_length', 12);

        return mb_strlen((string) $request->input('password')) < $minimum ? ['length'] : ['characters'];
    }
}
