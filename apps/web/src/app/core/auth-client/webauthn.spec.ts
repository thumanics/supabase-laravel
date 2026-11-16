import {
  base64UrlToBuffer,
  bufferToBase64Url,
  ceremonyFailure,
  credentialToJson,
  isWebAuthnSupported,
  toCreationOptions,
  toRequestOptions
} from './webauthn';

const bytes = (...values: number[]): ArrayBuffer => new Uint8Array(values).buffer;
const list = (buffer: BufferSource | undefined): number[] =>
  buffer === undefined ? [] : Array.from(buffer instanceof ArrayBuffer ? new Uint8Array(buffer) : new Uint8Array(buffer.buffer));

describe('webauthn helpers', () => {
  it('encodes bytes as base64url without padding', () => {
    // 0xfb 0xff 0xfe is "+//+" in base64: the URL alphabet replaces both.
    expect(bufferToBase64Url(bytes(0xfb, 0xff, 0xfe))).toBe('-__-');
    expect(bufferToBase64Url(bytes(1))).toBe('AQ');
    expect(bufferToBase64Url(new Uint8Array([0, 1, 2, 3]).subarray(1, 3))).toBe('AQI');
    expect(bufferToBase64Url(bytes())).toBe('');
  });

  it('decodes base64url, padded or not, and plain base64', () => {
    expect(list(base64UrlToBuffer('-__-'))).toEqual([0xfb, 0xff, 0xfe]);
    expect(list(base64UrlToBuffer('+//+'))).toEqual([0xfb, 0xff, 0xfe]);
    expect(list(base64UrlToBuffer('AQ'))).toEqual([1]);
    expect(list(base64UrlToBuffer('AQ=='))).toEqual([1]);
    expect(list(base64UrlToBuffer(''))).toEqual([]);
  });

  it('round-trips every byte value', () => {
    const all = Uint8Array.from({ length: 256 }, (_, index) => index);
    expect(list(base64UrlToBuffer(bufferToBase64Url(all)))).toEqual(Array.from(all));
  });

  it('turns registration options into buffers and drops null members', () => {
    const options = toCreationOptions({
      challenge: 'AQID',
      rp: { id: 'example.test', name: 'Example' },
      user: { id: 'BAU', name: 'ada@example.test', displayName: 'Ada' },
      pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
      timeout: 60000,
      attestation: 'none',
      authenticatorSelection: { userVerification: 'required', residentKey: 'preferred' },
      excludeCredentials: [{ id: 'Bgc', type: 'public-key', transports: ['internal'] }, { id: 'CAk', type: 'public-key', transports: null }],
      extensions: null
    });

    expect(list(options.challenge)).toEqual([1, 2, 3]);
    expect(list(options.user.id)).toEqual([4, 5]);
    expect(options.user.name).toBe('ada@example.test');
    expect(options.rp.id).toBe('example.test');
    expect(options.timeout).toBe(60000);
    expect(options.excludeCredentials?.map((descriptor) => list(descriptor.id))).toEqual([[6, 7], [8, 9]]);
    expect(options.excludeCredentials?.[0].transports).toEqual(['internal']);
    expect('transports' in (options.excludeCredentials?.[1] ?? {})).toBeFalse();
    expect('extensions' in options).toBeFalse();
  });

  it('turns sign-in options into buffers', () => {
    const options = toRequestOptions({
      challenge: 'AQID',
      rpId: 'example.test',
      userVerification: 'required',
      timeout: null,
      allowCredentials: [{ id: 'Bgc', type: 'public-key', transports: ['internal', 'hybrid'] }]
    });

    expect(list(options.challenge)).toEqual([1, 2, 3]);
    expect(options.rpId).toBe('example.test');
    expect(options.allowCredentials?.length).toBe(1);
    expect(list(options.allowCredentials?.[0].id)).toEqual([6, 7]);
    expect('timeout' in options).toBeFalse();
  });

  it('leaves out an empty list of allowed credentials (discoverable passkeys)', () => {
    expect('allowCredentials' in toRequestOptions({ challenge: 'AQID', allowCredentials: [] })).toBeFalse();
    expect('allowCredentials' in toRequestOptions({ challenge: 'AQID' })).toBeFalse();
  });

  it('serialises the credential of a registration', () => {
    const credential = {
      id: 'AQI',
      rawId: bytes(1, 2),
      type: 'public-key',
      authenticatorAttachment: 'platform',
      getClientExtensionResults: () => ({ credProps: { rk: true }, prf: { results: { first: bytes(9) } } }),
      response: {
        clientDataJSON: bytes(3),
        attestationObject: bytes(4, 5),
        getTransports: () => ['internal', 'hybrid']
      }
    } as unknown as PublicKeyCredential;

    expect(credentialToJson(credential)).toEqual({
      id: 'AQI',
      rawId: 'AQI',
      type: 'public-key',
      authenticatorAttachment: 'platform',
      clientExtensionResults: { credProps: { rk: true }, prf: { results: { first: 'CQ' } } },
      response: { clientDataJSON: 'Aw', attestationObject: 'BAU', transports: ['internal', 'hybrid'] }
    });
  });

  it('serialises the credential of a sign-in, with or without a user handle', () => {
    const credential = (userHandle: ArrayBuffer | null) =>
      ({
        id: 'AQI',
        rawId: bytes(1, 2),
        type: 'public-key',
        response: { clientDataJSON: bytes(3), authenticatorData: bytes(6), signature: bytes(7, 8), userHandle }
      }) as unknown as PublicKeyCredential;

    expect(credentialToJson(credential(bytes(10)))).toEqual({
      id: 'AQI',
      rawId: 'AQI',
      type: 'public-key',
      authenticatorAttachment: null,
      clientExtensionResults: {},
      response: { clientDataJSON: 'Aw', authenticatorData: 'Bg', signature: 'Bwg', userHandle: 'Cg' }
    });
    expect(credentialToJson(credential(null)).response['userHandle']).toBeNull();
  });

  it('tells a cancelled prompt from a real failure', () => {
    expect(ceremonyFailure(new DOMException('', 'NotAllowedError'))).toBe('cancelled');
    expect(ceremonyFailure(new DOMException('', 'AbortError'))).toBe('cancelled');
    expect(ceremonyFailure(new DOMException('', 'InvalidStateError'))).toBe('exists');
    expect(ceremonyFailure(new DOMException('', 'SecurityError'))).toBe('unavailable');
    expect(ceremonyFailure(new Error('boom'))).toBe('failed');
    expect(ceremonyFailure(null)).toBe('failed');
  });

  it('detects the WebAuthn API', () => {
    expect(isWebAuthnSupported({})).toBeFalse();
    expect(isWebAuthnSupported({ PublicKeyCredential: class {}, navigator: {} })).toBeFalse();
    expect(isWebAuthnSupported({ PublicKeyCredential: class {}, navigator: { credentials: {} } })).toBeTrue();
  });
});
