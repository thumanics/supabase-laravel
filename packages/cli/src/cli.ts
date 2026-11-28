import { writeFileSync } from 'node:fs';
import { isAbsolute, join, resolve } from 'node:path';
import { createInterface } from 'node:readline';
import {
  Api, Arguments, CliError, FUNCTION_NAME, Io, SchemaFile, deleteCredentials, functionFolders, normalizeApiUrl, parseArguments, readCredentials,
  readFunctionFiles, readLink, readSchemaFiles, jsonVisible, redact, usage, visible, writeCredentials, writeLink, writeNewFunction, writeSchemaFiles
} from './support';

export { CliError, Io } from './support';

export const VERSION = '0.1.0';

const HELP = `supabase-laravel ${VERSION}

Usage: supabase-laravel <command> [options]

  login [--api-url <url>] [--token-stdin]   Save the API URL and a personal access token (sl_pat_...)
  logout                                    Forget them
  whoami                                    Whose token this is, and what it may do
  link <ref|url>                            Remember the project of this folder (.supabase-laravel/config.json, no secret)
  projects list | show [ref]                The projects (platform key), or the installation that answers

  db dump [--path <dir>] [--clean]          Write the schema as SQL files (default: database/schema)
  db diff [--path <dir>] [--prune]          What the database lacks to be what the files describe
  db push [--path <dir>] [--prune] [--allow-destructive] [--allow-code] [--allow-security] [--yes]
                                            Apply that diff (asks for the reference of the project)

  branches list | create <name> [--with-data] | diff <name> | delete <name> [--yes]
  branches merge <name> [--accept-source-changes] [--allow-destructive] [--allow-code] [--allow-security] [--yes]

  gen types [--output <file>]               TypeScript types of the Data API

  functions list                            The edge functions of the project
  functions new <name>                      Write supabase/functions/<name>/index.ts (--path <dir> for another folder)
  functions deploy [name] [--no-verify-jwt] Deploy one function folder, or all of them (--path <dir>)
  functions delete <name> [--yes]           Delete a function and its code

Options: --json (machine readable output), --help, --version
Environment: SUPABASE_LARAVEL_API_URL, SUPABASE_LARAVEL_TOKEN (instead of login, for CI), SUPABASE_LARAVEL_CONFIG_DIR
Not available: deploy (application deployment is out of the scope of this platform).
`;

interface Change {
  kind: string;
  action: string;
  table: string | null;
  name: string;
  destructive: boolean;
  code: boolean;
  security: boolean;
}

interface Diff {
  target?: string;
  changes: Change[];
  migration: string;
  fingerprint: string;
  destructive: number;
  code: number;
  security: number;
  source_changed?: boolean;
  pushable?: boolean;
}

interface Whoami {
  email: string | null;
  admin: boolean;
  token: { name: string; scopes: string[]; expires_at: string | null } | null;
  project: { ref: string; name: string; mode: string };
}

class Session {
  readonly json: boolean;

  constructor(
    readonly io: Io,
    readonly args: Arguments
  ) {
    this.json = args.flags.json === true;
  }

  /** Text for people, or the data alone with --json. */
  print(data: unknown, text: string): void {
    this.io.stdout((this.json ? jsonVisible(redact(JSON.stringify(data, null, 2))) : visible(redact(text))).replace(/\n*$/, '\n'));
  }

  flag(name: string): boolean {
    return this.args.flags[name] === true;
  }

  value(name: string): string | undefined {
    const value = this.args.flags[name];
    return typeof value === 'string' ? value : undefined;
  }

  api(): Api {
    const credentials = readCredentials(this.io);
    if (credentials === null) {
      throw new CliError('Not logged in: run `supabase-laravel login`.', 'not_logged_in');
    }
    // The token only ever goes to the host it was saved for: a config file
    // found in a folder (a cloned repository) cannot send it elsewhere.
    const linked = readLink(this.io).apiUrl;
    if (linked && linked !== credentials.apiUrl) {
      let normalized: string;
      try {
        // Checked like --api-url is: the file comes with the folder, not from the user.
        normalized = normalizeApiUrl(linked, this.io.env.SUPABASE_LARAVEL_ALLOW_HTTP === '1');
      } catch {
        throw new CliError('The config file of this folder (.supabase-laravel/config.json) names an API URL that is not accepted: fix it with `supabase-laravel link <url>`.', 'invalid_link');
      }
      if (normalized !== credentials.apiUrl) {
        // No command to copy: the URL was chosen by the folder, not by the user.
        throw new CliError(`This folder is linked to ${normalized} but you are logged in to ${credentials.apiUrl}: if you trust this folder, log in to its API yourself.`, 'wrong_api');
      }
    }
    return new Api(this.io, credentials);
  }

