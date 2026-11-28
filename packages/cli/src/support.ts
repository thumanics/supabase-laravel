import { chmodSync, existsSync, lstatSync, mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';

/** Everything the CLI touches outside itself: replaced in the tests. */
export interface Io {
  fetch: typeof fetch;
  stdout(text: string): void;
  stderr(text: string): void;
  /** The whole standard input (`--token-stdin`). */
  readStdin(): Promise<string>;
  /** One line typed by the user; `hidden` does not echo it. */
  prompt(question: string, hidden?: boolean): Promise<string>;
  isTTY: boolean;
  env: Record<string, string | undefined>;
  cwd: string;
  platform: string;
}

/** A failure the user reads: one line, never a stack, never a secret. */
export class CliError extends Error {
  constructor(
    message: string,
    public readonly code: string = 'error',
    public readonly exitCode: number = 1,
    public readonly details?: unknown
  ) {
    super(message);
  }
}

export const usage = (message: string): CliError => new CliError(message, 'usage', 2);

const SECRET = /sl_(pat|plk)_[A-Za-z0-9]+/g;

/** Whatever is printed goes through here: a token never reaches a terminal or a log. */
export function redact(text: string): string {
  return text.replace(SECRET, 'sl_$1_[hidden]');
}

const CONTROL = /[\x00-\x08\x0b-\x1f\x7f-\x9f]/g;
const hex = (character: string): string => character.charCodeAt(0).toString(16).padStart(2, '0');

/**
 * Text meant for a terminal: a control character (an escape sequence a
 * server, a file name or a schema could carry) is shown, never sent.
 */
export function visible(text: string): string {
  return text.replace(CONTROL, (character) => '\\x' + hex(character));
}

/** The same for JSON output: what JSON.stringify leaves raw (DEL, C1) becomes a \u escape, so the output stays valid JSON. */
export function jsonVisible(json: string): string {
  return json.replace(/[\x7f-\x9f]/g, (character) => '\\u00' + hex(character));
}

// --- Arguments ---------------------------------------------------------------

const VALUE_FLAGS = new Set(['path', 'api-url', 'output', 'name']);
const BOOLEAN_FLAGS = new Set([
  'json', 'help', 'version', 'yes', 'prune', 'clean', 'token-stdin', 'allow-http', 'with-data',
  'allow-destructive', 'allow-code', 'allow-security', 'accept-source-changes', 'no-verify-jwt'
]);

export interface Arguments {
  positional: string[];
  flags: Record<string, string | boolean>;
}

export function parseArguments(argv: string[]): Arguments {
  const positional: string[] = [];
  const flags: Record<string, string | boolean> = {};

  for (let i = 0; i < argv.length; i++) {
    const argument = argv[i];

    if (argument === '-h') {
      flags.help = true;
    } else if (argument.startsWith('--')) {
      const equals = argument.indexOf('=');
      const name = argument.slice(2, equals === -1 ? undefined : equals);

      if (BOOLEAN_FLAGS.has(name) && equals === -1) {
        flags[name] = true;
      } else if (VALUE_FLAGS.has(name)) {
        const value = equals === -1 ? argv[++i] : argument.slice(equals + 1);
        if (value === undefined || value === '') {
          throw usage(`Option --${name} needs a value.`);
        }
        flags[name] = value;
      } else {
        // The name only: a mistyped `--token=...` must not be echoed.
        throw usage(`Unknown option --${name.replace(/[^a-z0-9-]/gi, '').slice(0, 30)}.`);
      }
    } else if (argument.startsWith('-') && argument !== '-') {
      throw usage('Unknown option.');
    } else {
      positional.push(argument);
    }
  }

  return { positional, flags };
}

// --- Files -------------------------------------------------------------------

export interface Credentials {
  apiUrl: string;
  token: string;
}

export interface Link {
  apiUrl?: string;
  projectRef?: string;
}

export function configDirectory(io: Io): string {
  if (io.env.SUPABASE_LARAVEL_CONFIG_DIR) {
    return io.env.SUPABASE_LARAVEL_CONFIG_DIR;
  }
  if (io.platform === 'win32' && io.env.APPDATA) {
    return join(io.env.APPDATA, 'supabase-laravel');
  }
  return join(io.env.XDG_CONFIG_HOME || join(io.env.HOME || homedir(), '.config'), 'supabase-laravel');
}

export const credentialsPath = (io: Io): string => join(configDirectory(io), 'credentials.json');
export const linkPath = (io: Io): string => join(io.cwd, '.supabase-laravel', 'config.json');

function readJson(path: string): Record<string, unknown> | null {
  if (!existsSync(path)) {
    return null;
  }
  try {
    const parsed: unknown = JSON.parse(readFileSync(path, 'utf8'));
    return parsed !== null && typeof parsed === 'object' ? (parsed as Record<string, unknown>) : null;
  } catch {
    return null;
  }
}

export function readCredentials(io: Io): Credentials | null {
  const stored = readJson(credentialsPath(io));
  const storedUrl = typeof stored?.apiUrl === 'string' ? stored.apiUrl : '';
  const storedToken = typeof stored?.token === 'string' ? stored.token : '';
  // The environment is checked like --api-url is: https, no credentials in the URL.
  const apiUrl = io.env.SUPABASE_LARAVEL_API_URL
    ? normalizeApiUrl(io.env.SUPABASE_LARAVEL_API_URL, io.env.SUPABASE_LARAVEL_ALLOW_HTTP === '1')
    : storedUrl;
  // The saved token only ever goes to the API it was saved for: another URL
  // given by the environment needs a token given by the environment too.
  if (!io.env.SUPABASE_LARAVEL_TOKEN && storedToken !== '' && apiUrl !== storedUrl) {
    throw new CliError('SUPABASE_LARAVEL_API_URL is not the API the saved token is for: set SUPABASE_LARAVEL_TOKEN as well.', 'token_required');
  }
  const token = io.env.SUPABASE_LARAVEL_TOKEN || storedToken;

  return token && apiUrl ? { apiUrl, token } : null;
}

/** Readable by its owner only (0600, in a 0700 folder); the mode is set again on an existing file. */
export function writeCredentials(io: Io, credentials: Credentials): string {
  const path = credentialsPath(io);
  mkdirSync(dirname(path), { recursive: true, mode: 0o700 });
  writeFileSync(path, JSON.stringify(credentials, null, 2) + '\n', { mode: 0o600 });
  chmodSync(path, 0o600);
  return path;
}

export function deleteCredentials(io: Io): boolean {
  const path = credentialsPath(io);
  const existed = existsSync(path);
  rmSync(path, { force: true });
  return existed;
}

export function readLink(io: Io): Link {
  const stored = readJson(linkPath(io)) ?? {};
  return {
    apiUrl: typeof stored.apiUrl === 'string' ? stored.apiUrl : undefined,
    projectRef: typeof stored.projectRef === 'string' ? stored.projectRef : undefined
  };
}

/** No secret ever goes in this file: it is meant to be committed. */
export function writeLink(io: Io, link: Link): string {
  const path = linkPath(io);
  mkdirSync(dirname(path), { recursive: true });
  writeFileSync(path, JSON.stringify(link, null, 2) + '\n');
  return path;
}

/** `https://host[/base]`, without a trailing slash; plain http only for this machine unless asked. */
export function normalizeApiUrl(value: string, allowHttp: boolean): string {
  let url: URL;
  try {
    url = new URL(value);
  } catch {
    throw usage('The API URL is not a valid URL (example: https://api.example.com).');
  }
  if (url.username || url.password || url.search || url.hash) {
    throw usage('The API URL must not carry credentials, a query or a fragment.');
  }
  const local = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname) || url.hostname.endsWith('.localhost') || url.hostname.endsWith('.test');
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && (local || allowHttp))) {
    throw usage('The API URL must use https (plain http is accepted for localhost, or with --allow-http).');
  }
  return url.origin + url.pathname.replace(/\/+$/, '');
}

