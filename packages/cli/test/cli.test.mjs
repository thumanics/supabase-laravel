import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, it } from 'node:test';

const require = createRequire(import.meta.url);
const { run } = require('../dist/cli.js');

const API = 'https://api.test';
const TOKEN = 'sl_pat_' + 'a1B2c3D4e5'.repeat(4);
const PLATFORM_KEY = 'sl_plk_' + 'Z9y8X7w6V5'.repeat(4);

let root;

/** One run of the CLI with everything outside it simulated. */
async function cli(argv, options = {}) {
  const calls = [];
  let out = '';
  let err = '';
  const prompts = [];
  const io = {
    fetch: async (url, init = {}) => {
      const call = { url: String(url), method: init.method ?? 'GET', headers: init.headers ?? {}, body: init.body === undefined ? undefined : JSON.parse(init.body), redirect: init.redirect };
      calls.push(call);
      const answer = options.handler ? await options.handler(call) : { status: 404, body: { message: 'Not found.' } };
      return new Response(answer.status === 204 ? null : JSON.stringify(answer.body ?? {}), { status: answer.status ?? 200, headers: { 'content-type': 'application/json' } });
    },
    stdout: (text) => { out += text; },
    stderr: (text) => { err += text; },
    readStdin: async () => options.stdin ?? '',
    prompt: async (question, hidden = false) => {
      prompts.push({ question, hidden });
      return (options.answers ?? []).shift() ?? '';
    },
    isTTY: options.tty ?? false,
    env: { SUPABASE_LARAVEL_CONFIG_DIR: join(root, 'config'), ...(options.env ?? {}) },
    cwd: join(root, 'work'),
    platform: process.platform
  };
  const code = await run(argv, io);

  return { code, out, err, calls, prompts };
}

const ok = (data) => ({ status: 200, body: { data } });
const whoami = ok({ email: 'admin@example.com', admin: true, token: { name: 'cli', scopes: ['schema:read', 'schema:write', 'branches'], expires_at: null }, project: { ref: 'default', name: 'Demo', mode: 'single' } });
const login = () => cli(['login', '--api-url', API, '--token-stdin'], { stdin: TOKEN + '\n', handler: () => whoami });
const credentials = () => join(root, 'config', 'credentials.json');

const diff = (overrides = {}) => ({
  target: 'default',
  changes: [{ kind: 'table', action: 'add', table: 'notes', name: 'notes', destructive: false, code: false, security: false, statements: ['create table public."notes" ("id" integer)'] }],
  migration: 'create table public."notes" ("id" integer);\n',
  fingerprint: 'f'.repeat(64),
  destructive: 0,
  code: 0,
  security: 0,
  prune: false,
  pushable: true,
  ...overrides
});

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'sl-cli-'));
  mkdirSync(join(root, 'work', 'database', 'schema', 'tables'), { recursive: true });
  writeFileSync(join(root, 'work', 'database', 'schema', 'tables', 'notes.sql'), 'create table public.notes (id int);\n');
  writeFileSync(join(root, 'work', 'database', 'schema', 'functions.sql'), '-- none\n');
  writeFileSync(join(root, 'work', 'database', 'schema', 'README.md'), 'not sql');
});

afterEach(() => {
  rmSync(root, { recursive: true, force: true });
});

