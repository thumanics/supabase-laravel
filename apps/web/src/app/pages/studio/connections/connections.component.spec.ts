import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { ConnectionKillDialogComponent } from './connection-kill-dialog.component';
import { CONNECTIONS_REFRESH_MS, ConnectionsComponent } from './connections.component';
import {
  ConnectionItem,
  ConnectionsReport,
  ConnectionsService,
  shortQuery,
  stateTone,
  usageTone
} from './connections.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const item = (overrides: Partial<ConnectionItem> = {}): ConnectionItem => ({
  pid: 4101,
  user: 'app',
  application_name: 'laravel',
  client_addr: '10.0.0.5',
  state: 'active',
  wait_event_type: null,
  wait_event: null,
  backend_type: 'client backend',
  query_start: '2026-11-19T10:00:00Z',
  query_seconds: 12.5,
  state_seconds: 12.5,
  xact_seconds: 12.5,
  query: 'select * from users where id = 1',
  blocked: false,
  blocked_by: [],
  ssl: true,
  ssl_version: 'TLSv1.3',
  is_self: false,
  is_superuser: false,
  protected_reason: null,
  ...overrides
});

const report = (overrides: Partial<ConnectionsReport> = {}): ConnectionsReport => ({
  available: true,
  reason: null,
  checked_at: '2026-11-19T10:00:05Z',
  summary: {
    total: 12,
    active: 3,
    idle: 7,
    idle_in_transaction: 1,
    waiting: 1,
    max_connections: 100,
    usage_percent: 12,
    longest_transaction_seconds: 95
  },
  applications: ['laravel', 'realtime'],
  items: [
    item(),
    item({ pid: 4102, state: 'idle in transaction', blocked: true, blocked_by: [4101], application_name: 'laravel' }),
    item({ pid: 4103, application_name: 'realtime_phoenix', protected_reason: 'protected_application' })
  ],
  ...overrides
});

const closing = (result: unknown): MatDialogRef<unknown> => ({ afterClosed: () => of(result) }) as unknown as MatDialogRef<unknown>;

describe('ConnectionsService', () => {
  const setup = (): { http: HttpTestingController; service: ConnectionsService } => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(ConnectionsService) };
  };

  it('asks for the sessions with the filters that are set', async () => {
    const { http, service } = setup();

    const all = service.list();
    http.expectOne((req) => req.url === 'http://api.test/api/studio/connections' && req.params.keys().length === 0).flush({ data: report() });
    expect((await all).data).toEqual(report());

    const filtered = service.list('idle_in_transaction', 'laravel');
    const request = http.expectOne((req) => req.url === 'http://api.test/api/studio/connections');
    expect(request.request.params.get('state')).toBe('idle_in_transaction');
    expect(request.request.params.get('application')).toBe('laravel');
    request.flush({ data: report() });
    await filtered;
    http.verify();
  });

  it('cancels a query and terminates a connection with a POST', async () => {
    const { http, service } = setup();

    const cancelling = service.cancel(4101);
    http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/connections/4101/cancel' }).flush({
      data: { pid: 4101, action: 'cancel', signalled: true }
    });
    expect((await cancelling).data?.signalled).toBeTrue();

    const terminating = service.terminate(4102);
    http
      .expectOne({ method: 'POST', url: 'http://api.test/api/studio/connections/4102/terminate' })
      .flush({ message: 'No.', reason: 'own_backend' }, { status: 422, statusText: 'Unprocessable' });
    const { data, error } = await terminating;
    expect(data).toBeNull();
    expect(error?.status).toBe(422);
    http.verify();
  });

  it('resolves to an error instead of throwing', async () => {
    const { http, service } = setup();

    const pending = service.list();
    http.expectOne((req) => req.url.endsWith('/studio/connections')).flush({ message: 'No.' }, { status: 403, statusText: 'Forbidden' });

    expect((await pending).error?.code).toBe('forbidden');
  });
});

describe('connection helpers', () => {
  it('shortens a query to one line', () => {
    expect(shortQuery('select 1\n   from   t')).toBe('select 1 from t');
    expect(shortQuery('x'.repeat(300), 10)).toBe(`${'x'.repeat(10)}…`);
    expect(shortQuery(null)).toBe('');
  });

  it('tones the state and the usage', () => {
    expect(stateTone('active')).toBe('sp-pill--ok');
    expect(stateTone('idle in transaction (aborted)')).toBe('sp-pill--warn');
    expect(stateTone('idle')).toBe('');
    expect(usageTone(10)).toBe('sp-pill--ok');
    expect(usageTone(70)).toBe('sp-pill--warn');
    expect(usageTone(95)).toBe('sp-pill--danger');
    expect(usageTone(null)).toBe('');
  });
});

