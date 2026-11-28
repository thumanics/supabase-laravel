import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Component, input } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, UrlTree, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';
import { ConsoleLoginComponent, isOtpAuthUri } from './console-login.component';
import { limitsPayload } from './console-project.component';
import { ConsoleProjectsComponent, statusPill } from './console-projects.component';
import { knownError } from './console-reauth-dialog.component';
import { consoleAuthGuard, consoleHostGuard } from './console.guard';
import { CONSOLE_API_URL, ConsoleProject, ConsoleService, ConsoleSession } from './console.service';

@Component({ selector: 'vex-page-toolbar', template: '<ng-content />' })
class PageToolbarStub {
  readonly title = input<string>();
  readonly group = input<string | null>();
  readonly trail = input<unknown[]>();
}

const API = 'http://console.test/platform/v1';

const session = (): ConsoleSession => ({
  user: { id: 1, email: 'root@platform.test', name: 'Root' },
  csrf_token: 'csrf-1',
  recently_authenticated: true,
  expires_at: '2026-11-25T10:00:00Z'
});

const project = (overrides: Partial<ConsoleProject> = {}): ConsoleProject => ({
  ref: 'aaaaaaaaaaaaaaaaaaaa',
  name: 'Project A',
  status: 'active',
  domains: [{ host: 'a.projects.test', kind: 'platform', is_primary: true }],
  suspended_at: null,
  suspension_reason: null,
  purge_after: null,
  limits: { allowed_features: null, max_storage_bytes: null, max_users: null },
  over_limits: [],
  created_at: null,
  ...overrides
});

describe('ConsoleService', () => {
  const setup = (): { http: HttpTestingController; service: ConsoleService; dialog: jasmine.SpyObj<MatDialog> } => {
    const dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: CONSOLE_API_URL, useValue: API }, { provide: MatDialog, useValue: dialog }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(ConsoleService), dialog };
  };

  it('tells the console host from any other host and remembers the session', async () => {
    const { http, service } = setup();

    const elsewhere = service.probe();
    http.expectOne(`${API}/auth/me`).flush({ error: 'not_found' }, { status: 404, statusText: 'Not Found' });
    expect(await elsewhere).toBe('elsewhere');
    expect(await service.probe()).toBe('elsewhere');

    const anonymous = service.probe(true);
    const request = http.expectOne(`${API}/auth/me`);
    expect(request.request.withCredentials).toBeTrue();
    request.flush({ error: 'unauthenticated' }, { status: 401, statusText: 'Unauthorized' });
    expect(await anonymous).toBe('anonymous');
    // The guards of one navigation ask in a row: not asked again at once.
    expect(await service.probe()).toBe('anonymous');
    http.expectNone(`${API}/auth/me`);

    const signedIn = service.probe(true);
    http.expectOne(`${API}/auth/me`).flush({ data: session() });
    expect(await signedIn).toBe('signed-in');
    expect(service.session()?.user.email).toBe('root@platform.test');
    http.verify();
  });

  it('signs in with the password then the code, and sends the CSRF token with every change', async () => {
    const { http, service } = setup();

    const login = service.login('root@platform.test', 'secret');
    const first = http.expectOne({ method: 'POST', url: `${API}/auth/login` });
    expect(first.request.headers.has('Authorization')).toBeFalse();
    first.flush({ data: { challenge: 'c1', enrollment: null } });
    expect((await login).data?.challenge).toBe('c1');

    const totp = service.totp('c1', '123456');
    http.expectOne({ method: 'POST', url: `${API}/auth/totp` }).flush({ data: session() });
    expect((await totp).data?.csrf_token).toBe('csrf-1');

    const suspend = service.suspend('aaaaaaaaaaaaaaaaaaaa', 'reason');
    const change = http.expectOne({ method: 'POST', url: `${API}/projects/aaaaaaaaaaaaaaaaaaaa/suspend` });
    expect(change.request.headers.get('X-Console-Csrf')).toBe('csrf-1');
    expect(change.request.withCredentials).toBeTrue();
    change.flush({ data: project({ status: 'suspended' }) });
    expect((await suspend).data?.status).toBe('suspended');

    // A 401 forgets the session.
    const list = service.projects();
    http.expectOne(`${API}/projects`).flush({ error: 'unauthenticated', message: 'x' }, { status: 401, statusText: 'Unauthorized' });
    expect((await list).error?.code).toBe('unauthenticated');
    expect(service.session()).toBeNull();
    http.verify();
  });

  it('asks for a re-authentication when a sensitive action needs one, then retries it once', async () => {
    const { http, service, dialog } = setup();
    dialog.open.and.returnValue({ afterClosed: () => of(true) } as never);

    const created = service.createKey('aaaaaaaaaaaaaaaaaaaa', 'web', 'publishable');
    http.expectOne({ method: 'POST', url: `${API}/projects/aaaaaaaaaaaaaaaaaaaa/keys` }).flush({ error: 'reauthentication_required', message: 'x' }, { status: 403, statusText: 'Forbidden' });
    // The dialog is loaded on demand: the retry leaves once it closed.
    let retry = http.match({ method: 'POST', url: `${API}/projects/aaaaaaaaaaaaaaaaaaaa/keys` });
    for (let tries = 0; retry.length === 0 && tries < 200; tries++) {
      await new Promise((resolve) => setTimeout(resolve, 10));
      retry = http.match({ method: 'POST', url: `${API}/projects/aaaaaaaaaaaaaaaaaaaa/keys` });
    }
    expect(retry.length).toBe(1);
    retry[0].flush({ data: { id: 3, name: 'web', kind: 'publishable', prefix: 'sl_pk_abcdefgh', key: 'sl_pk_clear' } });

    expect((await created).data?.key).toBe('sl_pk_clear');
    expect(dialog.open).toHaveBeenCalledTimes(1);

    // Refused in the dialog: the first answer stands, nothing is retried.
    dialog.open.and.returnValue({ afterClosed: () => of(false) } as never);
    const removed = service.remove('aaaaaaaaaaaaaaaaaaaa');
    http.expectOne({ method: 'DELETE', url: `${API}/projects/aaaaaaaaaaaaaaaaaaaa` }).flush({ error: 'reauthentication_required', message: 'x' }, { status: 403, statusText: 'Forbidden' });
    expect((await removed).error?.code).toBe('reauthentication_required');
    http.verify();
  });
});