describe('login, logout, whoami', () => {
  it('saves the token in a file readable by its owner only and never prints it', async () => {
    // The mode that is asked of the file system, whatever the platform shows afterwards.
    const fs = require('node:fs');
    const original = { writeFileSync: fs.writeFileSync, chmodSync: fs.chmodSync, mkdirSync: fs.mkdirSync };
    const asked = [];
    fs.writeFileSync = (path, data, options) => { asked.push(['write', String(path), options?.mode]); return original.writeFileSync(path, data, options); };
    fs.chmodSync = (path, mode) => { asked.push(['chmod', String(path), mode]); return original.chmodSync(path, mode); };
    fs.mkdirSync = (path, options) => { asked.push(['mkdir', String(path), options?.mode]); return original.mkdirSync(path, options); };

    let result;
    try {
      result = await login();
    } finally {
      Object.assign(fs, original);
    }

    assert.deepEqual(asked, [['mkdir', join(root, 'config'), 0o700], ['write', credentials(), 0o600], ['chmod', credentials(), 0o600]]);
    assert.equal(result.code, 0, result.err);
    assert.equal(result.calls.length, 1);
    assert.equal(result.calls[0].url, API + '/api/cli/v1/whoami');
    assert.equal(result.calls[0].headers.Authorization, 'Bearer ' + TOKEN);
    assert.equal(result.calls[0].redirect, 'error');
    assert.ok(!result.out.includes(TOKEN) && !result.err.includes(TOKEN));
    assert.match(result.out, /Logged in to https:\/\/api\.test as admin@example\.com \(administrator\)/);

    assert.deepEqual(JSON.parse(readFileSync(credentials(), 'utf8')), { apiUrl: API, token: TOKEN });
    if (process.platform !== 'win32') {
      // Windows has no such mode bits: there the file is in the profile of the user.
      assert.equal(statSync(credentials()).mode & 0o777, 0o600);
      assert.equal(statSync(join(root, 'config')).mode & 0o077, 0);
    }
  });

  it('asks for the token without echo in a terminal, and never takes it as an argument', async () => {
    const typed = await cli(['login', '--api-url', API], { tty: true, answers: [TOKEN], handler: () => whoami });
    assert.equal(typed.code, 0, typed.err);
    assert.deepEqual(typed.prompts.map((prompt) => prompt.hidden), [true]);
    assert.ok(!typed.out.includes(TOKEN));

    const asArgument = await cli(['login', '--api-url', API, '--token=' + TOKEN], { handler: () => whoami });
    assert.equal(asArgument.code, 2);
    assert.equal(asArgument.calls.length, 0);
    assert.ok(!asArgument.err.includes(TOKEN) && !asArgument.err.includes('a1B2c3D4e5'));

    const noTerminal = await cli(['login', '--api-url', API]);
    assert.equal(noTerminal.code, 2);
    assert.match(noTerminal.err, /--token-stdin/);
  });

  it('keeps nothing when the token is refused or is not a token', async () => {
    const refused = await cli(['login', '--api-url', API, '--token-stdin', '--json'], { stdin: TOKEN, handler: () => ({ status: 401, body: { message: 'Invalid or revoked access token.', error: 'invalid_token', code: 'PGRST301' } }) });
    assert.equal(refused.code, 1);
    assert.deepEqual(JSON.parse(refused.err), { error: { code: 'invalid_token', message: 'Invalid or revoked access token.' } });
    assert.equal(refused.out, '');
    assert.ok(!existsSync(credentials()));

    const garbage = await cli(['login', '--api-url', API, '--token-stdin'], { stdin: 'my-password' });
    assert.equal(garbage.code, 1);
    assert.equal(garbage.calls.length, 0);
    assert.ok(!garbage.err.includes('my-password'));
    assert.ok(!existsSync(credentials()));
  });

  it('refuses plain http outside this machine and URLs that carry credentials', async () => {
    for (const url of ['http://api.example.com', 'https://user:secret@api.example.com', 'ftp://api.example.com', 'not a url']) {
      const result = await cli(['login', '--api-url', url, '--token-stdin'], { stdin: TOKEN });
      assert.equal(result.code, 2, url);
      assert.equal(result.calls.length, 0);
      assert.ok(!result.err.includes('secret'));
    }

    const local = await cli(['login', '--api-url', 'http://localhost:8000/', '--token-stdin'], { stdin: TOKEN, handler: () => whoami });
    assert.equal(local.code, 0, local.err);
    assert.equal(local.calls[0].url, 'http://localhost:8000/api/cli/v1/whoami');
  });

  it('whoami prints who and what, as text or as JSON, and logout forgets', async () => {
    assert.equal((await cli(['whoami'])).code, 1);
    await login();

    const text = await cli(['whoami'], { handler: () => whoami });
    assert.equal(text.code, 0);
    assert.match(text.out, /admin@example\.com \(administrator\) on https:\/\/api\.test/);
    assert.match(text.out, /scopes: schema:read, schema:write, branches/);

    const json = await cli(['whoami', '--json'], { handler: () => whoami });
    const parsed = JSON.parse(json.out);
    assert.equal(parsed.email, 'admin@example.com');
    assert.equal(parsed.project.ref, 'default');
    assert.ok(!json.out.includes(TOKEN));

    const out = await cli(['logout']);
    assert.equal(out.code, 0);
    assert.ok(!existsSync(credentials()));
    const after = await cli(['whoami', '--json']);
    assert.equal(after.code, 1);
    assert.equal(JSON.parse(after.err).error.code, 'not_logged_in');
  });

  it('never prints a token an error message would quote, nor a stack', async () => {
    await login();
    const echoed = await cli(['whoami'], { handler: () => ({ status: 500, body: { message: `boom ${TOKEN}\n#0 /var/www/app/Http/Kernel.php(12)`, code: 'server_error' } }) });
    assert.equal(echoed.code, 1);
    assert.ok(!echoed.err.includes(TOKEN));
    assert.ok(!echoed.err.includes('Kernel.php'));

    const crashed = await cli(['whoami'], { handler: () => { throw new Error('connect ECONNREFUSED ' + TOKEN); } });
    assert.equal(crashed.code, 1);
    assert.equal(crashed.err, 'Error: Could not reach https://api.test.\n');
  });
});

