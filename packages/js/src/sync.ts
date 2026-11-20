import { SyncError } from './errors.js';
import { Transport, attempt, joinUrl } from './http.js';

export type SyncResult<T> = { data: T; error: null } | { data: null; error: SyncError };

/** A change a client wants to apply (see packages/sync, `PushPayload`). */
export interface SyncMutation {
  id: string;
  kind: string;
  table: string;
  key?: unknown;
  changes?: Record<string, unknown>;
  base?: Record<string, unknown>;
  values?: Record<string, unknown>;
  scope?: unknown;
}

/**
 * Thin client of /sync/v1 (offline-first replication): `pull` reads the
 * change journal from a cursor, `push` sends a batch of mutations. The
 * payloads are passed through: the queue, conflict policy and local store
 * are the application's (the Angular app has one in `core/offline`).
 */
export class SyncClient {
  constructor(
    private readonly url: string,
    private readonly transport: Transport<SyncError>
  ) {}

  /** Changes of `tables` since `cursor` (omit it for a first full pull). */
  pull<T = Record<string, unknown>>(tables: string[], options: { cursor?: string | null; limit?: number } = {}): Promise<SyncResult<T>> {
    return attempt(SyncError, () =>
      this.transport.json<T>(joinUrl(this.url, 'pull'), { query: { tables: tables.join(','), cursor: options.cursor ?? undefined, limit: options.limit } })
    );
  }

  /** Ids of the rows the caller may see (to drop what is no longer visible). */
  visible<T = Record<string, unknown>>(tables: string[]): Promise<SyncResult<T>> {
    return attempt(SyncError, () => this.transport.json<T>(joinUrl(this.url, 'visible'), { query: { tables: tables.join(',') } }));
  }

  /** One outcome per mutation; a failure of the call means none was kept. */
  push<T = Record<string, unknown>>(mutations: SyncMutation[], user: unknown): Promise<SyncResult<T>> {
    return attempt(SyncError, () => this.transport.json<T>(joinUrl(this.url, 'push'), { method: 'POST', json: { mutations, user } }));
  }

  /** Reserves blocks of ids for rows created offline. */
  reserve<T = Record<string, unknown>>(body: Record<string, unknown>): Promise<SyncResult<T>> {
    return attempt(SyncError, () => this.transport.json<T>(joinUrl(this.url, 'reserve'), { method: 'POST', json: body }));
  }
}
