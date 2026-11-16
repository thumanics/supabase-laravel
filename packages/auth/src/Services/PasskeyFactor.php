<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Auth\Contracts\WebAuthnFactor;
use SupabaseLaravel\Auth\Events\FactorEnrolled;
use SupabaseLaravel\Auth\Models\MfaFactor;

/**
 * The `webauthn` second factor: the passkeys of the account, the very ones
 * it signs in with (auth_webauthn_credentials). An account has one such
 * factor, satisfied by any of its passkeys.
 *
 * - enrolling registers a first passkey, or, when the account already has
 *   some, asks for one of them: either way the factor is only `verified`
 *   once an authenticator answered (POST /auth/v1/factors/{id}/verify);
 * - a challenge asks for one of the passkeys of the account.
 *
 * More passkeys are added through POST /auth/v1/passkeys.
 */
class PasskeyFactor implements WebAuthnFactor
{
    public function __construct(
        private readonly PasskeyService $passkeys,
        private readonly AuditLogger $audit,
        private readonly SessionManager $sessions,
    ) {}

    /**
     * Registering a passkey through the factor routes creates a credential
     * that also signs in on its own, exactly like POST /passkeys: it needs
     * the same recent proof of identity (`auth.reauth` there). Otherwise a
     * session left open, or hijacked, could give itself a lasting way in.
     */
    private function requireRecentAuthentication(): void
    {
        $window = (int) config('supabase-auth.reauth.window_minutes', 5);
        $session = $this->sessions->current(request());

        if ($session === null || ! $session->lastAuthenticatedAt()->gt(now()->subMinutes($window))) {
            abort(response()->json([
                'message' => __('auth.unauthorized'),
                'reauthentication_required' => true,
                'window_minutes' => $window,
            ], 403));
        }
    }

    public function enroll(Authenticatable $user, ?string $friendlyName = null): array
    {
        $factor = MfaFactor::query()->firstOrCreate(
            ['user_id' => $user->getAuthIdentifier(), 'type' => MfaFactor::TYPE_WEBAUTHN],
            ['status' => MfaFactor::STATUS_UNVERIFIED, 'friendly_name' => $friendlyName],
        );

        if ($factor->wasRecentlyCreated) {
            FactorEnrolled::dispatch($factor);
            $this->audit->log(AuditLogger::MFA_ENROLLED, $user, null, ['factor_id' => $factor->id, 'type' => $factor->type]);
        }

        $ceremony = null;

        if (! $factor->isVerified()) {
            if ($this->passkeys->credentialsOf($user)->isEmpty()) {
                $this->requireRecentAuthentication();
                $ceremony = ['type' => 'create', 'options' => $this->passkeys->registrationOptions($user, PasskeyService::SCOPE_MFA, $friendlyName)];
            } else {
                $ceremony = ['type' => 'get', 'options' => $this->passkeys->assertionOptions($user, PasskeyService::SCOPE_MFA)];
            }
        }

        return $factor->toPublic() + ['webauthn' => $ceremony];
    }

    public function challenge(Authenticatable $user): array
    {
        return $this->passkeys->assertionOptions($user, PasskeyService::SCOPE_MFA);
    }

    public function verify(Authenticatable $user, array $response): bool
    {
        $answer = $response['response'] ?? null;

        // Only an assertion carries a signature of its own.
        if (is_array($answer) && array_key_exists('signature', $answer)) {
            return $this->passkeys->assert($user, $response, PasskeyService::SCOPE_MFA) !== null;
        }

        $this->requireRecentAuthentication();
        $credential = $this->passkeys->register($user, $response, PasskeyService::SCOPE_MFA);

        if ($credential === null) {
            return false;
        }

        $this->audit->log(AuditLogger::PASSKEY_REGISTERED, $user, null, ['passkey_id' => $credential->id, 'via' => 'factor']);

        return true;
    }
}