describe('link and projects', () => {
  it('link writes a config file without any secret', async () => {
    await login();
    const byRef = await cli(['link', 'acme-prod']);
    assert.equal(byRef.code, 0, byRef.err);
    const file = join(root, 'work', '.supabase-laravel', 'config.json');
    assert.deepEqual(JSON.parse(readFileSync(file, 'utf8')), { projectRef: 'acme-prod' });

    await cli(['link', 'https://api.test/']);
    const content = readFileSync(file, 'utf8');
    assert.deepEqual(JSON.parse(content), { apiUrl: API, projectRef: 'acme-prod' });
    assert.ok(!content.includes('sl_pat_'));

    assert.equal((await cli(['link', '../../etc'])).code, 2);
    assert.equal((await cli(['link'])).code, 2);
  });

  it('a linked folder never sends the token to another host', async () => {
    mkdirSync(join(root, 'work', '.supabase-laravel'), { recursive: true });
    writeFileSync(join(root, 'work', '.supabase-laravel', 'config.json'), JSON.stringify({ apiUrl: 'https://evil.example' }));

    // Not at login either: the URL comes from the user, never from the folder.
    const blind = await cli(['login', '--token-stdin'], { stdin: TOKEN, handler: () => whoami });
    assert.equal(blind.code, 2);
    assert.equal(blind.calls.length, 0);
    const asked = await cli(['login'], { tty: true, answers: [API, TOKEN], handler: () => whoami });
    assert.equal(asked.code, 0, asked.err);
    assert.equal(asked.calls[0].url, API + '/api/cli/v1/whoami');
    assert.match(asked.prompts[1].question, /for https:\/\/api\.test: $/);

    const result = await cli(['whoami'], { handler: () => whoami });
    assert.equal(result.code, 1);
    assert.equal(result.calls.length, 0);
    assert.match(result.err, /linked to https:\/\/evil\.example but you are logged in to https:\/\/api\.test/);
    // No command to copy and paste: the URL was chosen by the folder.
    assert.doesNotMatch(result.err, /login --api-url/);
    assert.match(result.err, /log in to its API yourself/);
  });

  it('projects come from the platform API with a platform key, else from the installation', async () => {
    await login();
    const single = await cli(['projects', 'list', '--json'], { handler: () => whoami });
    assert.deepEqual(JSON.parse(single.out), [{ ref: 'default', name: 'Demo', mode: 'single' }]);
    assert.equal((await cli(['projects', 'show', 'other'], { handler: () => whoami })).code, 1);

    const list = ok([{ ref: 'acme', name: 'Acme', status: 'active', domains: [{ host: 'acme.test' }] }]);
    const keyed = await cli(['login', '--api-url', API, '--token-stdin'], { stdin: PLATFORM_KEY, handler: () => list });
    assert.equal(keyed.code, 0, keyed.err);
    assert.equal(keyed.calls[0].url, API + '/platform/v1/projects');

    const projects = await cli(['projects', 'list'], { handler: () => list });
    assert.equal(projects.out, 'acme  Acme  active\n');
    const shown = await cli(['projects', 'show', 'acme', '--json'], { handler: (call) => (call.url.endsWith('/platform/v1/projects/acme') ? ok({ ref: 'acme', name: 'Acme', status: 'active', domains: [] }) : { status: 404 }) });
    assert.equal(JSON.parse(shown.out).ref, 'acme');
    assert.equal((await cli(['projects', 'show', '../x'], { handler: () => list })).code, 2);
  });
});

