/**
 * Proof of work of the platform CAPTCHA (provider `pow`, the ALTCHA scheme
 * served by packages/auth at GET /auth/v1/captcha/challenge): the server
 * publishes challenge = sha256(salt + n) for a secret n <= maxnumber, the
 * browser finds n by brute force, in a Web Worker so the page stays
 * responsive, with `crypto.subtle.digest` and no dependency.
 */

/** What GET /auth/v1/captcha/challenge answers. */
export interface PowChallenge {
  algorithm: string;
  challenge: string;
  salt: string;
  maxnumber: number;
  signature: string;
}

export type PowParams = Pick<PowChallenge, 'salt' | 'challenge' | 'maxnumber'>;

/**
 * The number n with sha256(salt + n) == challenge, or null when there is
 * none up to `maxnumber`.
 *
 * SELF-CONTAINED ON PURPOSE: the worker is built from `toString()` of this
 * function, so it may use globals only (no import, no helper, no nested
 * named function). Digests are requested in batches so the engine can hash
 * them in parallel, and control is given back to the event loop every ~16 ms
 * (a worker costs nothing; the fallback on the page must not freeze it).
 */
export async function findPowNumber(params: PowParams): Promise<number | null> {
  const encoder = new TextEncoder();
  const target = new Uint8Array(32);
  for (let i = 0; i < 32; i++) {
    target[i] = parseInt(params.challenge.substr(i * 2, 2), 16);
  }
  const batch = 512;
  let sliceStart = Date.now();

  for (let start = 0; start <= params.maxnumber; start += batch) {
    const end = Math.min(start + batch - 1, params.maxnumber);
    const jobs: Promise<ArrayBuffer>[] = [];
    for (let n = start; n <= end; n++) {
      jobs.push(crypto.subtle.digest('SHA-256', encoder.encode(params.salt + n)));
    }
    const digests = await Promise.all(jobs);

    for (let i = 0; i < digests.length; i++) {
      const bytes = new Uint8Array(digests[i]);
      let same = true;
      for (let b = 0; b < 32; b++) {
        if (bytes[b] !== target[b]) {
          same = false;
          break;
        }
      }
      if (same) {
        return start + i;
      }
    }

    if (Date.now() - sliceStart > 16) {
      await new Promise((resolve) => setTimeout(resolve, 0));
      sliceStart = Date.now();
    }
  }
  return null;
}

/** Source of the worker: the solver above, answering `{number}` or `{error}`. */
export function powWorkerSource(): string {
  return (
    `const find=${findPowNumber.toString()};` +
    'self.onmessage=async(e)=>{try{self.postMessage({number:await find(e.data)})}' +
    'catch(err){self.postMessage({error:String(err)})}};'
  );
}

export interface PowSolving {
  /** The number found, or null when the challenge has no solution. */
  result: Promise<number | null>;
  /** Stops the search (the promise then never settles). */
  cancel(): void;
}

/**
 * Searches in a Web Worker (a Blob: no build step for the worker, and the
 * Content-Security-Policy allows `worker-src blob:`); on the page itself when
 * workers are unavailable or refused.
 */
export function solveChallenge(params: PowParams): PowSolving {
  const fallback = (): PowSolving => ({ result: findPowNumber(params), cancel: () => undefined });

  if (typeof Worker === 'undefined' || typeof Blob === 'undefined' || typeof URL === 'undefined') {
    return fallback();
  }

  let worker: Worker;
  let url: string;
  try {
    url = URL.createObjectURL(new Blob([powWorkerSource()], { type: 'text/javascript' }));
    worker = new Worker(url);
  } catch {
    return fallback();
  }

  const release = (): void => {
    worker.terminate();
    URL.revokeObjectURL(url);
  };

  const result = new Promise<number | null>((resolve) => {
    worker.onmessage = (event: MessageEvent<{ number?: number | null; error?: string }>) => {
      release();
      if (event.data.error !== undefined) {
        void findPowNumber(params).then(resolve);
        return;
      }
      resolve(event.data.number ?? null);
    };
    worker.onerror = () => {
      release();
      void findPowNumber(params).then(resolve);
    };
    worker.postMessage({ salt: params.salt, challenge: params.challenge, maxnumber: params.maxnumber });
  });

  return { result, cancel: release };
}

/** The captcha token of the `pow` provider: base64 of the JSON challenge plus `number`. */
export function encodePowToken(challenge: PowChallenge, number: number): string {
  return btoa(JSON.stringify({ ...challenge, number }));
}

/** Unix time (seconds) at which a challenge expires, read from its salt (`...?expires=<unix>&`). */
export function powExpiry(salt: string): number | null {
  const match = /\?expires=(\d{1,12})&?$/.exec(salt);
  return match ? Number(match[1]) : null;
}