  schemaDirectory(): string {
    const path = this.value('path') ?? 'database/schema';
    return isAbsolute(path) ? path : resolve(this.io.cwd, path);
  }

  /**
   * A change of the main database is confirmed by typing a word again (the
   * reference of the project, the name of the branch). Without a terminal
   * it needs --yes: nothing is ever confirmed by default.
   */
  async confirm(word: string, what: string): Promise<void> {
    if (this.flag('yes')) {
      return;
    }
    if (!this.io.isTTY) {
      throw new CliError(`${what} needs a confirmation: run it in a terminal, or pass --yes.`, 'confirmation_required');
    }
    const answer = await this.io.prompt(visible(`${what}. Type "${word}" to confirm: `));
    if (answer.trim() !== word) {
      throw new CliError('Not confirmed: nothing was changed.', 'not_confirmed');
    }
  }
}

function describeDiff(diff: Diff): string {
  if (diff.changes.length === 0) {
    return 'No difference (views, triggers and custom types are not compared).';
  }
  const lines = diff.changes.map((change) => {
    const flags = (['destructive', 'code', 'security'] as const).filter((flag) => change[flag]);
    const name = (change.table !== null && change.table !== change.name ? change.table + '.' : '') + change.name;
    return `${change.action.padEnd(5)} ${change.kind.padEnd(10)} ${name}${flags.length > 0 ? '  [' + flags.join(', ') + ']' : ''}`;
  });
  const warnings = [
    diff.destructive > 0 ? `${diff.destructive} change(s) may lose data (--allow-destructive).` : '',
    diff.code > 0 ? `${diff.code} change(s) make the main database evaluate code of the files or of the branch (--allow-code).` : '',
    diff.security > 0 ? `${diff.security} change(s) open something (--allow-security).` : '',
    diff.source_changed ? 'The main database changed since the branch was created (--accept-source-changes).' : ''
  ].filter((line) => line !== '');

  return [...lines, '', diff.migration.trimEnd(), '', ...warnings, `Fingerprint: ${diff.fingerprint}`].join('\n');
}

async function login(session: Session): Promise<void> {
  const { io } = session;
  // Never taken from the config file of the folder: a cloned repository must not choose where a token is sent.
  const given = session.value('api-url') ?? io.env.SUPABASE_LARAVEL_API_URL ?? (io.isTTY ? await io.prompt('API URL: ') : '');
  if (given.trim() === '') {
    throw usage('Give the URL of the API: --api-url https://api.example.com');
  }
  const apiUrl = normalizeApiUrl(given.trim(), session.flag('allow-http'));

  // Never an argument: it would stay in the history of the shell and in the list of processes.
  let token: string;
  if (session.flag('token-stdin')) {
    token = (await io.readStdin()).trim();
  } else if (io.isTTY) {
    token = (await io.prompt(`Personal access token (sl_pat_...) for ${apiUrl}: `, true)).trim();
  } else {
    throw usage('Without a terminal, pipe the token: --token-stdin');
  }
  if (!/^sl_(pat|plk)_[A-Za-z0-9]{20,}$/.test(token)) {
    throw new CliError('This is not a personal access token (sl_pat_...) nor a platform key (sl_plk_...).', 'invalid_token');
  }

  // Checked before it is kept.
  const api = new Api(io, { apiUrl, token });
  let who: string;
  if (api.platformKey) {
    await api.request('GET', '/platform/v1/projects');
    who = 'a platform key';
  } else {
    const me = await api.request<Whoami>('GET', '/api/cli/v1/whoami');
    who = `${me.email ?? 'unknown'}${me.admin ? ' (administrator)' : ''}`;
  }

  const path = writeCredentials(io, { apiUrl, token });
  session.print({ api_url: apiUrl, logged_in: true, credentials_file: path }, `Logged in to ${apiUrl} as ${who}.\nCredentials saved in ${path} (readable by you only).`);
}