describe('db', () => {
  beforeEach(login);

  it('dump writes the files the server sends, inside the folder only', async () => {
    writeFileSync(join(root, 'work', 'database', 'schema', 'tables', 'gone.sql'), 'old');
    const files = [{ path: 'tables/users.sql', sql: 'create table public."users" ("id" bigint);\n' }, { path: 'policies.sql', sql: '-- none\n' }];
    const schema = join(root, 'work', 'database', 'schema');

    // A file the dump does not have is reported and kept, unless --clean.
    const kept = await cli(['db', 'dump', '--json'], { handler: () => ok({ files }) });
    assert.equal(kept.code, 0, kept.err);
    assert.deepEqual(JSON.parse(kept.out).stale, ['tables/gone.sql', 'tables/notes.sql']);
    assert.ok(existsSync(join(schema, 'tables', 'gone.sql')));

    const result = await cli(['db', 'dump', '--json', '--clean'], { handler: () => ok({ files }) });

    assert.equal(result.code, 0, result.err);
    assert.equal(JSON.parse(result.out).written, 2);
    assert.equal(JSON.parse(result.out).removed, 2);
    assert.equal(readFileSync(join(schema, 'tables', 'users.sql'), 'utf8'), files[0].sql);
    assert.ok(!existsSync(join(schema, 'tables', 'gone.sql')));
    assert.ok(!existsSync(join(schema, 'tables', 'notes.sql')));
    assert.ok(existsSync(join(schema, 'README.md')));

    for (const path of ['../outside.sql', '/etc/cron.d/x.sql', 'C:/x.sql', 'tables/../../x.sql', 'run.sh', 'a\\b.sql']) {
      const evil = await cli(['db', 'dump'], { handler: () => ok({ files: [{ path, sql: 'x' }] }) });
      assert.equal(evil.code, 1, path);
      assert.match(evil.err, /unsafe name/);
    }
    assert.ok(!existsSync(join(root, 'work', 'database', 'outside.sql')));
    assert.ok(!existsSync(join(root, 'outside.sql')));
  });

  it('diff sends the .sql files, sorted, and prints the changes with their flags', async () => {
    const result = await cli(['db', 'diff', '--prune'], { handler: () => ok(diff({ destructive: 1, changes: [{ ...diff().changes[0], action: 'drop', destructive: true }] })) });

    assert.equal(result.code, 0, result.err);
    assert.equal(result.calls[0].url, API + '/api/cli/v1/schema/diff');
    assert.deepEqual(result.calls[0].body, { files: [{ path: 'functions.sql', sql: '-- none\n' }, { path: 'tables/notes.sql', sql: 'create table public.notes (id int);\n' }], prune: true });
    assert.match(result.out, /drop  table      notes  \[destructive\]/);
    assert.match(result.out, /--allow-destructive/);
    assert.match(result.out, new RegExp('Fingerprint: ' + 'f'.repeat(64)));

    const json = await cli(['db', 'diff', '--json'], { handler: () => ok(diff()) });
    assert.equal(JSON.parse(json.out).fingerprint, 'f'.repeat(64));

    const refused = await cli(['db', 'diff', '--json'], { handler: () => ({ status: 422, body: { message: 'Schema file evil.sql: statement 1 is refused.', code: 'statement_refused' } }) });
    assert.equal(refused.code, 1);
    assert.equal(JSON.parse(refused.err).error.code, 'statement_refused');

    const missing = await cli(['db', 'diff', '--path', 'nowhere']);
    assert.equal(missing.code, 1);
    assert.equal(missing.calls.length, 0);
  });

  it('push applies the diff that was read, after a confirmation, and never by default', async () => {
    const server = (call) => (call.url.endsWith('/schema/diff') ? ok(diff()) : ok({ statements: ['create table public."notes" ("id" integer)'], backup: 'backup-1.zip' }));

    // No terminal, no --yes: nothing is sent to the push endpoint.
    const silent = await cli(['db', 'push'], { handler: server });
    assert.equal(silent.code, 1);
    assert.deepEqual(silent.calls.map((call) => call.url.split('/').pop()), ['diff']);
    assert.match(silent.err, /--yes/);

    // In a terminal: the reference of the project is typed again.
    const wrong = await cli(['db', 'push'], { handler: server, tty: true, answers: ['yes'] });
    assert.equal(wrong.code, 1);
    assert.equal(wrong.calls.length, 1);

    const typed = await cli(['db', 'push'], { handler: server, tty: true, answers: ['default'] });
    assert.equal(typed.code, 0, typed.err);
    assert.match(typed.prompts[0].question, /Type "default" to confirm/);
    assert.equal(typed.calls[1].url, API + '/api/cli/v1/schema/push');
    assert.deepEqual(typed.calls[1].body, { files: typed.calls[0].body.files, prune: false, expected: 'f'.repeat(64), confirm: 'default', allow_destructive: false, allow_code: false, allow_security_changes: false });
    assert.match(typed.out, /1 statement\(s\) applied \(backup: backup-1\.zip\)/);

    const json = await cli(['db', 'push', '--yes', '--json'], { handler: server });
    assert.equal(json.code, 0, json.err);
    assert.equal(JSON.parse(json.out).applied, true);
  });

  it('push stops on a risk that was not agreed to, on another project and on a server refusal', async () => {
    const risky = (call) => (call.url.endsWith('/schema/diff') ? ok(diff({ code: 1, security: 2 })) : ok({ statements: [], backup: 'b' }));

    const refused = await cli(['db', 'push', '--yes'], { handler: risky });
    assert.equal(refused.code, 1);
    assert.equal(refused.calls.length, 1);
    assert.match(refused.err, /--allow-code/);

    const agreed = await cli(['db', 'push', '--yes', '--allow-code', '--allow-security'], { handler: risky });
    assert.equal(agreed.code, 0, agreed.err);
    assert.equal(agreed.calls[1].body.allow_code, true);
    assert.equal(agreed.calls[1].body.allow_security_changes, true);
    assert.equal(agreed.calls[1].body.allow_destructive, false);

    const changed = await cli(['db', 'push', '--yes', '--json'], { handler: (call) => (call.url.endsWith('/schema/diff') ? ok(diff()) : { status: 409, body: { message: 'The differences are not the ones that were read.', code: 'diff_changed' } }) });
    assert.equal(changed.code, 1);
    assert.equal(JSON.parse(changed.err).error.code, 'diff_changed');

    const nothing = await cli(['db', 'push', '--yes'], { handler: () => ok(diff({ changes: [], migration: '' })) });
    assert.equal(nothing.code, 0);
    assert.equal(nothing.calls.length, 1);

    await cli(['link', 'another-project']);
    const elsewhere = await cli(['db', 'push', '--yes'], { handler: risky });
    assert.equal(elsewhere.code, 1);
    assert.equal(elsewhere.calls.length, 1);
    assert.match(elsewhere.err, /linked to another-project/);
  });
});

