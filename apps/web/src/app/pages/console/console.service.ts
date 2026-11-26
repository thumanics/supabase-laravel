import { HttpBackend, HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable, InjectionToken, inject, signal } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { Observable, firstValueFrom } from 'rxjs';
import { environment } from 'src/environments/environment';

/** Base of the platform management API: the API origin + `/platform/v1` (console host only). */
export const CONSOLE_API_URL = new InjectionToken<string>('CONSOLE_API_URL', {
  providedIn: 'root',
  factory: () => `${environment.apiUrl.replace(/\/api\/?$/, '')}/platform/v1`
});

export interface ConsoleError {
  status: number;
  code: string;
  message: string;
}

export interface ConsoleResult<T> {
  data: T | null;
  error: ConsoleError | null;
}

export interface ConsoleUser {
  id: number;
  email: string;
  name: string;
}

export interface ConsoleSession {
  user: ConsoleUser;
  csrf_token: string;
  recently_authenticated: boolean;
  expires_at: string;
}

export interface ConsoleChallenge {
  challenge: string;
  enrollment: { secret: string; uri: string } | null;
}

export interface ConsoleLimits {
  allowed_features: string[] | null;
  max_storage_bytes: number | null;
  max_users: number | null;
}

export type ConsoleProjectStatus = 'provisioning' | 'active' | 'suspended' | 'deleting' | 'deleted' | 'failed';

export interface ConsoleProject {
  ref: string;
  name: string;
  status: ConsoleProjectStatus;
  domains: { host: string; kind: string; is_primary: boolean }[];
  suspended_at: string | null;
  suspension_reason: string | null;
  purge_after: string | null;
  limits: ConsoleLimits;
  over_limits: string[];
  created_at: string | null;
}

export interface ConsoleOperation {
  id: number;
  type: string;
  status: string;
  step: string | null;
  error: string | null;
  requested_by: string | null;
  created_at: string | null;
}

export interface ConsoleKey {
  id: number;
  name: string;
  kind: 'publishable' | 'secret';
  prefix: string;
  last_used_at: string | null;
  expires_at: string | null;
  revoked_at: string | null;
  created_at: string | null;
  /** Present once, in the answer of the creation. */
  key?: string;
}

export interface ConsoleProjectLimits {
  effective: ConsoleLimits;
  own: Partial<ConsoleLimits> | null;
  defaults: ConsoleLimits;
}

export interface ConsoleUsageDay {
  day: string;
  db_bytes: number;
  storage_bytes: number;
  api_requests: number;
  realtime_messages: number;
  active_users: number;
  users: number;
  over_limits: string[];
}

export interface ConsoleArchive {
  name: string;
  size: number;
  created_at: string;
}

export interface ConsoleSettings {
  default_limits: ConsoleLimits;
  base_domain: string | null;
  features: string[];
}

/**
 * Client of `/platform/v1` for the console of the platform administrators.
 *
 * It never goes through the interceptors of the application: no token of a
 * project is attached, and a 401 here never signs a project user out. The
 * session is a host-only HttpOnly cookie (`withCredentials`), every change
 * carries the CSRF token of the session, and a sensitive action refused with
 * `reauthentication_required` asks for password and code, then is retried.
 */
@Injectable({ providedIn: 'root' })
export class ConsoleService {
  private readonly http = new HttpClient(inject(HttpBackend));
  private readonly dialog = inject(MatDialog);
  private readonly base = inject(CONSOLE_API_URL);

  /** Who is signed in (null: nobody, or not known yet). */
  readonly session = signal<ConsoleSession | null>(null);

  /** 'console' once the API answered here, 'elsewhere' when this host is not the console. */
  private host: 'unknown' | 'console' | 'elsewhere' = 'unknown';

  private static readonly ANONYMOUS_MEMORY_MS = 3000;

  /** Until when the last "nobody is signed in" answer stands (a sign-in sets the session, which wins). */
  private anonymousUntil = 0;

  /** Is this host the console, and is somebody signed in? Asked once, then remembered. */
  async probe(force = false): Promise<'signed-in' | 'anonymous' | 'elsewhere'> {
    if (!force && this.host === 'console' && this.session()) {
      return 'signed-in';
    }
    if (!force && this.host === 'elsewhere') {
      return 'elsewhere';
    }
    // The guards of one navigation ask in a row: "nobody is signed in" is not asked again at once.
    if (!force && this.host === 'console' && Date.now() < this.anonymousUntil) {
      return 'anonymous';
    }
    const { data, error } = await this.run(this.http.get<{ data: ConsoleSession }>(`${this.base}/auth/me`, { withCredentials: true }));
    if (data) {
      this.host = 'console';
      this.session.set(data);
      return 'signed-in';
    }
    this.session.set(null);
    this.host = error?.status === 401 ? 'console' : 'elsewhere';
    this.anonymousUntil = this.host === 'console' ? Date.now() + ConsoleService.ANONYMOUS_MEMORY_MS : 0;
    return this.host === 'console' ? 'anonymous' : 'elsewhere';
  }

  login(email: string, password: string): Promise<ConsoleResult<ConsoleChallenge>> {
    return this.run(this.http.post<{ data: ConsoleChallenge }>(`${this.base}/auth/login`, { email, password }, { withCredentials: true }));
  }

