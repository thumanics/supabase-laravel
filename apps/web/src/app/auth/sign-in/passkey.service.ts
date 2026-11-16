import { DOCUMENT } from '@angular/common';
import { Injectable, inject } from '@angular/core';
import {
  AuthClient,
  AuthError,
  AuthResult,
  AuthUser,
  Passkey,
  ceremonyFailure,
  credentialToJson,
  isWebAuthnSupported,
  toCreationOptions,
  toRequestOptions
} from 'src/app/core/auth-client';

/**
 * The WebAuthn ceremonies of the passkeys: asks packages/auth for the
 * options, hands them to the browser, sends its answer back.
 *
 * A ceremony that ends without a credential resolves to an AuthError
 * whose code is `webauthn_cancelled` (the prompt was closed or timed out:
 * nothing to show), `webauthn_exists` (this authenticator already holds a
 * passkey of the account), `webauthn_unavailable` or `webauthn_failed`.
 */
@Injectable({ providedIn: 'root' })
export class PasskeyService {
  private readonly auth = inject(AuthClient);
  private readonly view = inject(DOCUMENT).defaultView;

  /** The browser can use passkeys on this page. */
  supported(): boolean {
    return isWebAuthnSupported(this.view);
  }

  /** Sign in with any passkey the browser holds for the site. */
  async signIn(): Promise<AuthResult<{ user: AuthUser | null }>> {
    const started = await this.auth.passkeys.signInOptions();
    if (!started.data) {
      return { data: null, error: started.error };
    }
    const { handle, options } = started.data;
    const credential = await this.ceremony(() => this.credentials().get({ publicKey: toRequestOptions(options) }));
    if (credential instanceof AuthError) {
      return { data: null, error: credential };
    }
    return this.auth.passkeys.signIn(handle, credentialToJson(credential));
  }

  /** Add a passkey to the signed-in account. */
  async register(friendlyName?: string | null): Promise<AuthResult<Passkey>> {
    const options = await this.auth.passkeys.registrationOptions();
    if (!options.data) {
      return { data: null, error: options.error };
    }
    const json = options.data;
    const credential = await this.ceremony(() => this.credentials().create({ publicKey: toCreationOptions(json) }));
    if (credential instanceof AuthError) {
      return { data: null, error: credential };
    }
    return this.auth.passkeys.register(credentialToJson(credential), friendlyName);
  }

  private credentials(): CredentialsContainer {
    const container = this.view?.navigator.credentials;
    if (!container) {
      throw new DOMException('WebAuthn is not available.', 'NotSupportedError');
    }
    return container;
  }

  private async ceremony(run: () => Promise<Credential | null>): Promise<PublicKeyCredential | AuthError> {
    try {
      const credential = await run();
      if (credential === null) {
        return new AuthError('No credential was returned.', 0, 'webauthn_cancelled');
      }
      return credential as PublicKeyCredential;
    } catch (error) {
      return new AuthError(error instanceof Error ? error.message : String(error), 0, `webauthn_${ceremonyFailure(error)}`);
    }
  }
}