const SCHEMA_FILE = /^[A-Za-z0-9_][A-Za-z0-9_.-]*(\/[A-Za-z0-9_][A-Za-z0-9_.-]*)*\.sql$/;

/** A path the server (or a folder) gave: relative, inside the folder, a `.sql` file. */
export function safeSchemaPath(path: string): boolean {
  return path.length <= 200 && SCHEMA_FILE.test(path) && !path.includes('..');
}

export interface SchemaFile {
  path: string;
  sql: string;
}

export function readSchemaFiles(directory: string): SchemaFile[] {
  if (!existsSync(directory)) {
    throw new CliError(`No schema directory ${directory}: run \`supabase-laravel db dump\` first.`, 'schema_files_missing');
  }
  const files: SchemaFile[] = [];
  const walk = (folder: string, prefix: string): void => {
    for (const entry of readdirSync(folder, { withFileTypes: true })) {
      const relative = prefix + entry.name;
      if (entry.isDirectory()) {
        walk(join(folder, entry.name), relative + '/');
      } else if (entry.isFile() && entry.name.toLowerCase().endsWith('.sql')) {
        if (!safeSchemaPath(relative)) {
          throw new CliError(`Schema file ${relative}: only letters, digits, "_", "-" and "." in names.`, 'invalid_file_name');
        }
        files.push({ path: relative, sql: readFileSync(join(folder, entry.name), 'utf8') });
      }
    }
  };
  walk(directory, '');
  if (files.length === 0) {
    throw new CliError(`No .sql file in ${directory}.`, 'schema_files_missing');
  }
  return files.sort((a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0));
}

