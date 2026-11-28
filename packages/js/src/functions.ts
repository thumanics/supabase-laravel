import { ApiError } from './errors.js';
import { ClientContext, joinUrl } from './http.js';

/**
 * Error of `functions.invoke`, as in supabase-js: `context` is the Response
 * when there is one (read its body for what the function said).
 */
export class FunctionsError extends ApiError {
  override name = 'FunctionsError';

  constructor(
    message: string,
    status: number,
    code: string,
    /** The Response of the function or of the relay; null when nothing came back. */
    public readonly context: Response | null = null
  ) {
    super(message, status, code);
  }
}

/** The request never reached the API (network, abort). */
export class FunctionsFetchError extends FunctionsError {
  override name = 'FunctionsFetchError';
}

/**
 * The API refused or could not relay the call (`x-relay-error: true`): no
 * runtime, unknown function, caller refused by verify_jwt, runtime down.
 * `code`: functions_disabled, function_not_found, unauthorized,
 * functions_unreachable, functions_timeout...
 */
export class FunctionsRelayError extends FunctionsError {
  override name = 'FunctionsRelayError';
}

/** The function itself answered a non-2xx status. */
export class FunctionsHttpError extends FunctionsError {
  override name = 'FunctionsHttpError';
}

export type FunctionMethod = 'POST' | 'GET' | 'PUT' | 'PATCH' | 'DELETE' | 'OPTIONS' | 'HEAD';

export type FunctionBody = string | Blob | ArrayBuffer | ArrayBufferView | FormData | URLSearchParams | ReadableStream<Uint8Array> | Record<string, unknown> | unknown[];

export interface FunctionInvokeOptions {
  /** Added to (and over) the headers of the client: apikey and the session's Authorization. */
  headers?: Record<string, string>;
  /** Default POST. */
  method?: FunctionMethod;
  /**
   * A string (text/plain), a Blob / ArrayBuffer (application/octet-stream),
   * FormData / URLSearchParams / a stream (as they are), anything else as
   * JSON. A Content-Type given in `headers` wins.
   */
  body?: FunctionBody;
  /** Path and query after the name: `/sub/path?x=1`. */
  path?: string;
  signal?: AbortSignal;
}

export type FunctionsResponse<T> = { data: T; error: null; response: Response } | { data: null; error: FunctionsError; response?: Response };

const isBinary = (body: unknown): boolean =>
  (typeof Blob !== 'undefined' && body instanceof Blob) || body instanceof ArrayBuffer || ArrayBuffer.isView(body);

const isPassThrough = (body: unknown): boolean =>
  (typeof FormData !== 'undefined' && body instanceof FormData) ||
  (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) ||
  (typeof ReadableStream !== 'undefined' && body instanceof ReadableStream);

/**
 * `client.functions`: the Edge Functions of the project (/functions/v1).
 *
 * ```ts
 * const { data, error } = await supabase.functions.invoke('hello', { body: { name: 'Ada' } });
 * if (error instanceof FunctionsHttpError) console.log(await error.context?.json());
 * ```
 */
export class FunctionsClient {
  private authorization: string | null = null;

  constructor(
    private readonly url: string,
    private readonly context: ClientContext
  ) {}

  /** A token sent instead of the session's (supabase-js `functions.setAuth`). */
  setAuth(token: string): void {
    this.authorization = `Bearer ${token}`;
  }

  async invoke<T = unknown>(name: string, options: FunctionInvokeOptions = {}): Promise<FunctionsResponse<T>> {
    if (!/^[A-Za-z0-9][A-Za-z0-9_-]{0,62}$/.test(name)) {
      return { data: null, error: new FunctionsError(`"${name}" is not a function name.`, 0, 'invalid_function_name') };
    }

    const method = options.method ?? 'POST';
    const headers: Record<string, string> = { ...(await this.context.headers()) };
    if (this.authorization) {
      headers['Authorization'] = this.authorization;
    }
    const given = options.headers ?? {};
    const typed = Object.keys(given).some((key) => key.toLowerCase() === 'content-type');

    let body: BodyInit | undefined;
    if (options.body !== undefined && method !== 'GET' && method !== 'HEAD') {
      const value = options.body;
      if (typeof value === 'string') {
        body = value;
        if (!typed) headers['Content-Type'] = 'text/plain';
      } else if (isBinary(value)) {
        body = value as BodyInit;
        if (!typed) headers['Content-Type'] = 'application/octet-stream';
      } else if (isPassThrough(value)) {
        body = value as BodyInit;
      } else {
        body = JSON.stringify(value);
        if (!typed) headers['Content-Type'] = 'application/json';
      }
    }
    Object.assign(headers, given);

    const suffix = options.path ? `/${options.path.replace(/^\/+/, '')}` : '';
    let response: Response;
    try {
      response = await this.context.fetch(joinUrl(this.url, encodeURIComponent(name)) + suffix, {
        method,
        headers,
        body,
        signal: options.signal,
        ...(typeof ReadableStream !== 'undefined' && body instanceof ReadableStream ? ({ duplex: 'half' } as RequestInit) : {})
      });
    } catch (cause) {
      const aborted = cause instanceof Error && cause.name === 'AbortError';
      return { data: null, error: new FunctionsFetchError(aborted ? 'The request was aborted.' : 'Failed to send a request to the Edge Function', 0, aborted ? 'aborted' : 'network_error') };
    }

    if (response.headers.get('x-relay-error') === 'true') {
      const payload = (await response.clone().json().catch(() => null)) as { code?: unknown; message?: unknown } | null;
      const code = typeof payload?.code === 'string' ? payload.code : 'relay_error';
      const message = typeof payload?.message === 'string' ? payload.message : 'Relay Error invoking the Edge Function';
      return { data: null, error: new FunctionsRelayError(message, response.status, code, response), response };
    }

    if (!response.ok) {
      return { data: null, error: new FunctionsHttpError('Edge Function returned a non-2xx status code', response.status, `http_${response.status}`, response), response };
    }

    try {
      return { data: (await this.parse(response)) as T, error: null, response };
    } catch (cause) {
      return { data: null, error: new FunctionsError(cause instanceof Error ? cause.message : String(cause), response.status, 'invalid_response', response), response };
    }
  }

  /** As supabase-js: JSON, Blob, FormData, the Response itself for a stream, else text. */
  private async parse(response: Response): Promise<unknown> {
    const type = (response.headers.get('Content-Type') ?? 'text/plain').split(';')[0].trim();
    if (type === 'application/json') {
      const text = await response.text();
      return text === '' ? null : JSON.parse(text);
    }
    if (type === 'application/octet-stream' || type === 'application/pdf') {
      return response.blob();
    }
    if (type === 'text/event-stream') {
      return response;
    }
    if (type === 'multipart/form-data') {
      return response.formData();
    }
    return response.text();
  }
}
