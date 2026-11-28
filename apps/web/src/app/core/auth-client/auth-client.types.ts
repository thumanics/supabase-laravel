/**
 * Types of the AuthClient, mirroring supabase-js `supabase.auth`
 * (GoTrueClient) on top of the cookie session of this project.
 *
 * Sources (Supabase):
 * - https://supabase.com/docs/reference/javascript/auth-onauthstatechange
 * - https://supabase.com/docs/reference/javascript/auth-mfa-api
 * - https://supabase.com/docs/guides/auth/auth-mfa (assurance levels aal1 / aal2)
 *
 * Difference with supabase-js, on purpose (PROGRAMME.md, phase 2): the
 * browser session stays the HttpOnly Sanctum cookie + CSRF token. No access
 * or refresh token ever reaches JavaScript or localStorage, so `AuthSession`
 * carries the state of the session, not its credentials.
 */

export type AuthenticatorAssuranceLevel = 'aal1' | 'aal2';

/**
 * Same names as supabase-js `AuthChangeEvent`. TOKEN_REFRESHED means here
 * "the server confirmed the session again" (there is no token to rotate).
 * PASSWORD_RECOVERY is not emitted: the reset flow is a separate page.
 */
export type AuthChangeEvent =
  | 'INITIAL_SESSION'
  | 'SIGNED_IN'
  | 'SIGNED_OUT'
  | 'TOKEN_REFRESHED'
  | 'USER_UPDATED'
  | 'MFA_CHALLENGE_VERIFIED';

export const AUTH_CHANGE_EVENTS: readonly AuthChangeEvent[] = [
  'INITIAL_SESSION',
  'SIGNED_IN',
  'SIGNED_OUT',
  'TOKEN_REFRESHED',
  'USER_UPDATED',
  'MFA_CHALLENGE_VERIFIED'
];

/** Where the session stands, as read by the guards. */
export type AuthStatus = 'loading' | 'signed_out' | 'mfa_pending' | 'signed_in';

/**
 * The user as GET /api/authenticate returns it: the full profile (roles,
 * permissions...) once the session is open, only names and roles while the
 * second factor is awaited.
 */
export interface AuthUser {
  id?: number;
  uuid?: string;
  email?: string;
  first_name?: string;
  last_name?: string;
  is_blocked?: boolean;
  otp_enabled?: boolean;
  roles?: ReadonlyArray<{ name: string }>;
  [key: string]: unknown;
}

export interface AuthSession {
  user: AuthUser;
  /** Level reached by THIS session (cookie), never by the account. */
  aal: AuthenticatorAssuranceLevel;
  /** Level the account must reach: aal2 with the e-mail OTP or a verified factor. */
  nextLevel: AuthenticatorAssuranceLevel;
  /** Password accepted, second factor still awaited: the API refuses the rest (403). */
  mfaPending: boolean;
  /** E-mailed code the OTP page can still verify (legacy /api/verify-otp). */
  otpId: string | null;
  /** When the server last confirmed this state (epoch ms). */
  checkedAt: number;
}

export interface AuthStateChange {
  event: AuthChangeEvent;
  session: AuthSession | null;
  previous: AuthSession | null;
  /** The change was announced by another tab of this browser (BroadcastChannel). */
  fromOtherTab: boolean;
}

export type AuthStateChangeCallback = (event: AuthChangeEvent, session: AuthSession | null) => void;

export interface AuthSubscription {
  unsubscribe(): void;
}

/** `{ data, error }`: no method of the client rejects for an HTTP error. */
export interface AuthResult<T> {
  data: T | null;
  error: AuthError | null;
}

/**
 * Machine codes: those of packages/auth (`invalid_code`, `challenge_expired`,
 * `not_found`...) plus the ones derived from the response flags:
 * `aal2_required` (403 aal_required), `reauthentication_required`,
 * `session_expired`, `mfa_required` (403 otp_required), `validation_failed`
 * (422 with field details), `network_error`, `http_error`.
 */
export class AuthError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly code: string,
    public readonly details: Readonly<Record<string, string[]>> | null = null
  ) {
    super(message);
    this.name = 'AuthError';
  }
}

export type FactorType = 'totp' | 'email' | 'webauthn';
export type FactorStatus = 'verified' | 'unverified';

export interface Factor {
  /** UUID, or "email" for the e-mail OTP account setting reported as a factor. */
  id: string;
  type: FactorType;
  status: FactorStatus;
  friendly_name: string | null;
  last_used_at: string | null;
  created_at: string | null;
}

/** supabase-js `mfa.listFactors()` shape, plus the API extras. */
export interface FactorList {
  all: Factor[];
  /** Verified TOTP factors only (as supabase-js). */
  totp: Factor[];
  email: Factor[];
  aal: AuthenticatorAssuranceLevel | null;
  recoveryCodesRemaining: number;
}

export interface TotpEnrollment {
  id: string;
  type: 'totp';
  status: FactorStatus;
  friendly_name: string | null;
  totp: {
    /** Base32 secret, shown once, for manual entry. */
    secret: string;
    /** otpauth:// URI, rendered as a QR code by the client (qr_code is null). */
    uri: string;
    qr_code: string | null;
  };
}