// --- Edge functions ------------------------------------------------------------

/** Same rule as the API: letters, digits, "-" and "_", not starting with "_" ("main" is refused there). */
export const FUNCTION_NAME = /^[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/;

/** The extensions the API accepts in a deployment (config functions.extensions). */
export const FUNCTION_EXTENSIONS = ['ts', 'tsx', 'js', 'jsx', 'mjs', 'cjs', 'json', 'jsonc', 'md', 'txt', 'html', 'css', 'sql', 'toml', 'yaml', 'yml', 'csv', 'svg'];

const FUNCTION_SEGMENT = /^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/;

export interface FunctionFile {
  path: string;
  content: string;
}

/**
 * The files of one function folder (supabase/functions/<name>), as the API
 * takes them: relative paths, text files of an accepted extension. Hidden
 * files, node_modules and symbolic links are left out (a link could point
 * anywhere); a name the API would refuse stops the deployment.
 */
export function readFunctionFiles(directory: string): { files: FunctionFile[]; skipped: string[] } {
  if (!existsSync(directory) || isLink(directory) || !lstatSync(directory).isDirectory()) {
    throw new CliError(`No function folder ${directory}: create it with \`supabase-laravel functions new <name>\`.`, 'function_missing');
  }
  const files: FunctionFile[] = [];
  const skipped: string[] = [];
  const walk = (folder: string, prefix: string): void => {
    for (const entry of readdirSync(folder, { withFileTypes: true })) {
      const relative = prefix + entry.name;
      if (entry.name.startsWith('.') || entry.name === 'node_modules') {
        continue;
      }
      if (!entry.isDirectory() && !entry.isFile()) {
        skipped.push(relative);
        continue;
      }
      if (!FUNCTION_SEGMENT.test(entry.name)) {
        throw new CliError(`Function file ${relative}: only letters, digits, "_", "-" and "." in names.`, 'invalid_file_name');
      }
      const extension = entry.name.includes('.') ? (entry.name.split('.').pop() ?? '').toLowerCase() : '';
      if (entry.isDirectory()) {
        walk(join(folder, entry.name), relative + '/');
      } else if (FUNCTION_EXTENSIONS.includes(extension)) {
        files.push({ path: relative, content: readFileSync(join(folder, entry.name), 'utf8') });
      } else {
        skipped.push(relative);
      }
    }
  };
  walk(directory, '');
  return { files: files.sort((a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0)), skipped };
}

/** The folders of a functions directory that are functions (not `_shared` and the like). */
export function functionFolders(directory: string): string[] {
  if (!existsSync(directory)) {
    return [];
  }
  return readdirSync(directory, { withFileTypes: true })
    .filter((entry) => entry.isDirectory() && FUNCTION_NAME.test(entry.name) && entry.name !== 'main')
    .map((entry) => entry.name)
    .sort();
}

/** Writes <directory>/<name>/index.ts from a template; never over an existing folder, never through a link. */
export function writeNewFunction(directory: string, name: string, source: string): string {
  const folder = join(directory, name);
  for (const path of [directory, folder]) {
    if (isLink(path)) {
      throw new CliError(`${path} is a symbolic link: nothing was written.`, 'symbolic_link');
    }
  }
  if (existsSync(folder)) {
    throw new CliError(`${folder} already exists: nothing was written.`, 'function_exists');
  }
  mkdirSync(folder, { recursive: true });
  const file = join(folder, 'index.ts');
  writeFileSync(file, source);
  return file;
}

/** Is the path a symbolic link (or a junction)? False when nothing is there. */
function isLink(path: string): boolean {
  try {
    return lstatSync(path).isSymbolicLink();
  } catch {
    return false;
  }
}

/**
 * Writes a dump. Nothing is written through a symbolic link: neither the
 * folder, nor a folder inside it, nor a file may be one (a cloned repository
 * could point them anywhere). A file of `tables/` the dump does not have (a table that is
 * gone, or one written by hand and not pushed yet) is reported, and only
 * removed when `clean` is asked for.
 */
export function writeSchemaFiles(directory: string, files: SchemaFile[], clean = false): { written: number; stale: string[]; removed: number } {
  for (const file of files) {
    if (typeof file.path !== 'string' || typeof file.sql !== 'string' || !safeSchemaPath(file.path)) {
      throw new CliError('The server sent a schema file with an unsafe name: nothing was written.', 'invalid_file_name');
    }
  }
  const guarded = new Set<string>([directory, join(directory, 'tables')]);
  for (const file of files) {
    const parts = file.path.split('/');
    for (let depth = 1; depth <= parts.length; depth++) {
      guarded.add(join(directory, ...parts.slice(0, depth)));
    }
  }
  for (const path of guarded) {
    if (isLink(path)) {
      throw new CliError(`${path} is a symbolic link: nothing was written.`, 'symbolic_link');
    }
  }
  const kept = new Set(files.map((file) => file.path));
  let removed = 0;
  const stale: string[] = [];
  const tables = join(directory, 'tables');
  if (existsSync(tables)) {
    for (const entry of readdirSync(tables, { withFileTypes: true })) {
      if (entry.isFile() && entry.name.endsWith('.sql') && !kept.has('tables/' + entry.name)) {
        stale.push('tables/' + entry.name);
        if (clean) {
          rmSync(join(tables, entry.name), { force: true });
          removed++;
        }
      }
    }
  }
  for (const file of files) {
    const target = join(directory, ...file.path.split('/'));
    mkdirSync(dirname(target), { recursive: true });
    writeFileSync(target, file.sql);
  }
  return { written: files.length, stale, removed };
}

// --- HTTP --------------------------------------------------------------------

export class Api {
  constructor(
    private readonly io: Io,
    private readonly credentials: Credentials
  ) {}

  get origin(): string {
    return this.credentials.apiUrl;
  }

  get platformKey(): boolean {
    return this.credentials.token.startsWith('sl_plk_');
  }

  async request<T = unknown>(method: string, path: string, body?: unknown): Promise<T> {
    let response: Response;
    try {
      response = await this.io.fetch(this.credentials.apiUrl + path, {
        method,
        headers: {
          Accept: 'application/json',
          Authorization: 'Bearer ' + this.credentials.token,
          'User-Agent': 'supabase-laravel-cli',
          ...(body === undefined ? {} : { 'Content-Type': 'application/json' })
        },
        body: body === undefined ? undefined : JSON.stringify(body),
        // A redirect would carry the token to another host.
        redirect: 'error'
      });
    } catch {
      throw new CliError(`Could not reach ${this.credentials.apiUrl}.`, 'network_error');
    }

    const text = await response.text().catch(() => '');
    let payload: Record<string, unknown> = {};
    try {
      const parsed: unknown = text === '' ? {} : JSON.parse(text);
      payload = parsed !== null && typeof parsed === 'object' ? (parsed as Record<string, unknown>) : {};
    } catch {
      payload = {};
    }

    if (!response.ok) {
      const code = String(payload.code && typeof payload.code === 'string' && !/^\d|^PGRST/.test(payload.code) ? payload.code : payload.error ?? 'http_' + response.status);
      const scope = typeof payload.required_scope === 'string' ? ` (scope needed: ${payload.required_scope})` : '';
      const message = typeof payload.message === 'string' && payload.message !== '' ? payload.message : `The API answered ${response.status}.`;
      throw new CliError(visible(message.split('\n')[0].slice(0, 500) + scope), visible(code));
    }

    return (payload.data ?? payload) as T;
  }
}