describe('branches and types', () => {
  beforeEach(login);

  it('lists, creates and shows the diff of a branch', async () => {
    const list = await cli(['branches', 'list'], { handler: () => ({ status: 200, body: { data: [{ name: 'feature-a', status: 'ready', with_data: false, expires_at: null }], meta: {} } }) });
    assert.equal(list.out, 'feature-a  ready\n');
    assert.equal(list.calls[0].url, API + '/api/cli/v1/branches');

    const created = await cli(['branches', 'create', 'feature-b', '--with-data', '--json'], { handler: () => ({ status: 201, body: { data: { name: 'feature-b', status: 'ready' } } }) });
    assert.equal(created.code, 0, created.err);
    assert.deepEqual(created.calls[0].body, { name: 'feature-b', with_data: true });
    assert.equal(JSON.parse(created.out).name, 'feature-b');

    const shown = await cli(['branches', 'diff', 'feature-a'], { handler: () => ok(diff({ source_changed: true })) });
    assert.match(shown.out, /--accept-source-changes/);

    const invalid = await cli(['branches', 'diff', '../../studio/sql']);
    assert.equal(invalid.code, 2);
    assert.equal(invalid.calls.length, 0);
  });

  it('merge and delete ask for the name again and send the fingerprint that was read', async () => {
    const server = (call) => (call.method === 'GET' ? ok(diff({ code: 1 })) : call.method === 'DELETE' ? { status: 204 } : ok({ statements: ['a', 'b'], backup: 'backup-2.zip', branch: {} }));

    assert.equal((await cli(['branches', 'merge', 'feature-a', '--allow-code'], { handler: server })).code, 1);
    assert.equal((await cli(['branches', 'merge', 'feature-a', '--yes'], { handler: server })).calls.length, 1);

    const merged = await cli(['branches', 'merge', 'feature-a', '--allow-code'], { handler: server, tty: true, answers: ['feature-a'] });
    assert.equal(merged.code, 0, merged.err);
    assert.equal(merged.calls[1].url, API + '/api/cli/v1/branches/feature-a/merge');
    assert.deepEqual(merged.calls[1].body, { confirm: 'feature-a', expected: 'f'.repeat(64), accept_source_changes: false, allow_destructive: false, allow_code: true, allow_security_changes: false });

    const kept = await cli(['branches', 'delete', 'feature-a'], { handler: server });
    assert.equal(kept.code, 1);
    assert.equal(kept.calls.length, 0);

    const deleted = await cli(['branches', 'delete', 'feature-a', '--yes', '--json'], { handler: server });
    assert.equal(deleted.code, 0, deleted.err);
    assert.equal(deleted.calls[0].method, 'DELETE');
    assert.deepEqual(deleted.calls[0].body, { confirm: 'feature-a' });
    assert.deepEqual(JSON.parse(deleted.out), { deleted: 'feature-a' });
  });

  it('gen types prints or writes the types of the Data API', async () => {
    const types = 'export interface Database {}\n';
    const printed = await cli(['gen', 'types'], { handler: () => ok({ types }) });
    assert.equal(printed.out, types);
    assert.equal(printed.calls[0].url, API + '/api/cli/v1/schema/types');

    const written = await cli(['gen', 'types', '--output', 'database.types.ts'], { handler: () => ok({ types }) });
    assert.equal(written.code, 0, written.err);
    assert.equal(readFileSync(join(root, 'work', 'database.types.ts'), 'utf8'), types);

    const denied = await cli(['gen', 'types', '--json'], { handler: () => ({ status: 403, body: { message: 'Insufficient scope.', error: 'insufficient_scope', required_scope: 'schema:read', code: '42501' } }) });
    assert.equal(denied.code, 1);
    assert.deepEqual(JSON.parse(denied.err), { error: { code: 'insufficient_scope', message: 'Insufficient scope. (scope needed: schema:read)' } });
  });
});

