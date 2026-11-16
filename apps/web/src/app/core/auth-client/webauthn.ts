/**
 * WebAuthn glue. packages/auth speaks the JSON form of the WebAuthn
 * objects (binary members base64url encoded, as
 * `PublicKeyCredential.toJSON()` writes them); the browser API wants
 * ArrayBuffers. These helpers convert both ways without a dependency, and
 * without `parseCreationOptionsFromJSON()` / `toJSON()`, which some
 * browsers and password-manager extensions still lack.
 */

/** Options of `navigator.credentials.create()` as the API sends them. */
export interface CreationOptionsJson {
  challenge: string;
  rp: { id?: string; name: string };
  user: { id: string; name: string; displayName: string };
  pubKeyCredParams: { type: string; alg: number }[];
  timeout?: number | null;
  attestation?: string | null;
  authenticatorSelection?: Record<string, unknown> | null;
  excludeCredentials?: CredentialDescriptorJson[] | null;
  extensions?: Record<string, unknown> | null;
  [key: string]: unknown;
}

/** Options of `navigator.credentials.get()` as the API sends them. */
export interface RequestOptionsJson {
  challenge: string;
  rpId?: string | null;
  timeout?: number | null;
  userVerification?: string | null;
  allowCredentials?: CredentialDescriptorJson[] | null;
  extensions?: Record<string, unknown> | null;
  [key: string]: unknown;
}

export interface CredentialDescriptorJson {
  id: string;
  type: string;
  transports?: string[] | null;
}

/** JSON form of the PublicKeyCredential the browser returned. */
export interface CredentialJson {
  id: string;
  rawId: string;
  type: string;
  authenticatorAttachment?: string | null;
  clientExtensionResults: Record<string, unknown>;
  response: Record<string, unknown>;
}

/** The browser can run a WebAuthn ceremony (secure context, API present). */
export function isWebAuthnSupported(scope: unknown = globalThis): boolean {
  const host = scope as { PublicKeyCredential?: unknown; navigator?: { credentials?: unknown } } | null;
  return typeof host?.PublicKeyCredential === 'function' && typeof host.navigator?.credentials === 'object' && host.navigator.credentials !== null;
}

/** base64url (padded or not; plain base64 accepted too) → bytes. */
export function base64UrlToBuffer(value: string): ArrayBuffer {
  const base64 = value.replace(/-/g, '+').replace(/_/g, '/').replace(/=+$/, '');
  const binary = atob(base64 + '='.repeat((4 - (base64.length % 4)) % 4));
  const buffer = new ArrayBuffer(binary.length);
  const bytes = new Uint8Array(buffer);
  for (let index = 0; index < binary.length; index++) {
    bytes[index] = binary.charCodeAt(index);
  }
  return buffer;
}