describe('ConnectionsComponent', () => {
  let fixture: ComponentFixture<ConnectionsComponent>;
  let component: ConnectionsComponent;
  let api: jasmine.SpyObj<ConnectionsService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const all = (testId: string): HTMLElement[] => Array.from(fixture.nativeElement.querySelectorAll(`[data-testid="${testId}"]`));

  const create = (): void => {
    fixture = TestBed.createComponent(ConnectionsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  const hide = (hidden: boolean): void => {
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<ConnectionsService>('ConnectionsService', ['list', 'cancel', 'terminate']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.list.and.resolveTo({ data: report(), error: null });
    api.cancel.and.resolveTo({ data: { pid: 4101, action: 'cancel', signalled: true }, error: null });
    api.terminate.and.resolveTo({ data: { pid: 4101, action: 'terminate', signalled: true }, error: null });

    await TestBed.configureTestingModule({
      imports: [ConnectionsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: ConnectionsService, useValue: api },
        { provide: MatDialog, useValue: dialog },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  afterEach(() => {
    // Back to the real value of the page.
    delete (document as unknown as Record<string, unknown>)['hidden'];
  });

  it('shows the summary bar and one row per session', fakeAsync(() => {
    create();

    expect(element('summary-total')?.textContent).toContain('12');
    expect(element('summary-active')?.textContent).toContain('3');
    expect(element('summary-idle-tx')?.textContent).toContain('1');
    expect(element('summary-max')?.textContent).toContain('100');
    expect(element('summary-usage')?.textContent).toContain('12 %');
    expect(element('summary-longest')?.textContent).toContain('1 min 35 s');
    expect(all('connection-blocked-by').map((cell) => cell.textContent?.trim())).toEqual(['—', '4101', '—']);
    expect(element('connection-4101')?.textContent).toContain('select * from users where id = 1');

    discardPeriodicTasks();
  }));

  it('says when the sessions cannot be read, and when none matches', fakeAsync(() => {
    api.list.and.resolveTo({ data: report({ available: false, reason: 'insufficient_privilege', summary: null, items: [] }), error: null });
    create();
    expect(element('connections-unavailable')?.textContent).toContain('studio_database.reasons.insufficient_privilege');

    api.list.and.resolveTo({ data: report({ items: [] }), error: null });
    void component.load();
    flushMicrotasks();
    fixture.detectChanges();
    expect(element('connections-empty')).not.toBeNull();

    discardPeriodicTasks();
  }));

  it('keeps the last list under an alert when a reload fails', fakeAsync(() => {
    create();
    api.list.and.resolveTo({ data: null, error: new OpsError('Down.', 500, 'http_error') });

    void component.load();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('connections-error')?.textContent).toContain('Down.');
    expect(all('connection-blocked-by').length).toBe(3);

    discardPeriodicTasks();
  }));

  it('asks the API again when a filter or an application is chosen', fakeAsync(() => {
    create();
    expect(api.list).toHaveBeenCalledWith('all', '');

    element('connections-filter-idle_in_transaction')?.click();
    flushMicrotasks();
    expect(api.list).toHaveBeenCalledWith('idle_in_transaction', '');
    fixture.detectChanges();
    expect(element('connections-filter-idle_in_transaction')?.getAttribute('aria-pressed')).toBe('true');

    component.setApplication('laravel');
    flushMicrotasks();
    expect(api.list).toHaveBeenCalledWith('idle_in_transaction', 'laravel');

    component.setFilter('blocked');
    component.setFilter('blocked');
    flushMicrotasks();
    expect(api.list.calls.allArgs().filter((args) => args[0] === 'blocked').length).toBe(1);

    discardPeriodicTasks();
  }));

  it('reloads every 5 seconds and stops when the page is left', fakeAsync(() => {
    create();
    expect(api.list).toHaveBeenCalledTimes(1);

    tick(CONNECTIONS_REFRESH_MS);
    expect(api.list).toHaveBeenCalledTimes(2);
    tick(CONNECTIONS_REFRESH_MS);
    expect(api.list).toHaveBeenCalledTimes(3);

    fixture.destroy();
    tick(CONNECTIONS_REFRESH_MS * 3);
    expect(api.list).toHaveBeenCalledTimes(3);
  }));

  it('does not reload while the tab is hidden, and reloads when it is shown again', fakeAsync(() => {
    create();
    hide(true);

    tick(CONNECTIONS_REFRESH_MS * 3);
    expect(api.list).toHaveBeenCalledTimes(1);

    hide(false);
    document.dispatchEvent(new Event('visibilitychange'));
    flushMicrotasks();
    expect(api.list).toHaveBeenCalledTimes(2);

    fixture.destroy();
    document.dispatchEvent(new Event('visibilitychange'));
    expect(api.list).toHaveBeenCalledTimes(2);
  }));

  it('does not start a reload while one is running', fakeAsync(() => {
    api.list.and.returnValue(new Promise(() => undefined));
    create();

    tick(CONNECTIONS_REFRESH_MS * 2);
    expect(api.list).toHaveBeenCalledTimes(1);

    discardPeriodicTasks();
  }));

  it('disables the actions of a protected session and says why', fakeAsync(() => {
    create();

    const row = element('connection-4103');
    const buttons = row?.querySelectorAll<HTMLButtonElement>('button') ?? [];
    expect(buttons.length).toBe(2);
    buttons.forEach((button) => expect(button.disabled).toBeTrue());
    expect(element('connection-4101')?.querySelector<HTMLButtonElement>('[data-testid="connection-cancel"]')?.disabled).toBeFalse();

    void component.kill(report().items[2], 'terminate');
    flushMicrotasks();
    expect(dialog.open).not.toHaveBeenCalled();
    expect(api.terminate).not.toHaveBeenCalled();

    discardPeriodicTasks();
  }));

  it('asks for a confirmation before terminating, and does nothing when it is refused', fakeAsync(() => {
    create();
    dialog.open.and.returnValue(closing(undefined));

    element('connection-4101')?.querySelector<HTMLButtonElement>('[data-testid="connection-terminate"]')?.click();
    flushMicrotasks();

    expect(dialog.open).toHaveBeenCalledTimes(1);
    expect(dialog.open.calls.mostRecent().args[0]).toBe(ConnectionKillDialogComponent);
    expect(dialog.open.calls.mostRecent().args[1]?.data).toEqual({ action: 'terminate', item: report().items[0] });
    expect(api.terminate).not.toHaveBeenCalled();
    expect(api.cancel).not.toHaveBeenCalled();
    expect(snackbar.open).not.toHaveBeenCalled();

    discardPeriodicTasks();
  }));

  it('cancels the query once confirmed, then reloads', fakeAsync(() => {
    create();
    dialog.open.and.returnValue(closing(true));

    element('connection-4101')?.querySelector<HTMLButtonElement>('[data-testid="connection-cancel"]')?.click();
    flushMicrotasks();

    expect(api.cancel).toHaveBeenCalledOnceWith(4101);
    expect(api.terminate).not.toHaveBeenCalled();
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_connections.done_cancel');
    expect(api.list).toHaveBeenCalledTimes(2);

    discardPeriodicTasks();
  }));

  it('terminates the connection once confirmed, and says what the API refused', fakeAsync(() => {
    create();
    dialog.open.and.returnValue(closing(true));

    void component.kill(report().items[0], 'terminate');
    flushMicrotasks();
    expect(api.terminate).toHaveBeenCalledOnceWith(4101);
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_connections.done_terminate');

    api.terminate.and.resolveTo({ data: null, error: new OpsError('This connection no longer exists.', 404, 'http_error') });
    void component.kill(report().items[0], 'terminate');
    flushMicrotasks();
    expect(snackbar.open.calls.mostRecent().args[0]).toContain('This connection no longer exists.');

    discardPeriodicTasks();
  }));
});

describe('ConnectionKillDialogComponent', () => {
  it('names the session and shows at most 200 characters of its query', async () => {
    await TestBed.configureTestingModule({
      imports: [ConnectionKillDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: MAT_DIALOG_DATA, useValue: { action: 'terminate', item: item({ query: `select '${'a'.repeat(500)}'` }) } },
        { provide: MatDialogRef, useValue: { close: () => undefined } }
      ]
    }).compileComponents();
    const fixture = TestBed.createComponent(ConnectionKillDialogComponent);
    fixture.detectChanges();

    const query = fixture.nativeElement.querySelector('[data-testid="kill-confirm-query"]') as HTMLElement;
    expect(query.textContent?.trim().length).toBeLessThanOrEqual(201);
    expect(fixture.nativeElement.querySelector('[data-testid="kill-confirm-who"]')?.textContent).toContain('studio_connections.confirm.who');
    expect(fixture.nativeElement.querySelector('[data-testid="kill-confirm-effect"]')?.textContent).toContain('effect_terminate');
  });
});
