// Router of the edge runtime (`start --main-service /home/deno/functions/main`),
// on the model of Supabase self-hosted (docker/volumes/functions/main/index.ts).
//
// Each request is handed to a user worker that runs /home/deno/functions/<dir>,
// where the API wrote the code (Studio > Edge Functions, CLI `functions deploy`).
//
// The function is chosen from the headers the API sets, never from the path
// (the path is the function's own business: /<name>/sub/path?query):
// `x-sl-function-slug` and `x-sl-function-dir` (a project of the registry has
// its own directory), `x-sl-function-version` (a new checksum starts a new
// worker), `x-sl-entrypoint`. The relay of the API takes these headers off the
// client's request and always writes its own. A request without them is a 404.
//   - with FUNCTIONS_RELAY_SECRET: only a request that carries it in
//     `x-sl-relay` is served, and `x-sl-verify-jwt: false` is trusted (the API
//     already checked the caller).
//   - without (a runtime nobody but the API can reach): VERIFY_JWT=true checks
//     the bearer token against the JWKS of the API (SUPABASE_JWKS, the JSON of
//     /auth/v1/.well-known/jwks.json, or JWKS_URL), ES256/RS256 only.
// None of the x-sl-* headers reaches the function.
//
// The variables of this container reach the functions (SUPABASE_URL,
// SUPABASE_ANON_KEY...), except those of the router itself (secret, JWKS).

const FUNCTIONS_ROOT = '/home/deno/functions';
const RELAY_SECRET = Deno.env.get('FUNCTIONS_RELAY_SECRET') ?? '';
const VERIFY_JWT = Deno.env.get('VERIFY_JWT') === 'true';
const ROUTER_ONLY = ['FUNCTIONS_RELAY_SECRET', 'SUPABASE_JWKS', 'JWKS_URL', 'VERIFY_JWT'];
const RELAY_HEADERS = ['x-sl-relay', 'x-sl-function-dir', 'x-sl-function-slug', 'x-sl-function-version', 'x-sl-entrypoint', 'x-sl-verify-jwt'];
const NAME = /^[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/;
const DIRECTORY = /^(_projects\/[a-z0-9][a-z0-9_-]{1,62}\/)?[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/;
const ENTRYPOINT = /^([A-Za-z0-9_][A-Za-z0-9_.-]{0,99}\/)*[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/;

/** The checksum each directory was last started with. */
const versions = new Map<string, string>();

function json(status: number, code: string, message: string): Response {
  return new Response(JSON.stringify({ code, message }), {
    status,
    headers: { 'Content-Type': 'application/json', 'sb-error-code': code }
  });
}

function sameSecret(given: string | null): boolean {
  if (given === null || given.length !== RELAY_SECRET.length) {
    return false;
  }
  let difference = 0;
  for (let index = 0; index < given.length; index++) {
    difference |= given.charCodeAt(index) ^ RELAY_SECRET.charCodeAt(index);
  }
  return difference === 0;
}

let jwks: ((header: unknown, token: unknown) => Promise<unknown>) | null = null;

async function verifyBearer(request: Request): Promise<boolean> {
  const header = request.headers.get('authorization') ?? '';
  const match = /^Bearer\s+(.+)$/i.exec(header);
  if (match === null) {
    return false;
  }
  // Loaded only when needed: a relayed runtime never downloads it.
  const jose = await import('jsr:@panva/jose@6');
  if (jwks === null) {
    const local = Deno.env.get('SUPABASE_JWKS');
    const remote = Deno.env.get('JWKS_URL');
    if (local) {
      jwks = jose.createLocalJWKSet(JSON.parse(local)) as typeof jwks;
    } else if (remote) {
      jwks = jose.createRemoteJWKSet(new URL(remote)) as typeof jwks;
    } else {
      return false;
    }
  }
  try {
    await jose.jwtVerify(match[1], jwks as never, { algorithms: ['ES256', 'RS256'] });
    return true;
  } catch {
    return false;
  }
}

function environment(slug: string): [string, string][] {
  return Object.entries({ ...Deno.env.toObject(), SUPABASE_FUNCTION_SLUG: slug }).filter(([name]) => !ROUTER_ONLY.includes(name));
}

Deno.serve(async (request: Request) => {
  const relayed = RELAY_SECRET !== '' && sameSecret(request.headers.get('x-sl-relay'));

  if (RELAY_SECRET !== '' && !relayed) {
    return json(401, 'relay_required', 'This runtime only answers the API.');
  }

  const slug = request.headers.get('x-sl-function-slug') ?? '';
  const directory = request.headers.get('x-sl-function-dir') ?? '';
  const entrypoint = request.headers.get('x-sl-entrypoint') ?? 'index.ts';
  const version = request.headers.get('x-sl-function-version') ?? '';

  // The directory ends with the slug: a header cannot point a name at another function's code.
  if (!NAME.test(slug) || slug === 'main' || !DIRECTORY.test(directory) || directory.split('/').pop() !== slug || !ENTRYPOINT.test(entrypoint) || entrypoint.split('/').includes('..')) {
    return json(404, 'function_not_found', 'Function not found.');
  }

  const verify = relayed ? request.headers.get('x-sl-verify-jwt') !== 'false' : VERIFY_JWT;
  if (verify && request.method !== 'OPTIONS' && !(await verifyBearer(request))) {
    return json(401, 'invalid_jwt', 'Invalid or missing JWT.');
  }

  const servicePath = `${FUNCTIONS_ROOT}/${directory}`;
  // A new deployment (another checksum) gets a new worker; the old one ends on its own.
  const forceCreate = version !== '' && versions.has(servicePath) && versions.get(servicePath) !== version;
  if (version !== '') {
    versions.set(servicePath, version);
  }

  const headers = new Headers(request.headers);
  for (const name of RELAY_HEADERS) {
    headers.delete(name);
  }
  const forwarded = new Request(request, { headers });

  try {
    const worker = await EdgeRuntime.userWorkers.create({
      servicePath,
      memoryLimitMb: Number(Deno.env.get('FUNCTIONS_MEMORY_LIMIT_MB') ?? 256),
      workerTimeoutMs: Number(Deno.env.get('FUNCTIONS_WORKER_TIMEOUT_MS') ?? 400_000),
      noModuleCache: false,
      forceCreate,
      envVars: environment(slug),
      ...(entrypoint !== 'index.ts' ? { maybeEntrypoint: `file://${servicePath}/${entrypoint}` } : {})
    });
    return await worker.fetch(forwarded);
  } catch (error) {
    console.error(`function ${directory}: ${error instanceof Error ? error.message : String(error)}`);
    return json(500, 'worker_error', 'The function could not be started.');
  }
});