describe('console guards', () => {
  const run = (guard: typeof consoleHostGuard, state: 'signed-in' | 'anonymous' | 'elsewhere') => {
    TestBed.configureTestingModule({ providers: [provideRouter([]), { provide: ConsoleService, useValue: { probe: () => Promise.resolve(state) } }] });
    return TestBed.runInInjectionContext(() => guard({} as never, {} as never)) as Promise<boolean | UrlTree>;
  };

  it('hides the console anywhere but on the console host', async () => {
    expect(await run(consoleHostGuard, 'anonymous')).toBeTrue();
    TestBed.resetTestingModule();
    const elsewhere = await run(consoleHostGuard, 'elsewhere');
    expect(TestBed.inject(Router).serializeUrl(elsewhere as UrlTree)).toBe('/');
  });

  it('sends an anonymous visitor of the console to its sign-in', async () => {
    expect(await run(consoleAuthGuard, 'signed-in')).toBeTrue();
    TestBed.resetTestingModule();
    const anonymous = await run(consoleAuthGuard, 'anonymous');
    expect(TestBed.inject(Router).serializeUrl(anonymous as UrlTree)).toBe('/console/login');
    TestBed.resetTestingModule();
    const elsewhere = await run(consoleAuthGuard, 'elsewhere');
    expect(TestBed.inject(Router).serializeUrl(elsewhere as UrlTree)).toBe('/');
  });
});

