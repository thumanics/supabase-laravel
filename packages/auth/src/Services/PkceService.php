<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Exceptions\PkceException;
use SupabaseLaravel\Auth\Models\FlowState;

/**
 * The PKCE flow of GoTrue (RFC 7636), for the clients created with
 * `flowType: 'pkce'`:
 *   1. the request that starts a sign-in (sign-up, magic link, recovery,
 *      OAuth, SSO) carries `code_challenge` and `code_challenge_method`
 *      (`s256` or `plain`): a flow state is stored;
 *   2. once the person proved who they are (link followed, provider
 *      answered), the browser is sent back with `?code=<auth_code>` instead
 *      of tokens in the fragment;
 *   3. the client trades the code and its `code_verifier` for the session
 *      (POST /auth/v1/token?grant_type=pkce). The code works once, for
 *      `pkce.auth_code_ttl_seconds`, and only with the verifier.
 *
 * A flow waiting for its code is found by its account and its
 * authentication method, as GoTrue does (FindFlowStateByUserID): a request
 * of the same kind without a challenge forgets it.
 */
class PkceService
{
    public const MIN_CHALLENGE_LENGTH = 43;

    public const MAX_CHALLENGE_LENGTH = 128;

    public const PARAMS_REQUIRED = 'PKCE flow requires code_challenge_method and code_challenge';

    /** GoTrue verify `type` => authentication method of its flow. */
    private const VERIFY_TYPES = [
        'magiclink' => FlowState::MAGIC_LINK,
        'email' => FlowState::MAGIC_LINK,
        'signup' => FlowState::EMAIL_SIGNUP,
        'recovery' => FlowState::RECOVERY,
        'invite' => FlowState::INVITE,
    ];

    /**
     * Rules of the two PKCE keys, with the messages of GoTrue
     * (validatePKCEParams): both or neither, a challenge of 43 to 128
     * characters of the RFC 7636 alphabet, `s256` or `plain` in any case.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'code_challenge' => ['sometimes', 'nullable', 'string', self::challengeRule()],
            'code_challenge_method' => ['sometimes', 'nullable', 'string', self::methodRule()],
        ];
    }

    /**
     * The challenge of the request (body or query string), already
     * validated by rules(); null without one (implicit flow).
     *
     * @return array{challenge: string, method: string}|null
     */
    public function challenge(Request $request): ?array
    {
        $challenge = $request->input('code_challenge', $request->query('code_challenge'));
        $method = $request->input('code_challenge_method', $request->query('code_challenge_method'));

        if (! is_string($challenge) || $challenge === '' || ! is_string($method) || $method === '') {
            return null;
        }

        return ['challenge' => $challenge, 'method' => Str::lower($method)];
    }

    /**
     * Lifetime of the flow of a password recovery: that of the reset link
     * the application mails (`pkce.recovery_ttl_seconds`, which the
     * application sets), or the broker's `auth.passwords.users.expire`.
     */
    public static function recoveryTtlSeconds(): int
    {
        $seconds = config('supabase-auth.pkce.recovery_ttl_seconds');

        if (is_numeric($seconds) && (int) $seconds > 0) {
            return (int) $seconds;
        }

        return (int) config('auth.passwords.users.expire', 60) * 60;
    }

    /**
     * Stores a new flow. With an account, the flows of the same kind still
     * waiting for their code are dropped: the last request wins.
     *
     * @param  array{challenge: string, method: string}  $challenge
     */
    public function begin(?Authenticatable $user, string $authenticationMethod, string $providerType, array $challenge, int $ttlSeconds): FlowState
    {
        if ($user !== null) {
            $this->forget($user, $authenticationMethod);
        }

        return FlowState::query()->create([
            'user_id' => $user?->getAuthIdentifier(),
            'code_challenge' => $challenge['challenge'],
            'code_challenge_method' => $challenge['method'],
            'provider_type' => mb_substr($providerType, 0, 64),
            'authentication_method' => $authenticationMethod,
            'expires_at' => now()->addSeconds(max(60, $ttlSeconds)),
        ]);
    }

    /**
     * Drops the flows of this kind still waiting for their code (a request
     * without a challenge: its link must not end with a code).
     */
    public function forget(Authenticatable $user, string $authenticationMethod): void
    {
        FlowState::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('authentication_method', $authenticationMethod)
            ->whereNull('auth_code_hash')
            ->delete();
    }

