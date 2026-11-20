/**
 * Typed errors. Nothing in the client rejects for an HTTP failure: every
 * method resolves to `{ data, error }` and `error` is one of these.
 */

export class ApiError extends Error {
  override name = 'ApiError';

  constructor(
    message: string,
    /** HTTP status; 0 when the server could not be reached. */
    public readonly status: number,
    /** Machine code: `invalid_grant`, `PGRST116`, `not_found`, `network_error`... */
    public readonly code: string,
    public readonly hint: string | null = null,
    /** Field errors (`{ email: ['...'] }`), PostgREST details or any extra body. */
    public readonly details: unknown = null
  ) {
    super(message);
  }

  toJSON(): Record<string, unknown> {
    return { name: this.name, message: this.message, status: this.status, code: this.code, hint: this.hint, details: this.details };
  }
}

export class AuthError extends ApiError {
  override name = 'AuthError';
}

/** PostgREST-shaped error of /rest/v1 (`code`, `message`, `details`, `hint`). */
export class RestError extends ApiError {
  override name = 'RestError';
}

export class StorageError extends ApiError {
  override name = 'StorageError';
}

export class RealtimeError extends ApiError {
  override name = 'RealtimeError';
}

export class GraphQLRequestError extends ApiError {
  override name = 'GraphQLRequestError';
}

export class PaymentError extends ApiError {
  override name = 'PaymentError';
}

export class SyncError extends ApiError {
  override name = 'SyncError';
}

export type ErrorClass<E extends ApiError> = new (message: string, status: number, code: string, hint?: string | null, details?: unknown) => E;

export interface ErrorMapping {
  /** Code used when the body carries none. */
  fallbackCode?: (status: number) => string;
}

const isRecord = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value);

const isFieldErrors = (value: unknown): value is Record<string, string[]> =>
  isRecord(value) && Object.values(value).every((messages) => Array.isArray(messages));

/**
 * Builds the typed error of a failed response. Understands the shapes of
 * the platform: `{message, code}` (auth), flags of the gates
 * (`aal_required`, `reauthentication_required`, `session_expired`,
 * `otp_required`), Laravel validation `{message, errors}`, PostgREST
 * `{code, message, details, hint}`, Storage `{statusCode, error, message}`.
 */
export function errorFromBody<E extends ApiError>(Type: ErrorClass<E>, status: number, body: unknown, mapping: ErrorMapping = {}): E {
  const record = isRecord(body) ? body : {};
  const message =
    typeof record['message'] === 'string' && record['message'] !== ''
      ? record['message']
      : typeof record['error'] === 'string' && record['error'] !== ''
        ? record['error']
        : typeof body === 'string' && body !== ''
          ? body
          : `Request failed with status ${status}`;

  const fields = isFieldErrors(record['errors']) ? record['errors'] : null;
  const hint = typeof record['hint'] === 'string' ? record['hint'] : null;
  const details = fields ?? record['details'] ?? null;

  return new Type(message, status, codeOf(status, record, fields !== null, mapping), hint, details);
}

function codeOf(status: number, body: Record<string, unknown>, hasFields: boolean, mapping: ErrorMapping): string {
  if (typeof body['code'] === 'string' && body['code'] !== '') {
    return body['code'];
  }
  if (body['aal_required']) {
    return 'aal2_required';
  }
  if (body['reauthentication_required'] === true) {
    return 'reauthentication_required';
  }
  if (body['session_expired'] === true) {
    return 'session_expired';
  }
  if (body['otp_required'] === true) {
    return 'mfa_required';
  }
  // Storage: `{ statusCode: '404', error: 'not_found' }`.
  if (typeof body['error'] === 'string' && typeof body['message'] === 'string') {
    return body['error'];
  }
  if (status === 401) {
    return 'session_expired';
  }
  if (status === 422 && hasFields) {
    return 'validation_failed';
  }
  return mapping.fallbackCode ? mapping.fallbackCode(status) : 'http_error';
}

export function networkFailure<E extends ApiError>(Type: ErrorClass<E>, cause: unknown): E {
  const message = cause instanceof Error ? cause.message : String(cause);
  const aborted = cause instanceof Error && cause.name === 'AbortError';
  return new Type(aborted ? 'The request was aborted.' : message, 0, aborted ? 'aborted' : 'network_error');
}

/** Wraps an unexpected exception into the error class of the caller. */
export function unknownFailure<E extends ApiError>(Type: ErrorClass<E>, cause: unknown): E {
  if (cause instanceof ApiError) {
    return cause as E;
  }
  return networkFailure(Type, cause);
}
