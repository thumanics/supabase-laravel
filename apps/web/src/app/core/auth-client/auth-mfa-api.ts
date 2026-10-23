import { HttpClient } from '@angular/common/http';
import { runAuthRequest } from './auth-http';
import {
  AuthResult,
  AuthenticatorAssurance,
  AuthenticatorAssuranceLevel,
  Factor,
  FactorList,
  MfaChallenge,
  MfaVerifyResult,
  TotpEnrollment
} from './auth-client.types';

/** What the MFA API needs from its AuthClient (no circular import). */
export interface AuthMfaHost {
  assurance(): AuthenticatorAssurance;
  /** A code was accepted: the session level changed on the server. */
  onVerified(): Promise<void>;
  /** A factor was removed: the account may no longer need aal2. */
  onUnenrolled(): Promise<void>;
  setFactors(factors: Factor[] | null): void;
}

interface FactorsResponse {
  factors: Factor[];
  aal: AuthenticatorAssuranceLevel | null;
  recovery_codes_remaining: number;
}

/**
 * `auth.mfa` of supabase-js against packages/auth `/auth/v1/factors`
 * (https://supabase.com/docs/reference/javascript/auth-mfa-api):
 *
 *   const { data } = await auth.mfa.enroll({ factorType: 'totp' });
 *   // show data.totp.uri as a QR code, then:
 *   await auth.mfa.challengeAndVerify({ factorId: data.id, code });
 *
 * Enrolment and verification are open at aal1 (that is how a session
 * reaches aal2); unenrolling needs aal2 (error code `aal2_required`).
 */
export class AuthMfaApi {
  constructor(
    private readonly http: HttpClient,
    private readonly url: string,
    private readonly host: AuthMfaHost
  ) {}

  async listFactors(): Promise<AuthResult<FactorList>> {
    const result = await runAuthRequest(this.http.get<FactorsResponse>(`${this.url}/factors`), (res) => ({
      all: res.factors,
      totp: res.factors.filter((factor) => factor.type === 'totp' && factor.status === 'verified'),
      email: res.factors.filter((factor) => factor.type === 'email' && factor.status === 'verified'),
      aal: res.aal,
      recoveryCodesRemaining: res.recovery_codes_remaining
    }));
    if (result.data) {
      this.host.setFactors(result.data.all);
    }
    return result;
  }

  /** TOTP only from the browser: the e-mail factor is the account OTP setting. */
  enroll(params: { factorType: 'totp'; friendlyName?: string }): Promise<AuthResult<TotpEnrollment>> {
    return runAuthRequest(
      this.http.post<TotpEnrollment>(`${this.url}/factors`, {
        factor_type: params.factorType,
        friendly_name: params.friendlyName ?? null
      })
    );
  }

  challenge(params: { factorId: string }): Promise<AuthResult<MfaChallenge>> {
    return runAuthRequest(this.http.post<MfaChallenge>(`${this.url}/factors/${encodeURIComponent(params.factorId)}/challenge`, {}));
  }

  /**
   * Verify a code. An unverified (just enrolled) TOTP factor needs no
   * challenge; a verified one does. Success elevates THIS session to aal2
   * and emits MFA_CHALLENGE_VERIFIED (also in the other tabs).
   */
  async verify(params: { factorId: string; challengeId?: string | null; code: string }): Promise<AuthResult<MfaVerifyResult>> {
    const body: Record<string, string> = { code: params.code };
    if (params.challengeId) {
      body['challenge_id'] = params.challengeId;
    }
    const result = await runAuthRequest(
      this.http.post<MfaVerifyResult>(`${this.url}/factors/${encodeURIComponent(params.factorId)}/verify`, body)
    );
    if (result.data) {
      await this.host.onVerified();
    }
    return result;
  }

  /** Challenge then verify in one call (supabase-js `challengeAndVerify`). */
  async challengeAndVerify(params: { factorId: string; code: string }): Promise<AuthResult<MfaVerifyResult>> {
    const challenge = await this.challenge({ factorId: params.factorId });
    if (!challenge.data) {
      return { data: null, error: challenge.error };
    }
    return this.verify({ factorId: params.factorId, challengeId: challenge.data.id, code: params.code });
  }

  async unenroll(params: { factorId: string }): Promise<AuthResult<{ id: string }>> {
    const result = await runAuthRequest(
      this.http.delete<{ id: string; message: string }>(`${this.url}/factors/${encodeURIComponent(params.factorId)}`),
      (res) => ({ id: res.id })
    );
    if (result.data) {
      await this.host.onUnenrolled();
    }
    return result;
  }

  /**
   * Read from the session store, no HTTP call (supabase-js reads the JWT).
   * `currentLevel < nextLevel` means a challenge is due.
   */
  getAuthenticatorAssuranceLevel(): Promise<AuthResult<AuthenticatorAssurance>> {
    return Promise.resolve({ data: this.host.assurance(), error: null });
  }
}
