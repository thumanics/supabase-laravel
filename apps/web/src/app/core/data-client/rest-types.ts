/** Error returned by /rest/v1, in the PostgREST shape. */
export interface RestError {
  code: string;
  message: string;
  details: string | null;
  hint: string | null;
}

/** Outcome of a request: never thrown, always returned (supabase-js style). */
export interface RestResponse<T> {
  data: T | null;
  error: RestError | null;
  count: number | null;
  status: number;
  /**
   * Present when the answer is the local copy of an earlier one (the network
   * was unreachable): when the server gave it, and whether that is older than
   * the maximum offline duration.
   */
  fromCache?: { fetchedAt: number; stale: boolean };
  /**
   * The write was not sent: it was applied to the local copy and queued in the
   * outbox (no network), and will be sent when the server is reachable. The
   * answer is otherwise shaped like the server's.
   */
  queued?: boolean;
}

export type RestListResponse<T> = RestResponse<T[]>;

export type RestMethod = 'GET' | 'HEAD' | 'POST' | 'PATCH' | 'DELETE';

/** What a builder hands to the transport. */
export interface RestRequest {
  method: RestMethod;
  table: string;
  query: string;
  headers: Record<string, string>;
  body?: unknown;
}