export interface MfaChallenge {
  id: string;
  type: FactorType;
  /** Epoch seconds. */
  expires_at: number;
}

export interface MfaVerifyResult {
  factor_id: string;
  aal: AuthenticatorAssuranceLevel;
  session_id: string | null;
}

export interface AuthenticatorAssurance {
  currentLevel: AuthenticatorAssuranceLevel | null;
  nextLevel: AuthenticatorAssuranceLevel | null;
}

export type SignOutScope = 'local' | 'global' | 'others';

/** A device of the account (GET /auth/v1/sessions). */
export interface DeviceSession {
  id: string;
  kind: string;
  aal: AuthenticatorAssuranceLevel;
  ip: string | null;
  user_agent: string | null;
  device_name: string | null;
  created_at: string | null;
  last_seen_at: string | null;
  expires_at: string | null;
  current: boolean;
}

/**
 * The user as every /auth/v1 endpoint answers it: the GoTrue user object
 * supabase-js reads, plus the keys of this project (`uuid`, `first_name`,
 * `last_name`, `email_verified_at`, `roles` as names). `id` is the primary
 * key of the account (a number here, where GoTrue has a UUID).
 */
export interface GoTrueUser {
  id: number | string;
  aud: string;
  role: string;
  email: string | null;
  email_confirmed_at: string | null;
  phone: string;
  phone_confirmed_at: string | null;
  confirmed_at: string | null;
  last_sign_in_at: string | null;
  /** Computed by the server (roles, providers): the only metadata an authorization may read. */
  app_metadata: { provider: string; providers: string[]; roles?: string[]; [key: string]: unknown };
  /** Written by the person (signUp / updateUser `data`): never an authorization. */
  user_metadata: Record<string, unknown>;
  identities: ReadonlyArray<Record<string, unknown>>;
  is_anonymous: boolean;
  created_at: string | null;
  updated_at: string | null;
  uuid?: string;
  first_name?: string;
  last_name?: string;
  email_verified_at?: string;
  roles?: string[];
  /** A change of address waiting for its confirmation (PUT /auth/v1/user). */
  new_email?: string | null;
  email_change_sent_at?: string | null;
  [key: string]: unknown;
}

/**
 * GET /auth/v1/user as the server answers it: the user at the top level
 * (what supabase-js `getUser()` expects), with the state of the session.
 */
export interface GoTrueUserPayload extends GoTrueUser {
  session_id: string | null;
  aal: AuthenticatorAssuranceLevel | null;
  mfa_required: boolean;
  factors: Factor[];
}

/** `AuthClient.getUser()`: the user apart from the state of its session. */
export interface AuthUserResponse {
  user: GoTrueUser;
  session_id: string | null;
  aal: AuthenticatorAssuranceLevel | null;
  mfa_required: boolean;
  factors: Factor[];
}

/** Raw payload of GET /api/authenticate (apps/api ResponseServer::status). */
export interface AuthStatusPayload {
  status: boolean;
  user: AuthUser | null;
  otp_required?: boolean;
  otp_pending?: boolean;
  otp_id?: string | null;
  status_otp?: boolean;
  otp_status_auth?: boolean;
  aal?: AuthenticatorAssuranceLevel | null;
  mfa_required?: boolean;
  [key: string]: unknown;
}

// ---------------------------------------------------------------------
// auth.admin (packages/auth /auth/v1/admin/*)
// ---------------------------------------------------------------------

/** A device of ANY account, as an administrator sees it (never `current`). */
export type AdminDeviceSession = DeviceSession;

export interface InviteUserOptions {
  role?: string | null;
  firstName?: string | null;
  lastName?: string | null;
}

/** POST /auth/v1/admin/invite */
export interface InvitedUser {
  user: AuthUser & { invited_at?: string | null; invited_by?: number | string | null };
  /** The address was already invited: the pending link was replaced. */
  reinvited: boolean;
}

/** Supabase `ban_duration`: "30m", "1h", "24h", "7d" or a number of minutes. */
export type BanDuration = string;

export interface BanState {
  /** ISO date of the end of the ban; null once lifted. */
  banned_until: string | null;
}

// ---------------------------------------------------------------------
// Sign-in by text message, passkeys, single sign-on
// ---------------------------------------------------------------------

/** A passkey of the account (GET /auth/v1/passkeys). */
export interface Passkey {
  id: string;
  friendly_name: string | null;
  transports: string[];
  aaguid: string | null;
  /** Synced by its provider (iCloud Keychain, Google Password Manager…) rather than bound to one device. */
  backed_up: boolean | null;
  last_used_at: string | null;
  created_at: string | null;
}

/** POST /auth/v1/sso: where the browser goes to sign in. */
export interface SsoStart {
  url: string;
  provider: { id: string; type: 'oidc' | 'saml'; name: string } | null;
}

/** A provider the login page offers a "Sign in with ..." button for (GET /auth/v1/sso/providers). */
export interface SsoLoginProvider {
  id: string;
  type: 'oidc' | 'saml';
  name: string;
}

/** What POST /auth/v1/sso takes: one of the three finds the provider. */
export interface SsoSignInParams {
  email?: string;
  domain?: string;
  providerId?: string;
  /** Must be in the allow-list of the API; its own default (`/auth/sso`) when left out. */
  redirectTo?: string;
}
