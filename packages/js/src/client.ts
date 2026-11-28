import { AuthClient } from './auth.js';
import { AuthClientOptions, SupportedStorage } from './auth-types.js';
import { AuthError, GraphQLRequestError, PaymentError, RealtimeError, RestError, StorageError, SyncError } from './errors.js';
import { GraphQLClient, GraphQLOptions, GraphQLResponse } from './graphql.js';
import { FunctionsClient } from './functions.js';
import { ClientContext, FetchLike, Transport, joinUrl, resolveFetch } from './http.js';
import { PaymentsClient } from './payments.js';
import { RealtimeChannel, RealtimeChannelOptions, RealtimeClient, RealtimeClientOptions } from './realtime/client.js';
import { createExecutor, createRpc, RestQueryBuilder, RestFilterBuilder, RpcOptions } from './rest.js';
import { StorageClient } from './storage.js';
import { SyncClient } from './sync.js';

// ---- Generated types (`php artisan rest:openapi --types=database.types.ts`) -------

type TablesOf<DB> = DB extends { public: { Tables: infer T } } ? T : never;

/** Names of the tables of a generated `Database` type; `never` for an untyped client. */
export type TableName<DB> = [TablesOf<DB>] extends [never] ? never : keyof TablesOf<DB> & string;
export type TableRow<DB, K extends TableName<DB>> = TablesOf<DB>[K] extends { Row: infer R } ? R : never;
export type TableInsert<DB, K extends TableName<DB>> = TablesOf<DB>[K] extends { Insert: infer I } ? I : never;
export type TableUpdate<DB, K extends TableName<DB>> = TablesOf<DB>[K] extends { Update: infer U } ? U : never;

// ---- Options ---------------------------------------------------------------------

export interface ClientPaths {
  /** Default `/auth/v1`. */
  auth: string;
  /** Default `/rest/v1`. */
  rest: string;
  /** Default `/storage/v1`. */
  storage: string;
  /** Default `/graphql/v1`. */
  graphql: string;
  /** Default `/sync/v1`. */
  sync: string;
  /** Default `/realtime/v1` (the broadcast relay). */
  realtime: string;
  /** Default `/functions/v1` (Edge Functions). */
  functions: string;
  /** Prefix of the application routes (payments, realtime token), default `/api`. */
  api: string;
}

export const DEFAULT_PATHS: ClientPaths = {
  auth: '/auth/v1',
  rest: '/rest/v1',
  storage: '/storage/v1',
  graphql: '/graphql/v1',
  sync: '/sync/v1',
  realtime: '/realtime/v1',
  functions: '/functions/v1',
  api: '/api'
};

export interface ClientOptions {
  /** Project key, sent as the `apikey` header when given. */
  apiKey?: string;
  /** Custom `fetch` (Node < 18, tests, instrumentation). */
  fetch?: FetchLike;
  /** Headers added to every request. */
  headers?: Record<string, string>;
  auth?: Partial<Pick<AuthClientOptions, 'autoRefreshToken' | 'persistSession' | 'refreshMargin' | 'refreshRetryDelay' | 'storageKey' | 'flowType'>> & { storage?: SupportedStorage };
  realtime?: Partial<Pick<RealtimeClientOptions, 'WebSocket' | 'heartbeatIntervalMs' | 'timeout' | 'reconnectAfterMs' | 'channelNames' | 'authorizeDelayMs' | 'retryDelayMs' | 'logger' | 'grant'>>;
  paths?: Partial<ClientPaths>;
}

/**
 * The client of a supabase-laravel project. Build it with `createClient()`:
 *
 * ```ts
 * const supabase = createClient<Database>('https://api.example.com');
 * await supabase.auth.signInWithPassword({ email, password });
 * const { data, error } = await supabase.from('notes').select('*').eq('done', false);
 * ```
 */
export class SupabaseLaravelClient<DB = unknown> {
  readonly auth: AuthClient;
  readonly storage: StorageClient;
  readonly payments: PaymentsClient;
  readonly sync: SyncClient;
  /** Edge Functions: `functions.invoke(name, { body, headers, method })`. */
  readonly functions: FunctionsClient;
  readonly url: string;

  private readonly executor: ReturnType<typeof createExecutor>;
  private readonly graphqlClient: GraphQLClient;
  private readonly context: ClientContext;
  private readonly paths: ClientPaths;
  private readonly options: ClientOptions;
  private realtimeClient: RealtimeClient | null = null;