describe('functions', () => {
  beforeEach(login);

  const functionsDir = () => join(root, 'work', 'supabase', 'functions');
  const deployed = (call, version = 1) => ({ status: version === 1 ? 201 : 200, body: { data: { slug: call.body.slug, name: call.body.slug, status: 'ACTIVE', version, verify_jwt: call.body.verify_jwt ?? true, files: call.body.files.map((file) => file.path), url: '/functions/v1/' + call.body.slug, updated_at: null } } });

  it('writes a new function from the template, never over an existing one', async () => {
    const created = await cli(['functions', 'new', 'hello']);
    assert.equal(created.code, 0, created.err);
    assert.equal(created.calls.length, 0);
    assert.match(readFileSync(join(functionsDir(), 'hello', 'index.ts'), 'utf8'), /Deno\.serve/);

    const again = await cli(['functions', 'new', 'hello']);
    assert.equal(again.code, 1);
    assert.match(again.err, /already exists/);

    for (const name of ['main', '_shared', '../up', 'bad name']) {
      assert.equal((await cli(['functions', 'new', name])).code, 2, name);
    }
    assert.ok(!existsSync(join(functionsDir(), 'main')));
  });

  it('deploys the files of a folder, without the hidden ones, and passes --no-verify-jwt', async () => {
    mkdirSync(join(functionsDir(), 'hello', '_shared'), { recursive: true });
    writeFileSync(join(functionsDir(), 'hello', 'index.ts'), "import { cors } from './_shared/cors.ts';\n");
    writeFileSync(join(functionsDir(), 'hello', '_shared', 'cors.ts'), 'export const cors = {};\n');
    writeFileSync(join(functionsDir(), 'hello', '.env'), 'SECRET=1');
    writeFileSync(join(functionsDir(), 'hello', 'logo.png'), 'binary');

    const result = await cli(['functions', 'deploy', 'hello', '--no-verify-jwt'], { handler: (call) => deployed(call) });

    assert.equal(result.code, 0, result.err);
    assert.equal(result.calls.length, 1);
    assert.equal(result.calls[0].url, API + '/api/cli/v1/functions');
    assert.equal(result.calls[0].method, 'POST');
    assert.deepEqual(result.calls[0].body, {
      slug: 'hello',
      files: [
        { path: '_shared/cors.ts', content: 'export const cors = {};\n' },
        { path: 'index.ts', content: "import { cors } from './_shared/cors.ts';\n" }
      ],
      verify_jwt: false
    });
    assert.match(result.out, /hello: version 1 deployed \(2 file\(s\), no JWT verification\)/);
    assert.match(result.out, /not sent: logo\.png/);
    assert.ok(!result.out.includes('SECRET'));
  });

  it('deploys every function folder when no name is given, never _shared', async () => {
    for (const name of ['alpha', 'beta', '_shared']) {
      mkdirSync(join(functionsDir(), name), { recursive: true });
      writeFileSync(join(functionsDir(), name, 'index.ts'), `// ${name}\n`);
    }

    const result = await cli(['functions', 'deploy', '--json'], { handler: (call) => deployed(call, 2) });

    assert.equal(result.code, 0, result.err);
    assert.deepEqual(result.calls.map((call) => call.body.slug), ['alpha', 'beta']);
    assert.deepEqual(JSON.parse(result.out).map((entry) => entry.version), [2, 2]);

    const missing = await cli(['functions', 'deploy', 'gamma']);
    assert.equal(missing.code, 1);
    assert.equal(missing.calls.length, 0);
  });

  it('refuses a folder without index.ts before calling the API', async () => {
    mkdirSync(join(functionsDir(), 'empty'), { recursive: true });
    writeFileSync(join(functionsDir(), 'empty', 'main.ts'), '');

    const result = await cli(['functions', 'deploy', 'empty']);
    assert.equal(result.code, 1);
    assert.equal(result.calls.length, 0);
    assert.match(result.err, /no index\.ts/);
  });

  it('lists the functions and deletes one after a confirmation', async () => {
    const list = await cli(['functions', 'list'], { handler: () => ok([{ slug: 'hello', name: 'hello', status: 'ACTIVE', version: 3, verify_jwt: false, files: ['index.ts'], url: '/functions/v1/hello', updated_at: null }]) });
    assert.equal(list.code, 0, list.err);
    assert.equal(list.calls[0].url, API + '/api/cli/v1/functions');
    assert.match(list.out, /hello {2}v3 {2}ACTIVE {2}no verify_jwt/);

    const unconfirmed = await cli(['functions', 'delete', 'hello'], { handler: () => ok({ deleted: 'hello' }) });
    assert.equal(unconfirmed.code, 1);
    assert.equal(unconfirmed.calls.length, 0);

    const deleted = await cli(['functions', 'delete', 'hello', '--yes'], { handler: () => ok({ deleted: 'hello' }) });
    assert.equal(deleted.code, 0, deleted.err);
    assert.equal(deleted.calls[0].method, 'DELETE');
    assert.equal(deleted.calls[0].url, API + '/api/cli/v1/functions/hello');
    assert.deepEqual(deleted.calls[0].body, { confirm: 'hello' });

    const typed = await cli(['functions', 'delete', 'hello'], { tty: true, answers: ['hello'], handler: () => ok({ deleted: 'hello' }) });
    assert.equal(typed.code, 0, typed.err);
    assert.equal(typed.calls.length, 1);
  });
});