  async totp(challenge: string, code: string): Promise<ConsoleResult<ConsoleSession>> {
    const result = await this.run(this.http.post<{ data: ConsoleSession }>(`${this.base}/auth/totp`, { challenge, code }, { withCredentials: true }));
    if (result.data) {
      this.host = 'console';
      this.session.set(result.data);
    }
    return result;
  }

  async reauthenticate(password: string, code: string): Promise<ConsoleResult<ConsoleSession>> {
    const result = await this.post<ConsoleSession>('/auth/reauth', { password, code });
    if (result.data) {
      this.session.set(result.data);
    }
    return result;
  }

  async logout(): Promise<void> {
    await this.post('/auth/logout', {});
    this.session.set(null);
  }

  projects(): Promise<ConsoleResult<ConsoleProject[]>> {
    return this.get('/projects');
  }

  project(ref: string): Promise<ConsoleResult<ConsoleProject>> {
    return this.get(`/projects/${ref}`);
  }

  createProject(name: string, host: string): Promise<ConsoleResult<ConsoleOperation>> {
    return this.post('/projects', host === '' ? { name } : { name, host });
  }

  suspend(ref: string, reason: string): Promise<ConsoleResult<ConsoleProject>> {
    return this.post(`/projects/${ref}/suspend`, { reason });
  }

  resume(ref: string): Promise<ConsoleResult<ConsoleProject>> {
    return this.post(`/projects/${ref}/resume`, {});
  }

  remove(ref: string): Promise<ConsoleResult<ConsoleProject>> {
    return this.sensitive(() => this.send<ConsoleProject>('DELETE', `/projects/${ref}`));
  }

  operations(ref: string): Promise<ConsoleResult<ConsoleOperation[]>> {
    return this.get(`/projects/${ref}/operations`);
  }

  keys(ref: string): Promise<ConsoleResult<ConsoleKey[]>> {
    return this.get(`/projects/${ref}/keys`);
  }

  createKey(ref: string, name: string, kind: ConsoleKey['kind']): Promise<ConsoleResult<ConsoleKey>> {
    return this.sensitive(() => this.post<ConsoleKey>(`/projects/${ref}/keys`, { name, kind }));
  }

  revokeKey(ref: string, id: number): Promise<ConsoleResult<ConsoleKey>> {
    return this.sensitive(() => this.send<ConsoleKey>('DELETE', `/projects/${ref}/keys/${id}`));
  }

  limits(ref: string): Promise<ConsoleResult<ConsoleProjectLimits>> {
    return this.get(`/projects/${ref}/limits`);
  }

  updateLimits(ref: string, limits: Partial<ConsoleLimits> | null): Promise<ConsoleResult<ConsoleProjectLimits>> {
    return this.sensitive(() => this.send<ConsoleProjectLimits>('PUT', `/projects/${ref}/limits`, { limits }));
  }

  usage(ref: string): Promise<ConsoleResult<{ limits: ConsoleLimits; days: ConsoleUsageDay[] }>> {
    return this.get(`/projects/${ref}/usage`);
  }

  backups(ref: string): Promise<ConsoleResult<ConsoleArchive[]>> {
    return this.get(`/projects/${ref}/backups`);
  }

  backupNow(ref: string): Promise<ConsoleResult<{ queued: boolean }>> {
    return this.post(`/projects/${ref}/backups`, {});
  }

  settings(): Promise<ConsoleResult<ConsoleSettings>> {
    return this.get('/settings');
  }

  private get<T>(path: string): Promise<ConsoleResult<T>> {
    return this.run(this.http.get<{ data: T }>(this.base + path, { withCredentials: true }));
  }

  private post<T>(path: string, body: unknown): Promise<ConsoleResult<T>> {
    return this.send<T>('POST', path, body);
  }

  private send<T>(method: 'POST' | 'PUT' | 'DELETE', path: string, body?: unknown): Promise<ConsoleResult<T>> {
    return this.run(
      this.http.request<{ data: T }>(method, this.base + path, {
        body,
        withCredentials: true,
        headers: { 'X-Console-Csrf': this.session()?.csrf_token ?? '' }
      })
    );
  }

  /** Runs the call; when the API wants a recent authentication, asks for it and tries once more. */
  private async sensitive<T>(call: () => Promise<ConsoleResult<T>>): Promise<ConsoleResult<T>> {
    const first = await call();
    if (first.error?.code !== 'reauthentication_required') {
      return first;
    }
    const { ConsoleReauthDialogComponent } = await import('./console-reauth-dialog.component');
    const confirmed = await firstValueFrom(this.dialog.open<unknown, void, boolean>(ConsoleReauthDialogComponent, { width: '420px', disableClose: true }).afterClosed());
    return confirmed === true ? call() : first;
  }

  private async run<T>(request: Observable<{ data: T }>): Promise<ConsoleResult<T>> {
    try {
      return { data: (await firstValueFrom(request)).data, error: null };
    } catch (failure) {
      const response = failure instanceof HttpErrorResponse ? failure : null;
      const body = (response?.error ?? {}) as { error?: unknown; message?: unknown };
      if (response?.status === 401) {
        this.session.set(null);
      }
      return {
        data: null,
        error: {
          status: response?.status ?? 0,
          code: typeof body.error === 'string' ? body.error : 'network_error',
          message: typeof body.message === 'string' ? body.message : ''
        }
      };
    }
  }
}