/** Bytes → base64url without padding. */
export function bufferToBase64Url(value: ArrayBuffer | ArrayBufferView): string {
  const bytes = value instanceof ArrayBuffer ? new Uint8Array(value) : new Uint8Array(value.buffer, value.byteOffset, value.byteLength);
  let binary = '';
  for (const byte of bytes) {
    binary += String.fromCharCode(byte);
  }
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** Members the API may send as `null`: the browser wants them absent. */
function withoutNulls<T extends Record<string, unknown>>(value: T): T {
  return Object.fromEntries(Object.entries(value).filter(([, member]) => member !== null && member !== undefined)) as T;
}

function toDescriptors(list: CredentialDescriptorJson[] | null | undefined): PublicKeyCredentialDescriptor[] {
  return (list ?? []).map((descriptor) =>
    withoutNulls({
      type: descriptor.type as PublicKeyCredentialType,
      id: base64UrlToBuffer(descriptor.id),
      transports: descriptor.transports as AuthenticatorTransport[] | undefined
    })
  );
}

export function toCreationOptions(json: CreationOptionsJson): PublicKeyCredentialCreationOptions {
  return withoutNulls({
    ...json,
    challenge: base64UrlToBuffer(json.challenge),
    user: { ...json.user, id: base64UrlToBuffer(json.user.id) },
    excludeCredentials: toDescriptors(json.excludeCredentials)
  }) as unknown as PublicKeyCredentialCreationOptions;
}

export function toRequestOptions(json: RequestOptionsJson): PublicKeyCredentialRequestOptions {
  const options = withoutNulls({
    ...json,
    challenge: base64UrlToBuffer(json.challenge),
    allowCredentials: toDescriptors(json.allowCredentials)
  }) as unknown as PublicKeyCredentialRequestOptions;
  // An empty list would mean "no credential may answer" to some browsers:
  // without it, any discoverable passkey of the site is offered.
  if (options.allowCredentials?.length === 0) {
    delete options.allowCredentials;
  }
  return options;
}

function isBinary(value: unknown): value is ArrayBuffer | ArrayBufferView {
  return value instanceof ArrayBuffer || ArrayBuffer.isView(value);
}

/** Extension results may carry buffers (prf, largeBlob…): encode them too. */
function encodeDeep(value: unknown): unknown {
  if (isBinary(value)) {
    return bufferToBase64Url(value);
  }
  if (Array.isArray(value)) {
    return value.map(encodeDeep);
  }
  if (typeof value === 'object' && value !== null) {
    return Object.fromEntries(Object.entries(value).map(([key, member]) => [key, encodeDeep(member)]));
  }
  return value;
}

/** What the response of a ceremony may hold; only the members present are sent. */
interface AnyAuthenticatorResponse {
  clientDataJSON: ArrayBuffer;
  attestationObject?: ArrayBuffer;
  authenticatorData?: ArrayBuffer;
  signature?: ArrayBuffer;
  userHandle?: ArrayBuffer | null;
  getTransports?: () => string[];
}

/** The credential of `create()` or `get()` as the API reads it. */
export function credentialToJson(credential: PublicKeyCredential): CredentialJson {
  const source = credential.response as unknown as AnyAuthenticatorResponse;
  const response: Record<string, unknown> = { clientDataJSON: bufferToBase64Url(source.clientDataJSON) };

  if (source.attestationObject) {
    response['attestationObject'] = bufferToBase64Url(source.attestationObject);
    response['transports'] = typeof source.getTransports === 'function' ? source.getTransports() : [];
  }
  if (source.authenticatorData) {
    response['authenticatorData'] = bufferToBase64Url(source.authenticatorData);
  }
  if (source.signature) {
    response['signature'] = bufferToBase64Url(source.signature);
    response['userHandle'] = source.userHandle ? bufferToBase64Url(source.userHandle) : null;
  }

  return {
    id: credential.id,
    rawId: bufferToBase64Url(credential.rawId),
    type: credential.type,
    authenticatorAttachment: credential.authenticatorAttachment ?? null,
    clientExtensionResults: encodeDeep(
      typeof credential.getClientExtensionResults === 'function' ? credential.getClientExtensionResults() : {}
    ) as Record<string, unknown>,
    response
  };
}

/**
 * Why a ceremony ended without a credential. `cancelled`: the person closed
 * the prompt or let it time out (the browser does not tell which) — never an
 * error to show. `exists`: this authenticator already holds a passkey of the
 * account. `unavailable`: the page may not use WebAuthn here (insecure
 * origin, relying party of another domain).
 */
export type CeremonyFailure = 'cancelled' | 'exists' | 'unavailable' | 'failed';

export function ceremonyFailure(error: unknown): CeremonyFailure {
  const name = typeof error === 'object' && error !== null ? (error as { name?: unknown }).name : null;
  switch (name) {
    case 'NotAllowedError':
    case 'AbortError':
      return 'cancelled';
    case 'InvalidStateError':
      return 'exists';
    case 'SecurityError':
    case 'NotSupportedError':
      return 'unavailable';
    default:
      return 'failed';
  }
}
