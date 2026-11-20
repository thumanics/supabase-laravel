import type { AuthClient } from './auth.js';
import { decodeJwt } from './jwt.js';
import { joinUrl } from './http.js';
import {
  AuthResult,
  AuthenticatorAssurance,
  AuthenticatorAssuranceLevel,
  Factor,
  FactorList,
  MfaChallenge,
  MfaVerifyResult,
  Passkey,
  Session,
  TokenResponse,
  TotpEnrollment,
  User
} from './auth-types.js';
import {
  CreationOptionsJson,
  CredentialJson,
  RequestOptionsJson,
  ceremonyFailure,
  credentialToJson,
  isWebAuthnSupported,
  toCreationOptions,
  toRequestOptions
} from './webauthn.js';
import { AuthError } from './errors.js';

interface FactorsResponse {
  factors: Factor[];
  aal: AuthenticatorAssuranceLevel | null;
  recovery_codes_remaining: number;
}

/**
 * `auth.mfa` against /auth/v1/factors. Enrolment and verification are open
 * at aal1 (that is how a session reaches aal2); unenrolling needs aal2
 * (`aal2_required`). A verified factor yields a new token pair carrying
 * `aal2`, adopted by the session (event `MFA_CHALLENGE_VERIFIED`).
 */
export class AuthMfaApi {
  constructor(private readonly auth: AuthClient) {}

  listFactors(): Promise<AuthResult<FactorList>> {
    return this.auth.call(async () => {
      const res = await this.auth.transport.json<FactorsResponse>(joinUrl(this.auth.url, 'factors'));
      return {
        all: res.factors,
        totp: res.factors.filter((factor) => factor.type === 'totp' && factor.status === 'verified'),
        email: res.factors.filter((factor) => factor.type === 'email' && factor.status === 'verified'),
        aal: res.aal,
        recoveryCodesRemaining: res.recovery_codes_remaining
      };
    });
  }

  enroll(params: { factorType: 'totp' | 'webauthn'; friendlyName?: string }): Promise<AuthResult<TotpEnrollment>> {
    return this.auth.call(() =>
      this.auth.transport.json<TotpEnrollment>(joinUrl(this.auth.url, 'factors'), {
        method: 'POST',
        json: { factor_type: params.factorType, friendly_name: params.friendlyName ?? null }
      })
    );
  }

  challenge(params: { factorId: string }): Promise<AuthResult<MfaChallenge>> {
    return this.auth.call(() => this.auth.transport.json<MfaChallenge>(joinUrl(this.auth.url, `factors/${encodeURIComponent(params.factorId)}/challenge`), { method: 'POST', json: {} }));
  }

  /** An unverified (just enrolled) TOTP factor needs no challenge; a verified one does. */
  verify(params: { factorId: string; challengeId?: string | null; code: string }): Promise<AuthResult<MfaVerifyResult>> {
    const json: Record<string, string> = { code: params.code };
    if (params.challengeId) {
      json['challenge_id'] = params.challengeId;
    }
    return this.auth.call(async () => {
      const body = await this.auth.transport.json<MfaVerifyResult & Partial<TokenResponse>>(joinUrl(this.auth.url, `factors/${encodeURIComponent(params.factorId)}/verify`), {
        method: 'POST',
        json
      });
      if (typeof body.access_token === 'string' && typeof body.refresh_token === 'string') {
        await this.auth.adopt({ ...(body as TokenResponse), mfa_required: true, aal: body.aal }, 'MFA_CHALLENGE_VERIFIED');
      }
      return { factor_id: body.factor_id, aal: body.aal, session_id: body.session_id };
    });
  }

  /** Challenge then verify in one call (supabase-js `challengeAndVerify`). */
  async challengeAndVerify(params: { factorId: string; code: string }): Promise<AuthResult<MfaVerifyResult>> {
    const challenge = await this.challenge({ factorId: params.factorId });
    if (challenge.error) {
      return challenge;
    }
    return this.verify({ factorId: params.factorId, challengeId: challenge.data.id, code: params.code });
  }

  unenroll(params: { factorId: string }): Promise<AuthResult<{ id: string }>> {
    return this.auth.call(async () => {
      const res = await this.auth.transport.json<{ id: string }>(joinUrl(this.auth.url, `factors/${encodeURIComponent(params.factorId)}`), { method: 'DELETE' });
      return { id: res.id };
    });
  }

  /** New one-time recovery codes (needs aal2 and a recent authentication). */
  generateRecoveryCodes(params: { code: string }): Promise<AuthResult<{ codes: string[] }>> {
    return this.auth.call(() => this.auth.transport.json<{ codes: string[] }>(joinUrl(this.auth.url, 'recovery-codes'), { method: 'POST', json: params }));
  }

  /** Spends a recovery code to reach aal2. */
  verifyRecoveryCode(params: { code: string }): Promise<AuthResult<Record<string, unknown>>> {
    return this.auth.call(() => this.auth.transport.json(joinUrl(this.auth.url, 'recovery-codes/verify'), { method: 'POST', json: params }));
  }

  /** Read from the session token (no HTTP call). `currentLevel < nextLevel` means a challenge is due. */
  async getAuthenticatorAssuranceLevel(): Promise<AuthResult<AuthenticatorAssurance>> {
    const { data } = await this.auth.getSession();
    const session = data.session;
    if (!session) {
      return { data: { currentLevel: null, nextLevel: null }, error: null };
    }
    const claim = decodeJwt(session.access_token)?.['aal'];
    const current = (claim === 'aal1' || claim === 'aal2' ? claim : session.aal) ?? 'aal1';
    return { data: { currentLevel: current, nextLevel: session.mfa_required ? 'aal2' : current }, error: null };
  }
}