    /**
     * The flow of this account and kind still waiting for its code, if any.
     */
    public function pending(Authenticatable $user, string $authenticationMethod): ?FlowState
    {
        $flow = FlowState::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('authentication_method', $authenticationMethod)
            ->whereNull('auth_code_hash')
            ->latest('created_at')
            ->first();

        return $flow !== null && ! $flow->isExpired() ? $flow : null;
    }

    public function find(?string $id): ?FlowState
    {
        if ($id === null || ! Str::isUuid($id)) {
            return null;
        }

        $flow = FlowState::query()->whereKey($id)->whereNull('auth_code_hash')->first();

        return $flow !== null && ! $flow->isExpired() ? $flow : null;
    }

    /**
     * The person proved who they are: the flow gets its single-use code
     * (kept by its hash) and the account it opens. Null when the flow was
     * given a code already (two callbacks at once).
     */
    public function issueAuthCode(FlowState $flow, Authenticatable $user): ?string
    {
        $code = (string) Str::uuid();

        $issued = FlowState::query()
            ->whereKey($flow->getKey())
            ->whereNull('auth_code_hash')
            ->update([
                'user_id' => $user->getAuthIdentifier(),
                'auth_code_hash' => hash('sha256', $code),
                'auth_code_issued_at' => now(),
                'expires_at' => now()->addSeconds(max(30, (int) config('supabase-auth.pkce.auth_code_ttl_seconds', 300))),
            ]);

        return $issued === 1 ? $code : null;
    }

    /**
     * POST /auth/v1/token?grant_type=pkce: the flow of the code, spent, when
     * the verifier matches its challenge.
     *
     * @throws PkceException
     */
    public function exchange(string $authCode, string $verifier): FlowState
    {
        $hash = hash('sha256', $authCode);
        $flow = FlowState::query()->where('auth_code_hash', $hash)->first();

        if ($flow === null || $flow->user_id === null) {
            throw PkceException::notFound();
        }

        if ($flow->isExpired()) {
            throw PkceException::expired();
        }

        if (! self::verifies($flow->code_challenge, $flow->code_challenge_method, $verifier)) {
            throw PkceException::badVerifier();
        }

        // Atomic: of two exchanges of the same code, one gets the session.
        if (FlowState::query()->whereKey($flow->getKey())->where('auth_code_hash', $hash)->delete() !== 1) {
            throw PkceException::notFound();
        }

        return $flow;
    }

    public static function verifies(string $challenge, string $method, string $verifier): bool
    {
        $expected = match (Str::lower($method)) {
            FlowState::METHOD_S256 => KeyManager::base64url(hash('sha256', $verifier, true)),
            FlowState::METHOD_PLAIN => $verifier,
            default => null,
        };

        return $expected !== null && hash_equals($challenge, $expected);
    }

    /**
     * The authentication method of the flow a `type` of /verify ends, null
     * for a type that opens no session through a flow.
     */
    public static function methodForVerifyType(string $type): ?string
    {
        return self::VERIFY_TYPES[$type] ?? null;
    }

    /**
     * How the session opened by the exchange is reported (`amr`), the same
     * as the other ways to finish that sign-in.
     */
    public static function sessionMethod(FlowState $flow): string
    {
        return match ($flow->authentication_method) {
            FlowState::MAGIC_LINK, FlowState::EMAIL_SIGNUP => 'otp',
            default => $flow->authentication_method,
        };
    }

    private static function challengeRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $method = request()->input('code_challenge_method', request()->query('code_challenge_method'));

            if (! is_string($method) || $method === '') {
                $fail(self::PARAMS_REQUIRED);

                return;
            }

            $length = strlen((string) $value);

            if ($length < self::MIN_CHALLENGE_LENGTH || $length > self::MAX_CHALLENGE_LENGTH) {
                $fail('code challenge has to be between '.self::MIN_CHALLENGE_LENGTH.' and '.self::MAX_CHALLENGE_LENGTH.' characters');

                return;
            }

            if (preg_match('/^[a-zA-Z0-9._~-]+$/', (string) $value) !== 1) {
                $fail('code challenge can only contain alphanumeric characters, hyphens, periods, underscores and tildes');
            }
        };
    }

    private static function methodRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $challenge = request()->input('code_challenge', request()->query('code_challenge'));

            if (! is_string($challenge) || $challenge === '') {
                $fail(self::PARAMS_REQUIRED);

                return;
            }

            if (! in_array(Str::lower((string) $value), [FlowState::METHOD_S256, FlowState::METHOD_PLAIN], true)) {
                $fail('unsupported code_challenge method "'.$value.'"');
            }
        };
    }
}
