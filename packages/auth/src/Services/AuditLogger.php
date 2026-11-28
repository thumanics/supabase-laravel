<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Models\AuditLog;

/**
 * Append-only journal of the authentication events (login, logout, MFA,
 * tokens, reuse detection...). Rows are written synchronously: an audit
 * entry that silently went missing would defeat its purpose.
 */
class AuditLogger
{
    public const LOGIN = 'login';

    public const LOGIN_FAILED = 'login_failed';

    public const LOGOUT = 'logout';

    public const SESSION_REVOKED = 'session_revoked';

    public const SESSION_EXPIRED = 'session_expired';

    public const MFA_ENROLLED = 'mfa_enrolled';

    public const MFA_CHALLENGE = 'mfa_challenge';

    public const MFA_VERIFIED = 'mfa_verified';

    public const MFA_FAILED = 'mfa_failed';

    public const MFA_UNENROLLED = 'mfa_unenrolled';

    public const MFA_RESET = 'mfa_reset';

    public const RECOVERY_CODES_GENERATED = 'recovery_codes_generated';

    public const RECOVERY_CODE_USED = 'recovery_code_used';

    public const TOKEN_ISSUED = 'token_issued';

    public const TOKEN_REFRESHED = 'token_refreshed';

    public const TOKEN_REUSE_DETECTED = 'token_reuse_detected';

    public const REAUTHENTICATED = 'reauthenticated';

    public const PASSWORD_RESET = 'password_reset';

    public const MAGIC_LINK_SENT = 'magic_link_sent';

    public const MAGIC_LINK_USED = 'magic_link_used';

    public const INVITE_SENT = 'invite_sent';

    public const INVITE_ACCEPTED = 'invite_accepted';

    public const USER_BANNED = 'user_banned';

    public const USER_UNBANNED = 'user_unbanned';

    public const SETTINGS_UPDATED = 'settings_updated';

    public const SMS_OTP_SENT = 'sms_otp_sent';

    public const SMS_OTP_USED = 'sms_otp_used';

    public const PHONE_VERIFIED = 'phone_verified';

    public const PASSKEY_REGISTERED = 'passkey_registered';

    public const PASSKEY_DELETED = 'passkey_deleted';

    public const PASSKEY_USED = 'passkey_used';

    public const PASSKEY_FAILED = 'passkey_failed';

    public const SSO_PROVIDER_CREATED = 'sso_provider_created';

    public const SSO_PROVIDER_UPDATED = 'sso_provider_updated';

    public const SSO_PROVIDER_DELETED = 'sso_provider_deleted';

    public const SSO_SIGNED_IN = 'sso_signed_in';

    public const SSO_FAILED = 'sso_failed';

    public const SIGNUP = 'signup';

    public const RECOVERY_REQUESTED = 'recovery_requested';

    public const RECOVERY_USED = 'recovery_used';

    public const USER_UPDATED = 'user_updated';

    public const PASSWORD_CHANGED = 'password_changed';

    public const EMAIL_CHANGE_REQUESTED = 'email_change_requested';

    public const EMAIL_CHANGED = 'email_changed';

    public const ADMIN_USER_CREATED = 'admin_user_created';

    public const ADMIN_USER_UPDATED = 'admin_user_updated';

    public const ADMIN_USER_DELETED = 'admin_user_deleted';

    public const ADMIN_LINK_GENERATED = 'admin_link_generated';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function log(
        string $event,
        ?Authenticatable $user = null,
        ?string $sessionId = null,
        array $payload = [],
        ?Request $request = null,
    ): ?AuditLog {
        if (! config('supabase-auth.audit.enabled', true)) {
            return null;
        }

        $request ??= $this->currentRequest();

        return AuditLog::query()->create([
            'user_id' => $user?->getAuthIdentifier(),
            'session_id' => $sessionId,
            'event' => $event,
            'ip' => $request?->ip(),
            'user_agent' => $request !== null ? mb_substr((string) $request->userAgent(), 0, 512) : null,
            'payload' => $payload === [] ? null : $payload,
        ]);
    }

    private function currentRequest(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');

        return $request instanceof Request ? $request : null;
    }
}