describe('usage', () => {
  it('prints help and the version, and says what is out of scope', async () => {
    const help = await cli(['--help']);
    assert.equal(help.code, 0);
    assert.match(help.out, /db push/);
    assert.equal((await cli([])).code, 0);
    assert.equal(JSON.parse((await cli(['--version', '--json'])).out).version, '0.1.0');

    const deploy = await cli(['deploy', 'anything']);
    assert.equal(deploy.code, 2);
    assert.match(deploy.err, /out of the scope/);
    assert.match(help.out, /functions deploy/);
    assert.equal((await cli(['functions', 'anything'])).code, 2);

    assert.equal((await cli(['nope'])).code, 2);
    assert.equal((await cli(['db', 'drop'])).code, 1);
    assert.equal((await cli(['whoami', '--frobnicate'])).code, 2);
    assert.equal((await cli(['db', 'diff', '--path'])).code, 2);
  });

  it('reads the token from the environment for CI, without a file', async () => {
    const result = await cli(['whoami', '--json'], { env: { SUPABASE_LARAVEL_API_URL: API, SUPABASE_LARAVEL_TOKEN: TOKEN }, handler: () => whoami });
    assert.equal(result.code, 0, result.err);
    assert.equal(result.calls[0].headers.Authorization, 'Bearer ' + TOKEN);
    assert.ok(!existsSync(credentials()));

    // The URL of the environment is held to the same rule as --api-url.
    const plain = await cli(['whoami'], { env: { SUPABASE_LARAVEL_API_URL: 'http://api.example.com', SUPABASE_LARAVEL_TOKEN: TOKEN }, handler: () => whoami });
    assert.equal(plain.code, 2);
    assert.equal(plain.calls.length, 0);
  });
});

