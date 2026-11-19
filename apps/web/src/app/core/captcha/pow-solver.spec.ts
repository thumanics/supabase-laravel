import {
  PowChallenge,
  encodePowToken,
  findPowNumber,
  powExpiry,
  powWorkerSource,
  solveChallenge
} from './pow-solver';

async function sha256Hex(text: string): Promise<string> {
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
  return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

async function challengeFor(secret: number, maxnumber: number): Promise<PowChallenge> {
  const salt = `0123456789abcdef01234567?expires=${Math.floor(Date.now() / 1000) + 300}&`;
  return {
    algorithm: 'SHA-256',
    challenge: await sha256Hex(salt + secret),
    salt,
    maxnumber,
    signature: 'signed-by-the-server'
  };
}

describe('proof of work solver', () => {
  it('finds the secret number of a challenge', async () => {
    for (const secret of [0, 1, 777, 2000]) {
      const challenge = await challengeFor(secret, 2000);
      expect(await findPowNumber(challenge)).toBe(secret);
    }
  });

  it('gives up with null when no number up to maxnumber matches', async () => {
    const challenge = await challengeFor(5000, 100);
    expect(await findPowNumber(challenge)).toBeNull();
  });

  it('reads the expiry out of the salt', () => {
    expect(powExpiry('abc?expires=1893456000&')).toBe(1893456000);
    expect(powExpiry('abc')).toBeNull();
    expect(powExpiry('abc?expires=soon')).toBeNull();
  });

  it('builds the token as base64 of the JSON challenge plus the number', async () => {
    const challenge = await challengeFor(42, 100);
    const decoded = JSON.parse(atob(encodePowToken(challenge, 42)));

    expect(decoded).toEqual({ ...challenge, number: 42 });
  });

  it('builds a worker source that does not depend on anything outside itself', () => {
    const source = powWorkerSource();

    expect(source).toContain('self.onmessage');
    expect(source).not.toContain('__name');
  });

  it('solves in a Web Worker', async () => {
    const challenge = await challengeFor(1234, 3000);
    const solving = solveChallenge(challenge);

    expect(await solving.result).toBe(1234);
  });

  it('measures the default difficulty (50 000 numbers, 25 000 tries on average)', async () => {
    // The mean of the search: a secret in the middle of the range.
    const challenge = await challengeFor(25000, 50000);
    const started = performance.now();
    const found = await solveChallenge(challenge).result;
    const elapsed = performance.now() - started;

    expect(found).toBe(25000);
    console.log(`PoW 25 000 tries in a worker: ${Math.round(elapsed)} ms`);
    // Generous: the machines of the CI are slow, the number is what the report quotes.
    expect(elapsed).toBeLessThan(15000);
  });
});