async function whoami(session: Session): Promise<void> {
  const api = session.api();
  if (api.platformKey) {
    session.print({ api_url: api.origin, platform_key: true }, `Platform key on ${api.origin}.`);
    return;
  }
  const me = await api.request<Whoami>('GET', '/api/cli/v1/whoami');
  session.print(
    { api_url: api.origin, ...me },
    [
      `${me.email ?? 'unknown'}${me.admin ? ' (administrator)' : ''} on ${api.origin}`,
      `Project: ${me.project.ref} (${me.project.name}, ${me.project.mode} mode)`,
      `Token: ${me.token?.name ?? '?'}, scopes: ${(me.token?.scopes ?? []).join(', ') || 'none'}${me.token?.expires_at ? ', expires ' + me.token.expires_at : ''}`
    ].join('\n')
  );
}

function link(session: Session): void {
  const target = session.args.positional[1];
  if (!target) {
    throw usage('Usage: supabase-laravel link <ref|url>');
  }
  const current = readLink(session.io);
  let next = current;
  if (/^https?:\/\//i.test(target)) {
    next = { ...current, apiUrl: normalizeApiUrl(target, session.flag('allow-http')) };
  } else if (/^[a-z0-9][a-z0-9_-]{1,62}$/.test(target)) {
    next = { ...current, projectRef: target };
  } else {
    throw usage('A project reference is lower case letters, digits, "-" and "_"; a URL starts with https://.');
  }
  const path = writeLink(session.io, next);
  session.print({ ...next, file: path }, `Linked${next.projectRef ? ' to project ' + next.projectRef : ''}${next.apiUrl ? ' at ' + next.apiUrl : ''} (${path}).`);
}

async function projects(session: Session): Promise<void> {
  const action = session.args.positional[1] ?? 'list';
  const api = session.api();
  const ref = session.args.positional[2] ?? readLink(session.io).projectRef;

  if (action !== 'list' && action !== 'show') {
    throw usage('Usage: supabase-laravel projects list | show [ref]');
  }

  if (!api.platformKey) {
    // A personal access token only knows the installation (or the project) that answers it.
    const me = await api.request<Whoami>('GET', '/api/cli/v1/whoami');
    if (action === 'show' && ref && ref !== me.project.ref) {
      throw new CliError(`This token answers for ${me.project.ref}: listing other projects needs a platform key (sl_plk_...).`, 'platform_key_required');
    }
    session.print(action === 'list' ? [me.project] : me.project, `${me.project.ref}  ${me.project.name}  (${me.project.mode} mode, ${api.origin})`);
    return;
  }

  if (action === 'show') {
    if (!ref || !/^[a-z0-9][a-z0-9_-]{1,62}$/.test(ref)) {
      throw usage('Usage: supabase-laravel projects show <ref>');
    }
    const project = await api.request<{ ref: string; name: string; status: string; domains?: Array<{ host: string }> }>('GET', '/platform/v1/projects/' + ref);
    session.print(project, `${project.ref}  ${project.name}  ${project.status}  ${(project.domains ?? []).map((domain) => domain.host).join(', ')}`);
    return;
  }

  const list = await api.request<Array<{ ref: string; name: string; status: string }>>('GET', '/platform/v1/projects');
  session.print(list, list.length === 0 ? 'No project.' : list.map((project) => `${project.ref}  ${project.name}  ${project.status}`).join('\n'));
}

