<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Contracts\EmailOtpSender;
use SupabaseLaravel\Auth\Contracts\WebAuthnFactor;
use SupabaseLaravel\Auth\Events\FactorEnrolled;
use SupabaseLaravel\Auth\Events\FactorsReset;
use SupabaseLaravel\Auth\Events\FactorUnenrolled;
use SupabaseLaravel\Auth\Events\FactorVerified;
use SupabaseLaravel\Auth\Events\MfaVerificationAttempt;
use SupabaseLaravel\Auth\Events\RecoveryCodeUsed;
use SupabaseLaravel\Auth\Exceptions\MfaException;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\MfaChallenge;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Models\RecoveryCode;
use SupabaseLaravel\Auth\Models\WebAuthnCredential;
use SupabaseLaravel\Auth\Support\ServiceRole;

/**
 * Enrollment, challenge and verification of the second factors (TOTP,
 * e-mail code, recovery codes). Verifying a factor elevates the session of
 * the request to aal2.
 */
class MfaService
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return Collection<int, MfaFactor>
     */
    public function factorsOf(Authenticatable $user): Collection
    {
        return MfaFactor::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->orderBy('created_at')
            ->get();
    }

    public function hasVerifiedFactor(Authenticatable $user): bool
    {
        return MfaFactor::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('status', MfaFactor::STATUS_VERIFIED)
            ->exists();
    }

    /**
     * TOTP enrollment: the secret and the otpauth URI are returned ONCE; the
     * factor stays `unverified` until a code proves the app was set up.
     *
     * @return array{factor: MfaFactor, secret: string, uri: string}
     */
    public function enrollTotp(Authenticatable $user, ?string $friendlyName = null): array
    {
        $pending = MfaFactor::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('type', MfaFactor::TYPE_TOTP)
            ->where('status', MfaFactor::STATUS_UNVERIFIED);

        if ($pending->count() >= (int) config('supabase-auth.mfa.totp.max_unverified_factors', 5)) {
            $pending->oldest()->first()?->delete();
        }

        $totp = Totp::fromConfig();
        $secret = $totp->generateSecret();

        $factor = MfaFactor::query()->create([
            'user_id' => $user->getAuthIdentifier(),
            'type' => MfaFactor::TYPE_TOTP,
            'status' => MfaFactor::STATUS_UNVERIFIED,
            'friendly_name' => $friendlyName,
            'secret' => $secret,
        ]);

        $issuer = (string) config('supabase-auth.mfa.totp.issuer', config('app.name', 'Laravel'));
        $account = (string) ($user->email ?? $user->getAuthIdentifier());

        FactorEnrolled::dispatch($factor);
        $this->audit->log(AuditLogger::MFA_ENROLLED, $user, null, ['factor_id' => $factor->id, 'type' => $factor->type]);

        return ['factor' => $factor, 'secret' => $secret, 'uri' => $totp->uri($secret, $issuer, $account)];
    }

    /**
     * E-mail factor: enrolled immediately (the address is already verified).
     */
    public function enrollEmail(Authenticatable $user, ?string $friendlyName = null): MfaFactor
    {
        if (! config('supabase-auth.mfa.email_factor_enabled', true)) {
            throw MfaException::unsupported('email');
        }

        $factor = MfaFactor::query()->firstOrCreate(
            ['user_id' => $user->getAuthIdentifier(), 'type' => MfaFactor::TYPE_EMAIL],
            ['status' => MfaFactor::STATUS_VERIFIED, 'friendly_name' => $friendlyName],
        );

        if ($factor->wasRecentlyCreated) {
            FactorEnrolled::dispatch($factor);
            $this->audit->log(AuditLogger::MFA_ENROLLED, $user, null, ['factor_id' => $factor->id, 'type' => $factor->type]);
        }

        return $factor;
    }

    /**
     * WebAuthn enrollment is delegated to the bound implementation (extension
     * point): the passkeys of the package once web-auth/webauthn-lib is
     * installed, or whatever the application binds instead.
     *
     * @return array<string, mixed>
     */
    public function enrollWebAuthn(Authenticatable $user, ?string $friendlyName = null): array
    {
        return $this->webAuthn()->enroll($user, $friendlyName);
    }

    /**
     * The PublicKeyCredentialRequestOptions that go with a challenge of a
     * `webauthn` factor: what the authenticator has to sign.
     *
     * @return array<string, mixed>
     */
    public function webAuthnChallenge(Authenticatable $user): array
    {
        return $this->webAuthn()->challenge($user);
    }

    private function webAuthn(): WebAuthnFactor
    {
        if (! config('supabase-auth.webauthn.enabled') || ! app()->bound(WebAuthnFactor::class)) {
            throw MfaException::unsupported('webauthn');
        }

        return app(WebAuthnFactor::class);
    }

    public function challenge(MfaFactor $factor, Request $request): MfaChallenge
    {
        $challenge = new MfaChallenge([
            'factor_id' => $factor->id,
            'ip' => $request->ip(),
            'expires_at' => now()->addSeconds((int) config('supabase-auth.mfa.challenge_ttl_seconds', 300)),
        ]);

        if ($factor->type === MfaFactor::TYPE_EMAIL) {
            $challenge->otp_id = app(EmailOtpSender::class)->send($factor->user);
        }

        $challenge->save();

        $this->audit->log(AuditLogger::MFA_CHALLENGE, $factor->user, null, ['factor_id' => $factor->id, 'type' => $factor->type], $request);

        return $challenge;
    }

    /**
     * Verify a code for the factor. The first successful verification of a
     * TOTP factor completes its enrollment; every success elevates the
     * current session to aal2.
     */
    public function verify(MfaFactor $factor, ?MfaChallenge $challenge, string $code, Request $request): ?AuthSession
    {
        $user = $factor->user;

        if ($factor->status === MfaFactor::STATUS_VERIFIED && $challenge === null) {
            throw MfaException::challengeRequired();
        }

        if ($challenge !== null) {
            if ($challenge->factor_id !== $factor->id) {
                throw MfaException::invalidChallenge();
            }
            if (! $challenge->isOpen()) {
                throw MfaException::challengeExpired();
            }
        }

        $valid = match ($factor->type) {
            MfaFactor::TYPE_TOTP => $this->acceptTotp($factor, $code),
            MfaFactor::TYPE_EMAIL => $challenge !== null && app(EmailOtpSender::class)->verify($user, (string) $challenge->otp_id, $code),
            MfaFactor::TYPE_WEBAUTHN => $user instanceof Authenticatable && $this->acceptWebAuthn($user, $request),
            default => false,
        };

        $attempt = new MfaVerificationAttempt($user, $valid, $factor);
        event($attempt);

        if (! $valid || $attempt->rejected()) {
            $challenge?->increment('attempts');
            $this->audit->log(AuditLogger::MFA_FAILED, $user, null, ['factor_id' => $factor->id, 'type' => $factor->type], $request);

            throw $attempt->rejected() ? MfaException::rejected((string) $attempt->rejection) : MfaException::invalidCode();
        }

        $challenge?->forceFill(['verified_at' => now()])->save();
        $factor->forceFill(['status' => MfaFactor::STATUS_VERIFIED, 'last_used_at' => now()])->save();

        $session = $this->sessions->elevateCurrent($request, $factor->type);

        FactorVerified::dispatch($factor, $session);
        $this->audit->log(AuditLogger::MFA_VERIFIED, $user, $session?->id, ['factor_id' => $factor->id, 'type' => $factor->type], $request);

        return $session;
    }

    /**
     * A TOTP code is accepted once: its time step is remembered for as long
     * as it would stay valid, so a code seen over a shoulder or captured in
     * transit cannot be replayed inside its window.
     */
    private function acceptTotp(MfaFactor $factor, string $code): bool
    {
        $totp = Totp::fromConfig();
        $counter = $totp->matchingCounter((string) $factor->secret, $code);

        if ($counter === null) {
            return false;
        }

        return Cache::add('supabase-auth:totp-used:'.$factor->id.':'.$counter, true, $totp->acceptanceSeconds());
    }

    /**
     * A passkey has no code to type: the answer of the authenticator comes
     * in the `webauthn` field of the request, and is checked against the
     * ceremony the server started (enrollment or challenge).
     */
    private function acceptWebAuthn(Authenticatable $user, Request $request): bool
    {
        $response = $request->input('webauthn');

        return is_array($response)
            && config('supabase-auth.webauthn.enabled')
            && app()->bound(WebAuthnFactor::class)
            && app(WebAuthnFactor::class)->verify($user, $response);
    }

    /**
     * `$by`: the administrator who removed the factor of somebody else.
     */
    public function unenroll(MfaFactor $factor, ?Authenticatable $by = null): void
    {
        $factor->delete();

        FactorUnenrolled::dispatch($factor);
        $this->audit->log(AuditLogger::MFA_UNENROLLED, $factor->user, null, array_filter([
            'factor_id' => $factor->id,
            'type' => $factor->type,
            'by' => ServiceRole::actor($by),
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * Administrative reset: every factor and recovery code of the user is
     * dropped, and the sessions that relied on them fall back to aal1.
     */
    public function resetFactors(Authenticatable $user, ?Authenticatable $by = null): int
    {
        $count = MfaFactor::query()->where('user_id', $user->getAuthIdentifier())->delete();
        RecoveryCode::query()->where('user_id', $user->getAuthIdentifier())->delete();
        // The passkeys too: they open a session on their own, so leaving them
        // would leave a lost or stolen device able to sign in.
        WebAuthnCredential::query()->where('user_id', $user->getAuthIdentifier())->delete();

        AuthSession::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('aal', AuthSession::AAL2)
            ->whereNull('revoked_at')
            ->update(['aal' => AuthSession::AAL1, 'aal_factor' => null, 'verified_at' => null]);

        if (method_exists($user, 'toggleOtp')) {
            $user->toggleOtp(false);
        }

        FactorsReset::dispatch($user, $by);
        $this->audit->log(AuditLogger::MFA_RESET, $user, null, ['by' => ServiceRole::actor($by), 'factors' => $count]);

        return (int) $count;
    }

    /**
     * Replace the recovery codes of the user; the plain codes are returned
     * once and only their hashes are stored.
     *
     * @return list<string>
     */
    public function generateRecoveryCodes(Authenticatable $user): array
    {
        $count = (int) config('supabase-auth.mfa.recovery_codes.count', 8);
        $length = (int) config('supabase-auth.mfa.recovery_codes.length', 10);

        RecoveryCode::query()->where('user_id', $user->getAuthIdentifier())->delete();

        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $code = strtolower(Str::random($length));
            $codes[] = $code;
            RecoveryCode::query()->create([
                'user_id' => $user->getAuthIdentifier(),
                'code_hash' => Hash::make($code),
            ]);
        }

        $this->audit->log(AuditLogger::RECOVERY_CODES_GENERATED, $user, null, ['count' => $count]);

        return $codes;
    }

    public function remainingRecoveryCodes(Authenticatable $user): int
    {
        return RecoveryCode::query()->where('user_id', $user->getAuthIdentifier())->whereNull('used_at')->count();
    }

    /**
     * Consume a recovery code (single use) and elevate the session.
     */
    public function useRecoveryCode(Authenticatable $user, string $code, Request $request): ?AuthSession
    {
        $code = strtolower(preg_replace('/[\s-]+/', '', $code) ?? '');

        $codes = RecoveryCode::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereNull('used_at')
            ->get();

        foreach ($codes as $candidate) {
            if (Hash::check($code, $candidate->code_hash)) {
                $candidate->forceFill(['used_at' => now()])->save();

                $session = $this->sessions->elevateCurrent($request, 'recovery_code');

                RecoveryCodeUsed::dispatch($user, $session);
                $this->audit->log(AuditLogger::RECOVERY_CODE_USED, $user, $session?->id, [], $request);

                return $session;
            }
        }

        $this->audit->log(AuditLogger::MFA_FAILED, $user, null, ['type' => 'recovery_code'], $request);

        throw MfaException::invalidCode();
    }
}