  constructor(url: string, options: ClientOptions = {}) {
    if (!url) {
      throw new Error('createClient needs the base URL of the API.');
    }
    this.url = url.replace(/\/+$/, '');
    this.options = options;
    this.paths = { ...DEFAULT_PATHS, ...options.paths };
    const fetchImpl = resolveFetch(options.fetch);
    const base = (path: string): string => joinUrl(this.url, path);
    const staticHeaders = { ...(options.apiKey ? { apikey: options.apiKey } : {}), ...options.headers };

    this.auth = new AuthClient({
      url: base(this.paths.auth),
      fetch: fetchImpl,
      headers: options.headers,
      apiKey: options.apiKey,
      ...options.auth
    });

    // Every other service signs its requests with the session of the auth client.
    this.context = {
      fetch: fetchImpl,
      headers: async () => {
        const token = await this.auth.getAccessToken();
        return { ...staticHeaders, ...(token ? { Authorization: `Bearer ${token}` } : {}) };
      }
    };

    this.executor = createExecutor(base(this.paths.rest), new Transport(this.context, RestError, { fallbackCode: (status) => `PT${status}` }));
    this.storage = new StorageClient(base(this.paths.storage), new Transport(this.context, StorageError));
    this.graphqlClient = new GraphQLClient(base(this.paths.graphql), new Transport(this.context, GraphQLRequestError));
    this.payments = new PaymentsClient(base(`${this.paths.api}/payments`), new Transport(this.context, PaymentError));
    this.sync = new SyncClient(base(this.paths.sync), new Transport(this.context, SyncError));
    this.functions = new FunctionsClient(base(this.paths.functions), this.context);
  }

  /** A table of the generated `Database` (typed rows), or any table name / explicit row type. */
  from<K extends TableName<DB>>(table: K): RestQueryBuilder<TableRow<DB, K>, TableInsert<DB, K>, TableUpdate<DB, K>>;
  from<T = Record<string, unknown>>(table: string): RestQueryBuilder<T>;
  from(table: string): RestQueryBuilder<unknown, unknown, unknown> {
    return new RestQueryBuilder<unknown, unknown, unknown>(table, this.executor);
  }

  /**
   * `POST /rest/v1/rpc/{fn}`. The platform serves the virtual
   * `match_{table}` similarity functions of tables with a `vector` column
   * (see packages/rest); filters, `select`, `range`... chain after it.
   */
  rpc<T = Record<string, unknown>>(fn: string, args: Record<string, unknown> = {}, options: RpcOptions = {}): RestFilterBuilder<T, T[]> {
    return createRpc<T>(fn, args, options, this.executor);
  }

  /** `POST /graphql/v1`; resolves `{ data, errors, error }`. */
  graphql<T = Record<string, unknown>>(query: string, variables: Record<string, unknown> = {}, options: GraphQLOptions = {}): Promise<GraphQLResponse<T>> {
    return this.graphqlClient.query<T>(query, variables, options);
  }

  /** The realtime client (created on first use). */
  get realtime(): RealtimeClient {
    if (!this.realtimeClient) {
      const auth = this.auth;
      const apiBase = joinUrl(this.url, this.paths.api);
      this.realtimeClient = new RealtimeClient({
        grantUrl: `${apiBase}/broadcasting/phoenix`,
        relayUrl: joinUrl(this.url, this.paths.realtime),
        transport: new Transport(this.context, RealtimeError),
        auth: {
          userId: () => auth.peek()?.user?.id ?? null,
          onChange: (callback) => {
            const { data } = auth.onAuthStateChange((_event, session) => callback(session !== null));
            return () => data.subscription.unsubscribe();
          }
        },
        ...this.options.realtime
      });
    }
    return this.realtimeClient;
  }

  /** `supabase.channel(name)`: a room (presence, messages), or `{ kind: 'private' }` for events broadcast by the API. */
  channel(name: string, options: RealtimeChannelOptions = {}): RealtimeChannel {
    return this.realtime.channel(name, options);
  }

  getChannels(): RealtimeChannel[] {
    return this.realtimeClient?.getChannels() ?? [];
  }

  removeChannel(channel: RealtimeChannel): Promise<void> {
    return this.realtime.removeChannel(channel);
  }

  removeAllChannels(): Promise<void> {
    return this.realtimeClient ? this.realtimeClient.removeAllChannels() : Promise.resolve();
  }
}

/** Creates the client. `anonKeyOrOptions` is the project key (string, optional here) or the options. */
export function createClient<DB = unknown>(url: string, anonKeyOrOptions?: string | ClientOptions, options: ClientOptions = {}): SupabaseLaravelClient<DB> {
  const merged: ClientOptions = typeof anonKeyOrOptions === 'string' ? { ...options, apiKey: anonKeyOrOptions } : { ...anonKeyOrOptions, ...options };
  return new SupabaseLaravelClient<DB>(url, merged);
}

export { AuthError };