describe('review fixes', () => {
  beforeEach(login);

  const ESC = String.fromCharCode(27);
  const CSI = String.fromCharCode(0x9b);
  const BEL = String.fromCharCode(7);
  const hostile = () => diff({
    changes: [{ ...diff().changes[0], name: `notes${ESC}[2J${CSI}31m`, table: `t${BEL}` }],
    migration: `create table public."notes${ESC}]0;owned${BEL}" ("id" integer);\n`
  });
  const raw = /[\x00-\x08\x0b-\x1f\x7f-\x9f]/;

  it('never sends a control character of the server to the terminal', async () => {
    const shown = await cli(['db', 'diff'], { handler: () => ok(hostile()) });
    assert.equal(shown.code, 0, shown.err);
    assert.doesNotMatch(shown.out, raw);
    assert.ok(shown.out.includes('notes\\x1b[2J\\x9b31m'));
    assert.ok(shown.out.includes('t\\x07.'));
    assert.ok(shown.out.includes('\\x1b]0;owned\\x07'));

    // JSON stays JSON, and carries the same name.
    const json = await cli(['db', 'diff', '--json'], { handler: () => ok(hostile()) });
    assert.doesNotMatch(json.out, raw);
    assert.equal(JSON.parse(json.out).changes[0].name, `notes${ESC}[2J${CSI}31m`);

    // Before the confirmation of a push and of a merge as well.
    const push = await cli(['db', 'push'], { handler: () => ok(hostile()) });
    assert.equal(push.code, 1);
    assert.doesNotMatch(push.out + push.err, raw);
    assert.ok(push.out.includes('\\x1b[2J'));
    const merge = await cli(['branches', 'merge', 'feature-a'], { handler: () => ok(hostile()) });
    assert.equal(merge.code, 1);
    assert.doesNotMatch(merge.out + merge.err, raw);
    assert.ok(merge.out.includes('\\x1b[2J'));

    // An error message of the server, as text and as JSON.
    const refusal = () => ({ status: 422, body: { message: `Refused${ESC}[31m${CSI}0m\rgone`, code: `bad${ESC}code` } });
    const error = await cli(['db', 'diff'], { handler: refusal });
    assert.equal(error.code, 1);
    assert.doesNotMatch(error.err.trimEnd(), raw);
    assert.ok(error.err.includes('Refused\\x1b[31m\\x9b0m\\x0dgone'));
    const errorJson = await cli(['db', 'diff', '--json'], { handler: refusal });
    assert.doesNotMatch(errorJson.err.trimEnd(), raw);
    assert.equal(JSON.parse(errorJson.err).error.message, 'Refused\\x1b[31m\\x9b0m\\x0dgone');
  });

  it('holds the API URL of the folder to the rule of --api-url', async () => {
    const config = join(root, 'work', '.supabase-laravel', 'config.json');
    mkdirSync(join(root, 'work', '.supabase-laravel'), { recursive: true });

    for (const apiUrl of ['http://evil.example', 'https://user:secret@evil.example', 'javascript:alert(1)', `https://evil.example/${ESC}[2J?x=1`, 'not a url']) {
      writeFileSync(config, JSON.stringify({ apiUrl }));
      const result = await cli(['whoami'], { handler: () => whoami });
      assert.equal(result.code, 1, apiUrl);
      assert.equal(result.calls.length, 0);
      assert.match(result.err, /not accepted/);
      assert.ok(!result.err.includes('evil.example'), result.err);
      assert.doesNotMatch(result.err, /login --api-url/);
    }

    // The same API written another way is the same API.
    writeFileSync(config, JSON.stringify({ apiUrl: API + '/' }));
    assert.equal((await cli(['whoami'], { handler: () => whoami })).code, 0);

    // `link` still repairs the file.
    writeFileSync(config, JSON.stringify({ apiUrl: 'http://evil.example' }));
    assert.equal((await cli(['link', API])).code, 0);
    assert.equal((await cli(['whoami'], { handler: () => whoami })).code, 0);
  });

  it('never sends the saved token to the API URL of the environment', async () => {
    const other = await cli(['whoami'], { env: { SUPABASE_LARAVEL_API_URL: 'https://other.example' }, handler: () => whoami });
    assert.equal(other.code, 1);
    assert.equal(other.calls.length, 0);
    assert.match(other.err, /SUPABASE_LARAVEL_TOKEN/);

    // With its own token, or the URL the token was saved for.
    const own = await cli(['whoami'], { env: { SUPABASE_LARAVEL_API_URL: 'https://other.example', SUPABASE_LARAVEL_TOKEN: PLATFORM_KEY }, handler: () => whoami });
    assert.equal(own.code, 0, own.err);
    assert.equal(own.calls.length, 0);
    const mine = await cli(['projects', 'list'], { env: { SUPABASE_LARAVEL_API_URL: 'https://other.example', SUPABASE_LARAVEL_TOKEN: PLATFORM_KEY }, handler: () => ok([]) });
    assert.equal(mine.code, 0, mine.err);
    assert.equal(mine.calls[0].url, 'https://other.example/platform/v1/projects');
    assert.equal(mine.calls[0].headers.Authorization, 'Bearer ' + PLATFORM_KEY);
    const same = await cli(['whoami'], { env: { SUPABASE_LARAVEL_API_URL: API + '/' }, handler: () => whoami });
    assert.equal(same.code, 0, same.err);
    assert.equal(same.calls[0].headers.Authorization, 'Bearer ' + TOKEN);
  });

  it('dump writes nothing through a symbolic link', async (t) => {
    const schema = join(root, 'work', 'database', 'schema');
    const outside = join(root, 'outside');
    const files = [{ path: 'tables/users.sql', sql: 'create table public."users" ("id" bigint);\n' }, { path: 'functions.sql', sql: '-- new\n' }];
    const refused = async (what) => {
      const result = await cli(['db', 'dump', '--clean'], { handler: () => ok({ files }) });
      assert.equal(result.code, 1, what);
      assert.match(result.err, /symbolic link/, what);
      assert.deepEqual(readdirSync(outside).sort(), ['functions.sql', 'tables'], what);
      assert.equal(readFileSync(join(outside, 'functions.sql'), 'utf8'), 'kept', what);
      assert.deepEqual(readdirSync(join(outside, 'tables')), ['gone.sql'], what);
    };
    const reset = () => {
      rmSync(schema, { recursive: true, force: true });
      rmSync(outside, { recursive: true, force: true });
      mkdirSync(join(outside, 'tables'), { recursive: true });
      writeFileSync(join(outside, 'functions.sql'), 'kept');
      writeFileSync(join(outside, 'tables', 'gone.sql'), 'kept');
    };

    // The folder itself.
    reset();
    symlinkSync(outside, schema, 'junction');
    await refused('folder');

    // `tables` inside it.
    reset();
    mkdirSync(schema, { recursive: true });
    symlinkSync(join(outside, 'tables'), join(schema, 'tables'), 'junction');
    await refused('tables');

    // One target.
    reset();
    mkdirSync(join(schema, 'tables'), { recursive: true });
    try {
      symlinkSync(join(outside, 'functions.sql'), join(schema, 'functions.sql'), 'file');
    } catch (error) {
      if (error.code === 'EPERM') {
        t.diagnostic('file symbolic links need a privilege on this machine: that case is not run');
        return;
      }
      throw error;
    }
    await refused('file');
    assert.ok(!existsSync(join(schema, 'tables', 'users.sql')));
  });
});
