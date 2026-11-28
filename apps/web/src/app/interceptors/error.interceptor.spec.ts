import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { NgxPermissionsService } from 'ngx-permissions';
import { firstValueFrom } from 'rxjs';
import { AuthClient } from '../core/auth-client';
import { AccountStateService } from '../core/offline/account-state.service';
import { AuthService } from '../services/auth-service';
import { WebsocketService } from '../services/websocket.service';
import { errorInterceptor } from './error.interceptor';

describe('errorInterceptor: offline', () => {
  let http: HttpClient;
  let controller: HttpTestingController;
  let authClient: { session: () => unknown; notifySignedOut: jasmine.Spy };
  let flushPermissions: jasmine.Spy;
  let navigate: jasmine.Spy;
  let suspend: jasmine.Spy;

  beforeEach(() => {
    suspend = jasmine.createSpy('suspend').and.resolveTo();
    authClient = { session: () => ({ user: { id: 'user-a' } }), user: () => ({ id: 'user-a' }), notifySignedOut: jasmine.createSpy('notifySignedOut') } as never;
    flushPermissions = jasmine.createSpy('flushPermissions');
    navigate = jasmine.createSpy('navigate').and.returnValue(Promise.resolve(true));

    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([errorInterceptor])),
        provideHttpClientTesting(),
        { provide: Router, useValue: { url: '/index', navigate } },
        { provide: AuthService, useValue: { user: { id: 1, roles: [] }, resetAuthenticateCache: () => undefined } },
        { provide: WebsocketService, useValue: { disconnectListeners: () => undefined } },
        { provide: NgxPermissionsService, useValue: { flushPermissions } },
        { provide: MatSnackBar, useValue: { open: () => undefined } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: AuthClient, useValue: authClient },
        { provide: AccountStateService, useValue: { suspend } }
      ]
    });
    http = TestBed.inject(HttpClient);
    controller = TestBed.inject(HttpTestingController);
  });

  afterEach(() => controller.verify());

  it('does not treat a network failure (status 0) as a sign-out', async () => {
    const result = firstValueFrom(http.get('/data')).catch((error: { status: number }) => error.status);
    controller.expectOne('/data').error(new ProgressEvent('error'), { status: 0 });

    expect(await result).toBe(0);
    expect(authClient.notifySignedOut).not.toHaveBeenCalled();
    expect(flushPermissions).not.toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();
  });

  it('does not treat a gateway timeout (504) as a sign-out either', async () => {
    const result = firstValueFrom(http.get('/data')).catch((error: { status: number }) => error.status);
    controller.expectOne('/data').flush('', { status: 504, statusText: 'Gateway Timeout' });

    expect(await result).toBe(504);
    expect(authClient.notifySignedOut).not.toHaveBeenCalled();
  });

  describe('a suspended account (step 6)', () => {
    const blocked = { code: '42501', details: '{"is_blocked":true}', hint: null, message: 'x', reason: 'blocked' };
    const banned = { code: '42501', details: '{"code":"user_banned"}', hint: null, message: 'x', reason: 'banned' };

    it('erases what the device holds for the account when OUR api says so, for the user the request was sent for', () => {
      http.get('/rest/v1/categories').subscribe({ error: () => undefined });
      controller.expectOne('/rest/v1/categories').flush(blocked, { status: 403, statusText: 'Forbidden' });
      http.get('/sync/v1/pull').subscribe({ error: () => undefined });
      controller.expectOne('/sync/v1/pull').flush(banned, { status: 403, statusText: 'Forbidden' });

      expect(suspend).toHaveBeenCalledTimes(2);
      expect(suspend.calls.argsFor(0)).toEqual(['blocked', null, { userId: 'user-a', epoch: 0 }]);
      expect(suspend.calls.argsFor(1)[0]).toBe('banned');
      expect(suspend.calls.argsFor(1)[2]).toEqual({ userId: 'user-a', epoch: 0 });
    });

    it('ignores a 403 of another host that carries the same words: nothing is erased, nobody is sent away', () => {
      for (const body of [blocked, banned, { is_blocked: true }, { message: 'Your account has been suspended. Please contact support.' }]) {
        http.get('https://evil.example/x').subscribe({ error: () => undefined });
        controller.expectOne('https://evil.example/x').flush(body, { status: 403, statusText: 'Forbidden' });
      }

      expect(suspend).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();
    });
  });

  describe('a maintenance of the platform (503 {maintenance: true})', () => {
    const body = { maintenance: true, message: 'Back soon', until: null, code: 'maintenance', details: null, hint: null };

    it('sends the person to the maintenance screen, keeps the session, and still reports the 503 to the caller', async () => {
      const result = firstValueFrom(http.get('/rest/v1/categories')).catch((error: { status: number }) => error.status);
      controller.expectOne('/rest/v1/categories').flush(body, { status: 503, statusText: 'Service Unavailable' });

      expect(await result).toBe(503);
      expect(navigate).toHaveBeenCalledOnceWith(['/maintenance']);
      expect(authClient.notifySignedOut).not.toHaveBeenCalled();
      expect(flushPermissions).not.toHaveBeenCalled();
    });

    it('ignores a plain 503 and the same words from another host', () => {
      http.get('/data').subscribe({ error: () => undefined });
      controller.expectOne('/data').flush({ message: 'Service Unavailable' }, { status: 503, statusText: 'Service Unavailable' });
      http.get('https://evil.example/x').subscribe({ error: () => undefined });
      controller.expectOne('https://evil.example/x').flush(body, { status: 503, statusText: 'Service Unavailable' });

      expect(navigate).not.toHaveBeenCalled();
    });
  });

  describe('the technical text of a server failure', () => {
    const sql =
      'SQLSTATE[42703]: Undefined column: 7 ERROR: column "auth_method" does not exist (Connection: pgsql, Host: 10.0.0.5, Port: 5433, Database: app, SQL: insert into "auth_sessions" ...)';

    type Failure = { status: number; error: Record<string, unknown> };
    const failure = (url: string, body: string | Record<string, unknown>, status: number): Promise<Failure> => {
      const result = firstValueFrom(http.post(url, {})).then(
        () => ({ status: 200, error: {} }),
        (error: Failure) => error
      );
      controller.expectOne(url).flush(body, { status, statusText: 'Error' });
      return result;
    };

    it('never reaches the caller: the message becomes the generic one, the debug fields go, the status stays', async () => {
      const error = await failure('/api/login', { message: sql, exception: 'Illuminate\\Database\\QueryException', file: '/var/www/x.php', line: 12, trace: [] }, 500);

      expect(error.status).toBe(500);
      expect(error.error).toEqual({ message: 'global.server_error' });
      expect(JSON.stringify(error.error)).not.toContain('SQLSTATE');
    });

    it('is also caught when it comes with another status, and the codes of the answer are kept', async () => {
      const error = await failure('/auth/v1/token', { message: sql, code: 'unexpected_failure' }, 422);

      expect(error.error).toEqual({ message: 'global.server_error', code: 'unexpected_failure' });
    });

    it('replaces the "Server Error" of a production answer and an HTML page', async () => {
      expect((await failure('/api/settings', { message: 'Server Error' }, 500)).error).toEqual({ message: 'global.server_error' });
      expect((await failure('/api/settings', '<html>Whoops</html>', 502)).error).toEqual({ message: 'global.server_error' });
    });

    it('leaves a meaningful message alone, and the answers of another host', async () => {
      expect((await failure('/rest/v1/notes', { code: '23505', message: 'duplicate key value violates unique constraint "notes_pkey"' }, 409)).error).toEqual({
        code: '23505',
        message: 'duplicate key value violates unique constraint "notes_pkey"'
      });
      expect((await failure('/api/users', { message: 'The email has already been taken.' }, 422)).error).toEqual({ message: 'The email has already been taken.' });
      expect((await failure('https://evil.example/x', { message: sql }, 500)).error).toEqual({ message: sql });
    });
  });

  it('still signs out on a 401 of the server (control)', () => {
    http.get('/data').subscribe({ error: () => undefined });
    controller.expectOne('/data').flush({}, { status: 401, statusText: 'Unauthorized' });

    expect(authClient.notifySignedOut).toHaveBeenCalledTimes(1);
  });
});
