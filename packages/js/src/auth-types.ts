import { AuthError } from './errors.js';

export type AuthenticatorAssuranceLevel = 'aal1' | 'aal2';

/** The user as /auth/v1 returns it; extra profile columns pass through. */
export interface User {
  id?: number | string;
  uuid?: string;
  email?: string;
  phone?: string;
  first_name?: string;
  last_name?: string;
  roles?: ReadonlyArray<{ name: string }>;
  [key: string]: unknown;
}

export interface Session {
  access_token: string;
  refresh_token: string;
  token_type: 'bearer';
  /** Seconds the access token lived when it was issued. */
  expires_in: number;
  /** Epoch seconds. */
  expires_at: number;
  /** Level of this session; `aal2` once a second factor was verified. */
  aal: AuthenticatorAssuranceLevel | null;
  /** The account must pass a second factor (`aal2`) to use the API fully. */
  mfa_required: boolean;
  user: User | null;
}

/** Raw token payload of /auth/v1/token, /verify, /otp/verify, /sso/exchange. */
export interface TokenResponse {
  access_token: string;
  token_type?: string;
  expires_in: number;
  expires_at?: number;
  refresh_token: string;
  aal?: AuthenticatorAssuranceLevel | null;
  mfa_required?: boolean;
  user?: User | null;
}

export type AuthChangeEvent = 'INITIAL_SESSION' | 'SIGNED_IN' | 'SIGNED_OUT' | 'TOKEN_REFRESHED' | 'USER_UPDATED' | 'MFA_CHALLENGE_VERIFIED' | 'PASSWORD_RECOVERY';

export type AuthStateChangeCallback = (event: AuthChangeEvent, session: Session | null) => void | Promise<void>;

export interface Subscription {
  id: symbol;
  unsubscribe(): void;
}

/** `{ data, error }`: no method of the client rejects for an HTTP error. */
export type AuthResult<T> = { data: T; error: null } | { data: null; error: AuthError };

/** Where the session is persisted. `localStorage` and `sessionStorage` fit. */
export interface SupportedStorage {
  getItem(key: string): string | null | Promise<string | null>;
  setItem(key: string, value: string): void | Promise<void>;
  removeItem(key: string): void | Promise<void>;
}

export interface AuthClientOptions {
  /** Base URL of the auth API, e.g. `https://api.example.com/auth/v1`. */
  url: string;
  fetch: (input: string, init?: RequestInit) => Promise<Response>;
  headers?: Record<string, string>;
  /** Project key sent as `apikey` (optional on this platform). */
  apiKey?: string;
  storage?: SupportedStorage;
  storageKey?: string;
  /** Refresh the access token before it expires (default true). */
  autoRefreshToken?: boolean;
  /** Keep the session in `storage` (default true); false keeps it in memory. */
  persistSession?: boolean;
  /** Seconds before `expires_at` at which a refresh is started (default 60). */
  refreshMargin?: number;
  /** Delay in ms before a failed refresh (network) is retried (default 10000). */
  refreshRetryDelay?: number;
  /**
   * `implicit` (default): the links of the e-mails land with the tokens.
   * `pkce`: sign-up, magic link, recovery and OAuth send a S256
   * `code_challenge`; the link lands with `?code=`, traded by
   * `exchangeCodeForSession(code)` with the verifier kept in `storage`.
   */
  flowType?: AuthFlowType;
}

export type AuthFlowType = 'implicit' | 'pkce';

/** `signUp`: `emailRedirectTo` is where the link of the confirmation e-mail lands. */
export interface SignUpCredentials {
  email: string;
  password: string;
  options?: { data?: Record<string, unknown>; emailRedirectTo?: string };
}

export type SignOutScope = 'local' | 'global' | 'others';

export type FactorType = 'totp' | 'email' | 'webauthn';
export type FactorStatus = 'verified' | 'unverified';

export interface Factor {
  /** UUID, or `email` for the e-mail OTP setting reported as a factor. */
  id: string;
  type: FactorType;
  status: FactorStatus;
  friendly_name: string | null;
  last_used_at: string | null;
  created_at: string | null;
}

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
    /** `otpauth://` URI to render as a QR code (`qr_code` is null). */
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

export interface Passkey {
  id: string;
  friendly_name: string | null;
  transports: string[];
  aaguid: string | null;
  backed_up: boolean | null;
  last_used_at: string | null;
  created_at: string | null;
}

export interface SsoStart {
  url: string;
  provider: { id: string; type: 'oidc' | 'saml'; name: string } | null;
}

export interface SsoSignInParams {
  email?: string;
  domain?: string;
  providerId?: string;
  /** Must be in the allow-list of the API. */
  redirectTo?: string;
  /** Do not navigate (browser): just return the URL. */
  skipBrowserRedirect?: boolean;
}

export interface InviteUserOptions {
  role?: string | null;
  firstName?: string | null;
  lastName?: string | null;
}

/** Supabase `ban_duration`: `30m`, `1h`, `24h`, `7d`... */
export type BanDuration = string;

/** `auth.admin.listUsers()`: one page of the accounts. */
export interface PageParams {
  /** 1-based (default 1). */
  page?: number;
  /** Default 50. */
  perPage?: number;
}

export interface UserList {
  users: User[];
  aud: string;
  /** Next page, from the `Link` header; null on the last page. */
  nextPage: number | null;
  lastPage: number;
  /** `X-Total-Count`. */
  total: number;
}

/** `auth.updateUser()` (PUT /auth/v1/user). */
export interface UserAttributes {
  /** New address: the account keeps the current one until the link mailed to the new one is followed. */
  email?: string;
  /** New password (a recent authentication first: `reauthenticate()`). */
  password?: string;
  /** New number of the profile, to verify again (`''` removes it). */
  phone?: string;
  /** Merged into `user_metadata`; a `null` value removes its key. */
  data?: Record<string, unknown>;
  /** Code of `reauthenticate()`, when the server asks for one. */
  nonce?: string;
}

/** An identity linked to the account (`user.identities`, GoTrue). */
export interface UserIdentity {
  id?: string;
  identity_id?: string;
  user_id?: number | string;
  provider: string;
  identity_data?: Record<string, unknown>;
  created_at?: string | null;
  last_sign_in_at?: string | null;
  updated_at?: string | null;
  [key: string]: unknown;
}

/** `auth.admin.createUser()` / `updateUserById()` (GoTrue admin attributes). */
export interface AdminUserAttributes {
  email?: string;
  phone?: string;
  password?: string;
  email_confirm?: boolean;
  phone_confirm?: boolean;
  user_metadata?: Record<string, unknown>;
  app_metadata?: Record<string, unknown>;
  /** `30m`, `24h`, `7d`... or `none` to lift a ban. */
  ban_duration?: string;
  /** `authenticated` or one of the roles an administrator may give. */
  role?: string;
}

export type GenerateLinkType = 'signup' | 'invite' | 'magiclink' | 'recovery' | 'email_change_current' | 'email_change_new';

export interface GenerateLinkParams {
  type: GenerateLinkType;
  email: string;
  /** `signup` only. */
  password?: string;
  /** `email_change_current` / `email_change_new` only. */
  newEmail?: string;
  options?: { data?: Record<string, unknown>; redirectTo?: string };
}

export interface GenerateLinkProperties {
  action_link: string;
  email_otp: string;
  hashed_token: string;
  redirect_to: string;
  verification_type: string;
}

/** A factor as the admin API answers it (GoTrue `factor_type`). */
export interface AdminFactor extends Factor {
  factor_type: FactorType;
  updated_at: string | null;
}
