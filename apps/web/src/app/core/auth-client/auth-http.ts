import { HttpErrorResponse } from '@angular/common/http';
import { EmptyError, Observable, firstValueFrom } from 'rxjs';
import { AuthError, AuthResult } from './auth-client.types';

interface ApiErrorBody {
  message?: unknown;
  code?: unknown;
  errors?: unknown;
  aal_required?: unknown;
  reauthentication_required?: unknown;
  session_expired?: unknown;
  otp_required?: unknown;
}

/**
 * Turn an HTTP failure into an AuthError. packages/auth answers
 * `{message, code}`; the gates answer flags (`aal_required`,
 * `reauthentication_required`, `session_expired`, `otp_required`) that are
 * mapped to machine codes; Laravel validation answers `{message, errors}`.
 */
export function toAuthError(error: unknown): AuthError {
  if (error instanceof AuthError) {
    return error;
  }

  if (error instanceof EmptyError) {
    // The ErrorInterceptor swallowed the response (expired session or OTP
    // page redirect): the app is already leaving the page.
    return new AuthError('The session is no longer usable.', 401, 'session_expired');
  }

  if (!(error instanceof HttpErrorResponse)) {
    return new AuthError(String(error), 0, 'unknown');
  }

  const body: ApiErrorBody = typeof error.error === 'object' && error.error !== null ? (error.error as ApiErrorBody) : {};
  const message = typeof body.message === 'string' ? body.message : error.message;
  const details = isFieldErrors(body.errors) ? body.errors : null;

  return new AuthError(message, error.status, errorCode(error.status, body, details !== null), details);
}

function errorCode(status: number, body: ApiErrorBody, hasDetails: boolean): string {
  if (typeof body.code === 'string' && body.code !== '') {
    return body.code;
  }
  if (body.aal_required) {
    return 'aal2_required';
  }
  if (body.reauthentication_required === true) {
    return 'reauthentication_required';
  }
  if (body.session_expired === true || status === 401) {
    return 'session_expired';
  }
  if (body.otp_required === true) {
    return 'mfa_required';
  }
  if (status === 422 && hasDetails) {
    return 'validation_failed';
  }
  if (status === 0) {
    return 'network_error';
  }
  return 'http_error';
}

function isFieldErrors(value: unknown): value is Record<string, string[]> {
  return (
    typeof value === 'object' &&
    value !== null &&
    Object.values(value).every((messages) => Array.isArray(messages))
  );
}

/** Resolve an HTTP call to `{ data, error }`; never rejects. */
export async function runAuthRequest<T, R = T>(request: Observable<T>, map?: (value: T) => R): Promise<AuthResult<R>> {
  try {
    const value = await firstValueFrom(request);
    return { data: map ? map(value) : (value as unknown as R), error: null };
  } catch (error) {
    return { data: null, error: toAuthError(error) };
  }
}
