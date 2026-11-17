import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { NgxPermissionsService } from 'ngx-permissions';
import { firstValueFrom } from 'rxjs';
import { AuthClient } from '../core/auth-client';
import { AuthService } from '../services/auth-service';
import { WebsocketService } from '../services/websocket.service';
import { errorInterceptor } from './error.interceptor';

describe('errorInterceptor: offline', () => {
  let http: HttpClient;
  let controller: HttpTestingController;
  let authClient: { session: () => unknown; notifySignedOut: jasmine.Spy };
  let flushPermissions: jasmine.Spy;
  let navigate: jasmine.Spy;

  beforeEach(() => {
    authClient = { session: () => ({ user: { id: 'user-a' } }), notifySignedOut: jasmine.createSpy('notifySignedOut') };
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
        { provide: AuthClient, useValue: authClient }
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

  it('still signs out on a 401 of the server (control)', () => {
    http.get('/data').subscribe({ error: () => undefined });
    controller.expectOne('/data').flush({}, { status: 401, statusText: 'Unauthorized' });

    expect(authClient.notifySignedOut).toHaveBeenCalledTimes(1);
  });
});