describe('ConsoleLoginComponent', () => {
  it('asks the password, shows the secret to enroll, then the code', async () => {
    const api = {
      login: jasmine.createSpy('login').and.resolveTo({ data: { challenge: 'c1', enrollment: { secret: 'JBSWY3DP', uri: 'otpauth://totp/x' } }, error: null }),
      totp: jasmine.createSpy('totp').and.resolveTo({ data: null, error: { status: 401, code: 'invalid_code', message: '' } })
    };
    TestBed.configureTestingModule({
      imports: [ConsoleLoginComponent, TranslateModule.forRoot()],
      providers: [provideNoopAnimations(), provideRouter([]), { provide: ConsoleService, useValue: api }]
    });
    const fixture = TestBed.createComponent(ConsoleLoginComponent);
    const component = fixture.componentInstance;
    const root = fixture.nativeElement as HTMLElement;
    fixture.detectChanges();
    expect(root.querySelector('[data-testid="console-login-form"]')).not.toBeNull();

    component.email = ' root@platform.test ';
    component.password = 'secret';
    await component.submit();
    fixture.detectChanges();

    expect(api.login).toHaveBeenCalledWith('root@platform.test', 'secret');
    expect(component.password).toBe('');
    expect(root.querySelector('[data-testid="console-enrollment-secret"]')?.textContent).toContain('JBSWY3DP');
    // The link opens the authenticator app: Angular must not rewrite it as `unsafe:otpauth:…`.
    expect(root.querySelector('[data-testid="console-enrollment-link"]')?.getAttribute('href')).toBe('otpauth://totp/x');

    component.code = '000000';
    await component.verify();
    fixture.detectChanges();
    expect(api.totp).toHaveBeenCalledWith('c1', '000000');
    expect(root.querySelector('[data-testid="console-login-error"]')?.textContent).toContain('platform_console.errors.invalid_code');
    expect(root.querySelector('[data-testid="console-totp-form"]')).not.toBeNull();
  });
});

describe('ConsoleLoginComponent, the link to the authenticator app', () => {
  const enroll = async (uri: string): Promise<HTMLElement> => {
    const api = { login: jasmine.createSpy('login').and.resolveTo({ data: { challenge: 'c1', enrollment: { secret: 'JBSWY3DP', uri } }, error: null }) };
    TestBed.configureTestingModule({
      imports: [ConsoleLoginComponent, TranslateModule.forRoot()],
      providers: [provideNoopAnimations(), provideRouter([]), { provide: ConsoleService, useValue: api }]
    });
    const fixture = TestBed.createComponent(ConsoleLoginComponent);
    fixture.componentInstance.email = 'root@platform.test';
    fixture.componentInstance.password = 'secret';
    await fixture.componentInstance.submit();
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  };

  it('only tells an otpauth address from the others by its scheme', () => {
    expect(isOtpAuthUri('otpauth://totp/Platform:root@platform.test?secret=JBSWY3DP&issuer=Platform')).toBeTrue();
    expect(isOtpAuthUri('OTPAUTH://totp/x')).toBeTrue();
    expect(isOtpAuthUri('javascript:alert(1)')).toBeFalse();
    expect(isOtpAuthUri('https://evil.test/otpauth://totp/x')).toBeFalse();
    expect(isOtpAuthUri('otpauths://totp/x')).toBeFalse();
    expect(isOtpAuthUri(' javascript:alert(1)//otpauth://')).toBeFalse();
    expect(isOtpAuthUri('')).toBeFalse();
    expect(isOtpAuthUri(undefined)).toBeFalse();
  });

  it('gives a working link for an otpauth address', async () => {
    const root = await enroll('otpauth://totp/Platform:root@platform.test?secret=JBSWY3DP&issuer=Platform');

    expect(root.querySelector('[data-testid="console-enrollment-link"]')?.getAttribute('href')).toBe(
      'otpauth://totp/Platform:root@platform.test?secret=JBSWY3DP&issuer=Platform'
    );
  });

  it('gives no link at all for any other address, and still shows the secret', async () => {
    for (const uri of ['javascript:alert(1)', 'https://evil.test/', 'data:text/html,x']) {
      const root = await enroll(uri);

      expect(root.querySelector('[data-testid="console-enrollment-link"]')).withContext(uri).toBeNull();
      expect(root.querySelector('[data-testid="console-enrollment-secret"]')?.textContent).toContain('JBSWY3DP');
      TestBed.resetTestingModule();
    }
  });
});

