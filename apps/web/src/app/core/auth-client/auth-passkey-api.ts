import { HttpClient } from '@angular/common/http';
import { runAuthRequest } from './auth-http';
import { AuthResult, AuthUser, Passkey } from './auth-client.types';
import { CreationOptionsJson, CredentialJson, RequestOptionsJson } from './webauthn';

/** What the passkey API needs from its AuthClient (no circular import). */
export interface AuthPasskeyHost {
  /** A passkey opened the session in this browser. */
  onSignedIn(): Promise<void>;
}

/**
 * Passkeys of packages/auth (`/auth/v1/passkeys/*`), HTTP only: the
 * WebAuthn ceremony itself (navigator.credentials) is run by
 * `PasskeyService`, with the helpers of `webauthn.ts`.
 *
 * Adding or removing a passkey needs a recent authentication (error code
 * `reauthentication_required`) and, on an account with a second factor, an
 * aal2 session (`aal2_required`). Every route answers 404 `disabled` when
 * the server has passkeys turned off.
 */
export class AuthPasskeyApi {
  constructor(
    private readonly http: HttpClient,
    private readonly url: string,
    private readonly host: AuthPasskeyHost
  ) {}

  list(): Promise<AuthResult<Passkey[]>> {
    return runAuthRequest(this.http.get<{ passkeys: Passkey[] }>(`${this.url}/passkeys`), (res) => res.passkeys ?? []);
  }

  registrationOptions(): Promise<AuthResult<CreationOptionsJson>> {
    return runAuthRequest(this.http.post<{ options: CreationOptionsJson }>(`${this.url}/passkeys/options`, {}), (res) => res.options);
  }

  register(credential: CredentialJson, friendlyName?: string | null): Promise<AuthResult<Passkey>> {
    return runAuthRequest(
      this.http.post<Passkey>(`${this.url}/passkeys`, { credential, friendly_name: friendlyName?.trim() || null })
    );
  }

  remove(id: string): Promise<AuthResult<{ id: string }>> {
    return runAuthRequest(this.http.delete(`${this.url}/passkeys/${encodeURIComponent(id)}`), () => ({ id }));
  }

  /** Without an e-mail the browser offers every passkey it holds for the site. */
  signInOptions(email?: string | null): Promise<AuthResult<{ handle: string; options: RequestOptionsJson }>> {
    return runAuthRequest(
      this.http.post<{ handle: string; options: RequestOptionsJson }>(`${this.url}/passkeys/sign-in/options`, email ? { email } : {})
    );
  }

  /** Opens the session, like a password or a magic link (the account's second factor may still be due). */
  async signIn(handle: string, credential: CredentialJson): Promise<AuthResult<{ user: AuthUser | null }>> {
    const result = await runAuthRequest(
      this.http.post<{ user?: AuthUser | null }>(`${this.url}/passkeys/sign-in`, { handle, credential }),
      (res) => ({ user: res.user ?? null })
    );
    if (result.data) {
      await this.host.onSignedIn();
    }
    return result;
  }
}