async function db(session: Session): Promise<void> {
  const action = session.args.positional[1];
  const api = session.api();

  if (action === 'dump') {
    const { files } = await api.request<{ files: SchemaFile[] }>('GET', '/api/cli/v1/schema/dump');
    const directory = session.schemaDirectory();
    const result = writeSchemaFiles(directory, Array.isArray(files) ? files : [], session.flag('clean'));
    const kept = result.removed === 0 && result.stale.length > 0 ? `\nNot in the database (kept; --clean removes them): ${result.stale.join(', ')}` : '';
    session.print({ directory, ...result }, `${result.written} file(s) written to ${directory}${result.removed > 0 ? `, ${result.removed} removed` : ''}.${kept}`);
    return;
  }

  if (action !== 'diff' && action !== 'push') {
    throw usage('Usage: supabase-laravel db dump | diff | push');
  }

  const files = readSchemaFiles(session.schemaDirectory());
  const prune = session.flag('prune');
  const diff = await api.request<Diff>('POST', '/api/cli/v1/schema/diff', { files, prune });

  if (action === 'diff') {
    session.print(diff, describeDiff(diff));
    return;
  }

  const linked = readLink(session.io).projectRef;
  if (linked && diff.target && linked !== diff.target) {
    throw new CliError(`This folder is linked to ${linked}, but ${api.origin} answers for ${diff.target}: nothing was pushed.`, 'wrong_project');
  }
  if (diff.changes.length === 0) {
    session.print({ applied: false, ...diff }, describeDiff(diff));
    return;
  }
  if (!session.json) {
    session.io.stdout(visible(redact(describeDiff(diff))) + '\n\n');
  }
  // Refused here before anything is asked: the server refuses them as well.
  for (const [flag, count] of [['allow-destructive', diff.destructive], ['allow-code', diff.code], ['allow-security', diff.security]] as const) {
    if (count > 0 && !session.flag(flag)) {
      throw new CliError(`${count} change(s) need --${flag}: nothing was pushed.`, 'agreement_required');
    }
  }
  await session.confirm(String(diff.target ?? ''), `Apply ${diff.changes.length} change(s) to the main database of ${diff.target}`);

  const result = await api.request<{ statements: string[]; backup: string }>('POST', '/api/cli/v1/schema/push', {
    files,
    prune,
    expected: diff.fingerprint,
    confirm: diff.target,
    allow_destructive: session.flag('allow-destructive'),
    allow_code: session.flag('allow-code'),
    allow_security_changes: session.flag('allow-security')
  });
  session.print({ applied: true, fingerprint: diff.fingerprint, ...result }, `${result.statements.length} statement(s) applied (backup: ${result.backup}).`);
}

async function branches(session: Session): Promise<void> {
  const action = session.args.positional[1] ?? 'list';
  const name = session.args.positional[2] ?? '';
  const api = session.api();
  const base = '/api/cli/v1/branches';

  if (action === 'list') {
    const list = await api.request<Array<{ name: string; status: string; with_data: boolean; expires_at: string | null }>>('GET', base);
    const rows = Array.isArray(list) ? list : [];
    session.print(rows, rows.length === 0 ? 'No branch.' : rows.map((branch) => `${branch.name}  ${branch.status}${branch.with_data ? '  with data' : ''}${branch.expires_at ? '  expires ' + branch.expires_at : ''}`).join('\n'));
    return;
  }

  if (!['create', 'diff', 'merge', 'delete'].includes(action)) {
    throw usage('Usage: supabase-laravel branches list | create <name> | diff <name> | merge <name> | delete <name>');
  }
  if (!/^[a-z][a-z0-9_-]{1,39}$/.test(name)) {
    throw usage('A branch name is 2 to 40 characters: lower case letters, digits, "-" and "_", starting with a letter.');
  }

  if (action === 'create') {
    const branch = await api.request<{ name: string; status: string }>('POST', base, { name, with_data: session.flag('with-data') });
    session.print(branch, `Branch ${branch.name} created (${branch.status}).`);
    return;
  }

  if (action === 'delete') {
    await session.confirm(name, `Drop the database of the branch ${name}`);
    await api.request('DELETE', `${base}/${name}`, { confirm: name });
    session.print({ deleted: name }, `Branch ${name} deleted.`);
    return;
  }

  const diff = await api.request<Diff>('GET', `${base}/${name}/diff`);

  if (action === 'diff') {
    session.print(diff, describeDiff(diff));
    return;
  }

  if (diff.changes.length === 0) {
    session.print({ merged: false, ...diff }, describeDiff(diff));
    return;
  }
  if (!session.json) {
    session.io.stdout(visible(redact(describeDiff(diff))) + '\n\n');
  }
  for (const [flag, needed] of [['allow-destructive', diff.destructive > 0], ['allow-code', diff.code > 0], ['allow-security', diff.security > 0], ['accept-source-changes', diff.source_changed === true]] as const) {
    if (needed && !session.flag(flag)) {
      throw new CliError(`This merge needs --${flag}: nothing was merged.`, 'agreement_required');
    }
  }
  await session.confirm(name, `Merge the schema changes of the branch ${name} into the main database`);

  const result = await api.request<{ statements: string[]; backup: string }>('POST', `${base}/${name}/merge`, {
    confirm: name,
    expected: diff.fingerprint,
    accept_source_changes: session.flag('accept-source-changes'),
    allow_destructive: session.flag('allow-destructive'),
    allow_code: session.flag('allow-code'),
    allow_security_changes: session.flag('allow-security')
  });
  session.print({ merged: true, fingerprint: diff.fingerprint, statements: result.statements, backup: result.backup }, `${result.statements.length} statement(s) applied (backup: ${result.backup}).`);
}