describe('ConsoleProjectsComponent', () => {
  const setup = (rows: ConsoleProject[]) => {
    const api = {
      session: () => session(),
      projects: jasmine.createSpy('projects').and.resolveTo({ data: rows, error: null }),
      resume: jasmine.createSpy('resume').and.resolveTo({ data: project(), error: null }),
      suspend: jasmine.createSpy('suspend').and.resolveTo({ data: project(), error: null }),
      remove: jasmine.createSpy('remove').and.resolveTo({ data: project(), error: null }),
      createProject: jasmine.createSpy('createProject').and.resolveTo({ data: { id: 1 }, error: null })
    };
    TestBed.configureTestingModule({
      imports: [ConsoleProjectsComponent, TranslateModule.forRoot()],
      providers: [provideNoopAnimations(), provideRouter([]), { provide: ConsoleService, useValue: api }]
    });
    TestBed.overrideComponent(ConsoleProjectsComponent, { remove: { imports: [PageToolbarComponent] }, add: { imports: [PageToolbarStub] } });
    const fixture = TestBed.createComponent(ConsoleProjectsComponent);
    fixture.detectChanges();
    return { fixture, api };
  };

  it('lists the projects with their status, domains and the limits they go over', async () => {
    const { fixture, api } = setup([project(), project({ ref: 'bbbbbbbbbbbbbbbbbbbb', name: 'Project B', status: 'suspended', over_limits: ['max_users'] })]);
    await fixture.whenStable();
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;

    expect(root.querySelector('[data-testid="console-project-aaaaaaaaaaaaaaaaaaaa"]')?.textContent).toContain('a.projects.test');
    expect(root.querySelector('[data-testid="console-suspend-aaaaaaaaaaaaaaaaaaaa"]')).not.toBeNull();
    expect(root.querySelector('[data-testid="console-resume-aaaaaaaaaaaaaaaaaaaa"]')).toBeNull();
    expect(root.querySelector('[data-testid="console-resume-bbbbbbbbbbbbbbbbbbbb"]')).not.toBeNull();
    expect(root.querySelector('[data-testid="console-over-bbbbbbbbbbbbbbbbbbbb"]')?.textContent).toContain('platform_console.limits.max_users');

    await fixture.componentInstance.resume(project({ ref: 'bbbbbbbbbbbbbbbbbbbb' }));
    expect(api.resume).toHaveBeenCalledWith('bbbbbbbbbbbbbbbbbbbb');
    expect(api.projects).toHaveBeenCalledTimes(2);
  });

  it('asks before suspending or deleting, and creates a project', async () => {
    const { fixture, api } = setup([]);
    await fixture.whenStable();
    const dialog = TestBed.inject(MatDialog);
    const open = spyOn(dialog, 'open').and.returnValue({ afterClosed: () => of(false) } as never);

    await fixture.componentInstance.remove(project());
    await fixture.componentInstance.suspend(project());
    expect(open).toHaveBeenCalledTimes(2);
    expect(api.remove).not.toHaveBeenCalled();
    expect(api.suspend).not.toHaveBeenCalled();

    open.and.returnValue({ afterClosed: () => of(true) } as never);
    await fixture.componentInstance.remove(project());
    expect(api.remove).toHaveBeenCalledWith('aaaaaaaaaaaaaaaaaaaa');

    fixture.componentInstance.name = ' Shop ';
    fixture.componentInstance.host = 'Shop.Projects.Test';
    await fixture.componentInstance.create();
    expect(api.createProject).toHaveBeenCalledWith('Shop', 'shop.projects.test');
  });
});

describe('console helpers', () => {
  it('builds the limits override from the form', () => {
    expect(limitsPayload({ maxUsers: null, maxStorageMb: null, restrictFeatures: false, features: ['storage'] })).toBeNull();
    expect(limitsPayload({ maxUsers: 5.7, maxStorageMb: 2, restrictFeatures: true, features: ['storage'] })).toEqual({
      max_users: 5,
      max_storage_bytes: 2 * 1024 * 1024,
      allowed_features: ['storage']
    });
    expect(limitsPayload({ maxUsers: 0, maxStorageMb: null, restrictFeatures: true, features: [] })).toEqual({ max_users: 0, allowed_features: [] });
  });

  it('maps statuses and error codes to what the screens show', () => {
    expect(statusPill('active')).toBe('sp-pill--ok');
    expect(statusPill('suspended')).toBe('sp-pill--warn');
    expect(statusPill('failed')).toBe('sp-pill--danger');
    expect(knownError('account_locked')).toBe('account_locked');
    expect(knownError('whatever')).toBe('generic');
    expect(knownError(undefined)).toBe('generic');
  });
});
