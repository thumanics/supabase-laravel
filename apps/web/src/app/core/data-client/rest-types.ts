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