interface EdgeFunctionInfo {
  slug: string;
  name: string;
  status: string;
  version: number;
  verify_jwt: boolean;
  files: string[];
  url: string;
  updated_at: string | null;
  created?: boolean;
}

const FUNCTION_TEMPLATE = `// Called as POST /functions/v1/<name> (supabase.functions.invoke('<name>', { body })).
Deno.serve(async (req: Request) => {
  const { name } = await req.json().catch(() => ({ name: 'world' }));

  return new Response(JSON.stringify({ message: \`Hello \${name}!\` }), {
    headers: { 'Content-Type': 'application/json' }
  });
});
`;

async function functions(session: Session): Promise<void> {
  const action = session.args.positional[1] ?? 'list';
  const name = session.args.positional[2];
  const path = session.value('path') ?? 'supabase/functions';
  const directory = isAbsolute(path) ? path : resolve(session.io.cwd, path);
  const base = '/api/cli/v1/functions';

  if (!['list', 'new', 'deploy', 'delete'].includes(action)) {
    throw usage('Usage: supabase-laravel functions list | new <name> | deploy [name] [--no-verify-jwt] | delete <name> [--yes]');
  }
  if (name !== undefined && (!FUNCTION_NAME.test(name) || name.toLowerCase() === 'main')) {
    throw usage('A function name is letters, digits, "-" and "_", starting with a letter or a digit ("main" is reserved).');
  }

  if (action === 'new') {
    if (name === undefined) {
      throw usage('Usage: supabase-laravel functions new <name>');
    }
    const file = writeNewFunction(directory, name, FUNCTION_TEMPLATE.replace(/<name>/g, name));
    session.print({ created: name, file }, `Function ${name} created: ${file}\nDeploy it with \`supabase-laravel functions deploy ${name}\`.`);
    return;
  }

  const api = session.api();

  if (action === 'list') {
    const list = await api.request<EdgeFunctionInfo[]>('GET', base);
    const rows = Array.isArray(list) ? list : [];
    session.print(
      rows,
      rows.length === 0
        ? 'No edge function.'
        : rows.map((entry) => `${entry.slug}  v${entry.version}  ${entry.status}  ${entry.verify_jwt ? 'verify_jwt' : 'no verify_jwt'}  ${entry.url}`).join('\n')
    );
    return;
  }

  if (action === 'delete') {
    if (name === undefined) {
      throw usage('Usage: supabase-laravel functions delete <name> [--yes]');
    }
    await session.confirm(name, `Delete the edge function ${name} and its code`);
    await api.request('DELETE', `${base}/${name}`, { confirm: name });
    session.print({ deleted: name }, `Function ${name} deleted.`);
    return;
  }

  // deploy: one function, or every folder of the functions directory (like `supabase functions deploy`).
  const names = name !== undefined ? [name] : functionFolders(directory);
  if (names.length === 0) {
    throw new CliError(`No function in ${directory}: create one with \`supabase-laravel functions new <name>\`.`, 'function_missing');
  }

  const deployed: EdgeFunctionInfo[] = [];
  const lines: string[] = [];
  for (const slug of names) {
    const { files, skipped } = readFunctionFiles(join(directory, slug));
    if (!files.some((file) => file.path === 'index.ts')) {
      throw new CliError(`${join(directory, slug)} has no index.ts: nothing was deployed for ${slug}.`, 'entrypoint_missing');
    }
    const result = await api.request<EdgeFunctionInfo>('POST', base, {
      slug,
      files,
      ...(session.flag('no-verify-jwt') ? { verify_jwt: false } : {})
    });
    deployed.push(result);
    lines.push(`${result.slug}: version ${result.version} deployed (${files.length} file(s)${result.verify_jwt ? '' : ', no JWT verification'}) at ${result.url}`);
    if (skipped.length > 0) {
      lines.push(`  not sent: ${skipped.join(', ')}`);
    }
  }
  session.print(name !== undefined ? deployed[0] : deployed, lines.join('\n'));
}