/**
 * Passkeys of /auth/v1/passkeys. The low-level methods are HTTP only; the
 * `register()` and `signIn()` helpers run the WebAuthn ceremony with
 * `navigator.credentials` (browser, secure context).
 *
 * Adding or removing a passkey needs a recent authentication
 * (`reauthentication_required`) and, with a second factor, aal2. Every route
 * answers 404 `disabled` when the server has passkeys off.
 */
export class AuthPasskeyApi {
  constructor(private readonly auth: AuthClient) {}

  isSupported(): boolean {
    return isWebAuthnSupported();
  }

  list(): Promise<AuthResult<Passkey[]>> {
    return this.auth.call(async () => (await this.auth.transport.json<{ passkeys: Passkey[] }>(joinUrl(this.auth.url, 'passkeys'))).passkeys ?? []);
  }

  registrationOptions(): Promise<AuthResult<CreationOptionsJson>> {
    return this.auth.call(async () => (await this.auth.transport.json<{ options: CreationOptionsJson }>(joinUrl(this.auth.url, 'passkeys/options'), { method: 'POST', json: {} })).options);
  }

  registerCredential(credential: CredentialJson, friendlyName?: string | null): Promise<AuthResult<Passkey>> {
    return this.auth.call(() =>
      this.auth.transport.json<Passkey>(joinUrl(this.auth.url, 'passkeys'), { method: 'POST', json: { credential, friendly_name: friendlyName?.trim() || null } })
    );
  }

  remove(id: string): Promise<AuthResult<{ id: string }>> {
    return this.auth.call(async () => {
      await this.auth.transport.json(joinUrl(this.auth.url, `passkeys/${encodeURIComponent(id)}`), { method: 'DELETE' });
      return { id };
    });
  }

  /** Without an e-mail the browser offers every passkey it holds for the site. */
  signInOptions(email?: string | null): Promise<AuthResult<{ handle: string; options: RequestOptionsJson }>> {
    return this.auth.call(() =>
      this.auth.transport.json<{ handle: string; options: RequestOptionsJson }>(joinUrl(this.auth.url, 'passkeys/sign-in/options'), {
        method: 'POST',
        json: email ? { email } : {},
        anonymous: true
      })
    );
  }

  /** Opens a session from a ceremony result (the account's second factor may still be due). */
  async signInWithCredential(handle: string, credential: CredentialJson): Promise<AuthResult<{ session: Session; user: User | null }>> {
    const result = await this.auth.call(() =>
      this.auth.transport.json<TokenResponse>(joinUrl(this.auth.url, 'passkeys/sign-in'), { method: 'POST', json: { handle, credential }, anonymous: true })
    );
    if (result.error) {
      return result;
    }
    const session = await this.auth.adopt(result.data, 'SIGNED_IN');
    return { data: { session, user: session.user }, error: null };
  }

  /** Whole sign-in: options, browser prompt, session. Error code `cancelled` when the person closes the prompt. */
  async signIn(params: { email?: string } = {}): Promise<AuthResult<{ session: Session; user: User | null }>> {
    const options = await this.signInOptions(params.email);
    if (options.error) {
      return options;
    }
    const credential = await this.ceremony('get', options.data.options);
    if ('error' in credential) {
      return { data: null, error: credential.error };
    }
    return this.signInWithCredential(options.data.handle, credential.json);
  }

  /** Whole registration of a new passkey for the signed-in account. */
  async register(params: { friendlyName?: string } = {}): Promise<AuthResult<Passkey>> {
    const options = await this.registrationOptions();
    if (options.error) {
      return options;
    }
    const credential = await this.ceremony('create', options.data);
    if ('error' in credential) {
      return { data: null, error: credential.error };
    }
    return this.registerCredential(credential.json, params.friendlyName);
  }

  private async ceremony(kind: 'create', options: CreationOptionsJson): Promise<{ json: CredentialJson } | { error: AuthError }>;
  private async ceremony(kind: 'get', options: RequestOptionsJson): Promise<{ json: CredentialJson } | { error: AuthError }>;
  private async ceremony(kind: 'create' | 'get', options: CreationOptionsJson | RequestOptionsJson): Promise<{ json: CredentialJson } | { error: AuthError }> {
    if (!isWebAuthnSupported()) {
      return { error: new AuthError('WebAuthn is not available in this environment.', 0, 'webauthn_unsupported') };
    }
    try {
      const credentials = (globalThis as unknown as { navigator: { credentials: CredentialsContainer } }).navigator.credentials;
      const credential =
        kind === 'create'
          ? await credentials.create({ publicKey: toCreationOptions(options as CreationOptionsJson) })
          : await credentials.get({ publicKey: toRequestOptions(options as RequestOptionsJson) });
      if (!credential) {
        return { error: new AuthError('The ceremony was cancelled.', 0, 'cancelled') };
      }
      return { json: credentialToJson(credential as PublicKeyCredential) };
    } catch (cause) {
      const failure = ceremonyFailure(cause);
      return { error: new AuthError(cause instanceof Error ? cause.message : 'WebAuthn failed.', 0, failure) };
    }
  }
}
