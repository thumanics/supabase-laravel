import { ApiError, ErrorClass, ErrorMapping, errorFromBody, networkFailure } from './errors.js';

export type FetchLike = (input: string, init?: RequestInit) => Promise<Response>;

export type QueryValue = string | number | boolean | null | undefined;

/** What every service needs to talk to the API. */
export interface ClientContext {
  fetch: FetchLike;
  /** Headers of every request: `apikey`, extra headers, `Authorization` of the session. */
  headers(): Promise<Record<string, string>>;
}

export interface RequestOptions {
  method?: string;
  headers?: Record<string, string>;
  query?: Record<string, QueryValue> | string;
  json?: unknown;
  body?: BodyInit | null;
  signal?: AbortSignal;
  /** Skip the session headers (public endpoints, signed URLs). */
  anonymous?: boolean;
}

export function buildQuery(query: Record<string, QueryValue> | string | undefined): string {
  if (!query) {
    return '';
  }
  if (typeof query === 'string') {
    return query === '' ? '' : `?${query.replace(/^\?/, '')}`;
  }
  const parts = Object.entries(query)
    .filter(([, value]) => value !== undefined && value !== null)
    .map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(String(value))}`);
  return parts.length ? `?${parts.join('&')}` : '';
}

export function joinUrl(base: string, path: string): string {
  return `${base.replace(/\/+$/, '')}/${path.replace(/^\/+/, '')}`;
}

export async function readBody(response: Response): Promise<unknown> {
  const text = await response.text().catch(() => '');
  if (text === '') {
    return null;
  }
  try {
    return JSON.parse(text);
  } catch {
    return text;
  }
}

/**
 * Sends a request and resolves to the response; throws an `ApiError` of the
 * given class when the server cannot be reached or answers with an error.
 */
export class Transport<E extends ApiError> {
  constructor(
    private readonly context: ClientContext,
    private readonly Type: ErrorClass<E>,
    private readonly mapping: ErrorMapping = {}
  ) {}

  async raw(url: string, options: RequestOptions = {}): Promise<Response> {
    const headers: Record<string, string> = {
      Accept: 'application/json',
      ...(options.anonymous ? {} : await this.context.headers()),
      ...options.headers
    };
    let body: BodyInit | null | undefined = options.body;
    if (options.json !== undefined) {
      body = JSON.stringify(options.json);
      headers['Content-Type'] ??= 'application/json';
    }

    let response: Response;
    try {
      response = await this.context.fetch(url + buildQuery(options.query), {
        method: options.method ?? 'GET',
        headers,
        body: body ?? undefined,
        signal: options.signal
      });
    } catch (cause) {
      throw networkFailure(this.Type, cause);
    }

    if (!response.ok) {
      throw errorFromBody(this.Type, response.status, await readBody(response), this.mapping);
    }
    return response;
  }

  async json<T>(url: string, options: RequestOptions = {}): Promise<T> {
    const response = await this.raw(url, options);
    return (await readBody(response)) as T;
  }
}

/** Runs a call and turns a thrown `ApiError` into `{ data: null, error }`. */
export async function attempt<T, E extends ApiError>(Type: ErrorClass<E>, run: () => Promise<T>): Promise<{ data: T; error: null } | { data: null; error: E }> {
  try {
    return { data: await run(), error: null };
  } catch (cause) {
    if (cause instanceof ApiError) {
      return { data: null, error: cause as E };
    }
    return { data: null, error: networkFailure(Type, cause) };
  }
}

export function resolveFetch(custom?: FetchLike): FetchLike {
  if (custom) {
    return custom;
  }
  if (typeof globalThis.fetch !== 'function') {
    throw new Error('No fetch implementation found: pass `fetch` in the options (Node 18+ and browsers have one).');
  }
  return (input, init) => globalThis.fetch(input, init);
}

export function base64Encode(value: string): string {
  const bytes = new TextEncoder().encode(value);
  let binary = '';
  for (const byte of bytes) {
    binary += String.fromCharCode(byte);
  }
  return btoa(binary);
}

export const sleep = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms));