async function gen(session: Session): Promise<void> {
  if (session.args.positional[1] !== 'types') {
    throw usage('Usage: supabase-laravel gen types [--output <file>]');
  }
  const { types } = await session.api().request<{ types: string }>('GET', '/api/cli/v1/schema/types');
  const output = session.value('output');

  if (output) {
    const path = isAbsolute(output) ? output : resolve(session.io.cwd, output);
    writeFileSync(path, types);
    session.print({ file: path }, `Types written to ${path}.`);
  } else {
    session.print({ types }, types);
  }
}

/** Runs one command; returns the exit code (0 done, 1 failed, 2 misuse). */
export async function run(argv: string[], io: Io): Promise<number> {
  const json = argv.includes('--json');

  try {
    const session = new Session(io, parseArguments(argv));
    const command = session.args.positional[0];

    if (session.flag('version')) {
      session.print({ version: VERSION }, VERSION);
      return 0;
    }
    if (session.flag('help') || command === undefined || command === 'help') {
      io.stdout(HELP);
      return 0;
    }

    switch (command) {
      case 'login':
        await login(session);
        break;
      case 'logout': {
        const removed = deleteCredentials(io);
        session.print({ logged_out: true }, removed ? 'Logged out: the saved token was removed (revoke it in the Studio if it is no longer needed).' : 'No saved token.');
        break;
      }
      case 'whoami':
        await whoami(session);
        break;
      case 'link':
        link(session);
        break;
      case 'projects':
        await projects(session);
        break;
      case 'db':
        await db(session);
        break;
      case 'branches':
        await branches(session);
        break;
      case 'gen':
        await gen(session);
        break;
      case 'functions':
        await functions(session);
        break;
      case 'deploy':
        throw new CliError('`deploy` is not available: application deployment is out of the scope of this platform (edge functions: `functions deploy`).', 'not_available', 2);
      default:
        throw usage('Unknown command: see `supabase-laravel --help`.');
    }

    return 0;
  } catch (error) {
    const known = error instanceof CliError;
    // Nothing of an unexpected error is printed: neither its text nor its stack.
    const message = known ? error.message : 'Unexpected error.';
    const code = known ? error.code : 'unexpected_error';

    io.stderr((json ? jsonVisible(redact(JSON.stringify({ error: { code, message } }))) : visible(redact(`Error: ${message}`))) + '\n');

    return known ? error.exitCode : 1;
  }
}

/** The process as it is: used by bin/supabase-laravel. */
export function main(): Promise<number> {
  const question = (query: string, hidden = false): Promise<string> =>
    new Promise((resolvePrompt) => {
      const reader = createInterface({ input: process.stdin, output: process.stdout, terminal: true });
      reader.question(query, (answer) => {
        reader.close();
        if (hidden) {
          process.stdout.write('\n');
        }
        resolvePrompt(answer);
      });
      if (hidden) {
        // What is typed after the question is not echoed.
        (reader as unknown as { _writeToOutput: (text: string) => void })._writeToOutput = () => undefined;
      }
    });

  return run(process.argv.slice(2), {
    fetch: (input, init) => fetch(input, init),
    stdout: (text) => void process.stdout.write(text),
    stderr: (text) => void process.stderr.write(text),
    readStdin: () =>
      new Promise((resolveInput) => {
        let data = '';
        process.stdin.setEncoding('utf8');
        process.stdin.on('data', (chunk) => {
          data += chunk;
        });
        process.stdin.on('end', () => resolveInput(data));
        process.stdin.on('error', () => resolveInput(data));
      }),
    prompt: question,
    isTTY: process.stdin.isTTY === true && process.stdout.isTTY === true,
    env: process.env,
    cwd: process.cwd(),
    platform: process.platform
  });
}
