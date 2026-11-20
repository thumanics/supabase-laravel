import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flushMicrotasks } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { LogDrainDialogComponent } from './log-drain-dialog.component';
import { LogDrainsComponent } from './log-drains.component';
import { LogDrain, LogDrainsList, LogDrainsService, drainTarget, drainTone } from './log-drains.service';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const drain = (overrides: Partial<LogDrain> = {}): LogDrain => ({
  id: 1,
  name: 'Collector',
  type: 'http',
  enabled: true,
  sources: ['application', 'activity'],
  min_level: 'warning',
  settings: { url: 'https://logs.example.com/in', header_name: 'Authorization' },
  secrets_configured: ['header_value'],
  status: {
    state: 'ok',
    last_attempt_at: '2026-11-19T10:00:00Z',
    last_success_at: '2026-11-19T10:00:00Z',
    next_attempt_at: null,
    last_error: null,
    consecutive_failures: 0,
    delivered_total: 120,
    dropped_total: 0,
    backlog: 4
  },
  created_at: '2026-11-18T10:00:00Z',
  updated_at: '2026-11-19T10:00:00Z',
  ...overrides
});

const list = (items: LogDrain[] = [drain()]): LogDrainsList => ({
  items,
  meta: {
    enabled: true,
    types: ['http', 'loki', 'sentry', 's3'],
    sources: ['application', 'activity', 'auth'],
    levels: ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'],
    allow_private_networks: true,
    buffer: { events: 12, max: 50000, newest_id: 12 }
  }
});

const closing = (result: unknown): MatDialogRef<unknown> => ({ afterClosed: () => of(result) }) as unknown as MatDialogRef<unknown>;

describe('LogDrainsService', () => {
  const setup = (): { http: HttpTestingController; service: LogDrainsService } => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    return { http: TestBed.inject(HttpTestingController), service: TestBed.inject(LogDrainsService) };
  };

  it('lists, creates, changes, tests and deletes through the studio endpoints', async () => {
    const { http, service } = setup();

    const listing = service.list();
    http.expectOne({ method: 'GET', url: 'http://api.test/api/studio/log-drains' }).flush({ data: list() });
    expect((await listing).data?.items.length).toBe(1);

    const input = {
      name: 'Loki',
      type: 'loki' as const,
      enabled: true,
      sources: ['application' as const],
      min_level: 'info' as const,
      settings: { url: 'http://loki:3100', auth: 'none' as const },
      secrets: {}
    };
    const creating = service.create(input);
    const post = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/log-drains' });
    expect(post.request.body).toEqual(input);
    post.flush({ data: drain({ id: 2 }) }, { status: 201, statusText: 'Created' });
    expect((await creating).data?.id).toBe(2);

    const updating = service.update(2, { enabled: false });
    const put = http.expectOne({ method: 'PUT', url: 'http://api.test/api/studio/log-drains/2' });
    expect(put.request.body).toEqual({ enabled: false });
    put.flush({ data: drain({ id: 2, enabled: false }) });
    expect((await updating).data?.enabled).toBeFalse();

    const testing = service.test(2);
    http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/log-drains/2/test' }).flush({ data: { ok: true, message: 'ok' } });
    expect((await testing).data?.ok).toBeTrue();

    const removing = service.remove(2);
    http.expectOne({ method: 'DELETE', url: 'http://api.test/api/studio/log-drains/2' }).flush(null, { status: 204, statusText: 'No Content' });
    expect((await removing).error).toBeNull();
    http.verify();
  });

  it('resolves to an error instead of throwing', async () => {
    const { http, service } = setup();

    const pending = service.list();
    http.expectOne((req) => req.url.endsWith('/studio/log-drains')).flush({ message: 'No.' }, { status: 403, statusText: 'Forbidden' });

    expect((await pending).error?.code).toBe('forbidden');
  });
});

describe('log drain helpers', () => {
  it('tones the state', () => {
    expect(drainTone('ok')).toBe('sp-pill--ok');
    expect(drainTone('failing')).toBe('sp-pill--danger');
    expect(drainTone('disabled')).toBe('');
  });

  it('names the target of each type without a secret', () => {
    expect(drainTarget(drain())).toBe('https://logs.example.com/in');
    expect(drainTarget(drain({ type: 's3', settings: { endpoint: 'https://s3.example.com', bucket: 'logs' } }))).toBe('https://s3.example.com · logs');
    expect(drainTarget(drain({ type: 'sentry', settings: {} }))).toBe('');
  });
});

describe('LogDrainsComponent', () => {
  let fixture: ComponentFixture<LogDrainsComponent>;
  let component: LogDrainsComponent;
  let api: jasmine.SpyObj<LogDrainsService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  const element = (testId: string): HTMLElement | null => fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  const create = (): void => {
    fixture = TestBed.createComponent(LogDrainsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<LogDrainsService>('LogDrainsService', ['list', 'create', 'update', 'remove', 'test']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.list.and.resolveTo({ data: list(), error: null });
    api.update.and.resolveTo({ data: drain({ enabled: false }), error: null });
    api.remove.and.resolveTo({ data: null, error: null });
    api.test.and.resolveTo({ data: { ok: true, message: 'ok' }, error: null });

    await TestBed.configureTestingModule({
      imports: [LogDrainsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: LogDrainsService, useValue: api },
        { provide: MatDialog, useValue: dialog },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  it('shows one row per drain with its state, backlog and the fact that a secret is stored', fakeAsync(() => {
    create();

    const row = element('drain-row-1');
    expect(row?.textContent).toContain('Collector');
    expect(row?.textContent).toContain('https://logs.example.com/in');
    expect(element('drain-state')?.textContent).toContain('studio_log_drains.states.ok');
    expect(element('drain-backlog')?.textContent).toContain('studio_log_drains.backlog');
    expect(element('drain-secrets')).not.toBeNull();
    expect(element('drain-error')).toBeNull();
    expect(element('drains-buffer')?.textContent).toContain('studio_log_drains.buffer');
  }));

  it('shows the last error and the next attempt of a failing drain', fakeAsync(() => {
    api.list.and.resolveTo({
      data: list([
        drain({
          status: { ...drain().status, state: 'failing', last_error: 'HTTP 503: down', consecutive_failures: 3, next_attempt_at: '2026-11-19T10:05:00Z' }
        })
      ]),
      error: null
    });
    create();

    expect(element('drain-error')?.textContent).toContain('HTTP 503: down');
    expect(element('drain-next')).not.toBeNull();
    expect(element('drain-state')?.className).toContain('sp-pill--danger');
  }));

  it('invites to add a destination when there is none', fakeAsync(() => {
    api.list.and.resolveTo({ data: list([]), error: null });
    create();

    expect(element('drains-empty')).not.toBeNull();
    expect(element('drains-table')).toBeNull();
  }));

  it('keeps the last list under the alert when loading fails', fakeAsync(() => {
    create();
    api.list.and.resolveTo({ data: null, error: new OpsError('Down', 500, 'http_error') });

    void component.load();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('drains-error')?.textContent).toContain('Down');
    expect(element('drain-row-1')).not.toBeNull();
  }));

  it('switches a drain off and reloads', fakeAsync(() => {
    create();

    void component.setEnabled(drain(), { checked: false, source: { checked: true } } as never);
    flushMicrotasks();

    expect(api.update).toHaveBeenCalledOnceWith(1, { enabled: false });
    expect(snackbar.open).toHaveBeenCalled();
    expect(api.list).toHaveBeenCalledTimes(2);
  }));

  it('puts the switch back and says why when the API refuses', fakeAsync(() => {
    api.update.and.resolveTo({ data: null, error: new OpsError('Auth', 403, 'reauthentication_required') });
    create();
    const source = { checked: false };

    void component.setEnabled(drain(), { checked: false, source } as never);
    flushMicrotasks();

    expect(source.checked).toBeTrue();
    expect(snackbar.open.calls.mostRecent().args[0]).toContain('reauthentication_required');
  }));

  it('sends a test event and shows what came back under the row', fakeAsync(() => {
    api.test.and.resolveTo({ data: { ok: false, message: 'HTTP 401: nope' }, error: null });
    create();

    void component.test(drain());
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.test).toHaveBeenCalledOnceWith(1);
    expect(element('drain-test-result')?.textContent).toContain('studio_log_drains.test_failed_detail');
    expect(element('drain-test-result')?.getAttribute('role')).toBe('alert');

    api.test.and.resolveTo({ data: { ok: true, message: 'ok' }, error: null });
    void component.test(drain());
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('drain-test-result')?.textContent).toContain('studio_log_drains.test_ok');
    expect(element('drain-test-result')?.getAttribute('role')).toBeNull();
  }));

  it('deletes only after the confirmation says yes', fakeAsync(() => {
    create();

    dialog.open.and.returnValue(closing(false));
    void component.remove(drain());
    flushMicrotasks();
    expect(api.remove).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(true));
    api.list.and.resolveTo({ data: list([]), error: null });
    void component.remove(drain());
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.remove).toHaveBeenCalledOnceWith(1);
    expect(element('drain-row-1')).toBeNull();
  }));

  it('opens the dialog for a new drain and reloads once it saved', fakeAsync(() => {
    create();
    dialog.open.and.returnValue(closing(drain({ id: 9 })));

    void component.edit(null);
    flushMicrotasks();

    expect(dialog.open.calls.mostRecent().args[1]?.data).toEqual({ drain: null });
    expect(api.list).toHaveBeenCalledTimes(2);
    expect(snackbar.open).toHaveBeenCalled();
  }));

  it('does nothing when the dialog is dismissed', fakeAsync(() => {
    create();
    dialog.open.and.returnValue(closing(undefined));

    void component.edit(drain());
    flushMicrotasks();

    expect(api.list).toHaveBeenCalledTimes(1);
  }));
});

describe('LogDrainDialogComponent', () => {
  let api: jasmine.SpyObj<LogDrainsService>;
  let ref: jasmine.SpyObj<MatDialogRef<LogDrainDialogComponent>>;

  const open = (stored: LogDrain | null): { fixture: ComponentFixture<LogDrainDialogComponent>; component: LogDrainDialogComponent } => {
    TestBed.overrideProvider(MAT_DIALOG_DATA, { useValue: { drain: stored } });
    const fixture = TestBed.createComponent(LogDrainDialogComponent);
    fixture.detectChanges();
    return { fixture, component: fixture.componentInstance };
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<LogDrainsService>('LogDrainsService', ['create', 'update']);
    ref = jasmine.createSpyObj<MatDialogRef<LogDrainDialogComponent>>('MatDialogRef', ['close']);
    api.create.and.resolveTo({ data: drain({ id: 5 }), error: null });
    api.update.and.resolveTo({ data: drain(), error: null });

    await TestBed.configureTestingModule({
      imports: [LogDrainDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: LogDrainsService, useValue: api },
        { provide: MatDialogRef, useValue: ref },
        { provide: MAT_DIALOG_DATA, useValue: { drain: null } }
      ]
    }).compileComponents();
  });

  it('refuses to save an empty form', async () => {
    const { component } = open(null);

    await component.save();

    expect(api.create).not.toHaveBeenCalled();
    expect(component.form.invalid).toBeTrue();
  });

  it('creates an HTTP drain with the secret as typed and closes with the drain', async () => {
    const { component } = open(null);
    component.form.patchValue({ name: ' Collector ', url: 'https://logs.example.com/in', header_name: 'Authorization', header_value: 's3cr3t' });
    component.refresh();

    await component.save();

    expect(api.create).toHaveBeenCalledOnceWith({
      name: 'Collector',
      type: 'http',
      enabled: true,
      sources: ['application'],
      min_level: 'info',
      settings: { url: 'https://logs.example.com/in', header_name: 'Authorization' },
      secrets: { header_value: 's3cr3t' }
    });
    expect(ref.close).toHaveBeenCalledWith(drain({ id: 5 }));
    expect(component.form.controls.header_value.value).toBe('');
  });

  it('needs the credentials of the chosen authentication for Loki', async () => {
    const { component } = open(null);
    component.form.patchValue({ name: 'Loki', type: 'loki', url: 'http://loki:3100', auth: 'basic' });
    component.refresh();

    await component.save();
    expect(api.create).not.toHaveBeenCalled();

    component.form.patchValue({ username: 'grafana', password: 'pw' });
    await component.save();

    expect(api.create.calls.mostRecent().args[0].settings).toEqual({ url: 'http://loki:3100', auth: 'basic', username: 'grafana', tenant_id: '' });
    expect(api.create.calls.mostRecent().args[0].secrets).toEqual({ password: 'pw' });
  });

  it('restricts Sentry to errors from the application', () => {
    const { component } = open(null);
    component.form.patchValue({ type: 'sentry', min_level: 'debug' });
    component.toggleSource('auth', true);
    component.refresh();

    expect(component.sources()).toEqual(['application']);
    expect(component.form.controls.min_level.value).toBe('error');
    expect(component.levels()).not.toContain('info');
  });

  it('needs the access keys of an S3 drain and a valid bucket', async () => {
    const { component } = open(null);
    component.form.patchValue({ name: 'Archive', type: 's3', region: 'eu-west-1', bucket: 'UPPER' });
    component.refresh();
    await component.save();
    expect(component.form.controls.bucket.hasError('pattern')).toBeTrue();
    expect(component.form.controls.key.hasError('required')).toBeTrue();

    component.form.patchValue({ bucket: 'logs-bucket', key: 'AKIA', secret: 'shh', path_style: true });
    await component.save();

    expect(api.create.calls.mostRecent().args[0].settings).toEqual({ endpoint: '', region: 'eu-west-1', bucket: 'logs-bucket', path_style: true });
    expect(api.create.calls.mostRecent().args[0].secrets).toEqual({ key: 'AKIA', secret: 'shh' });
  });

  it('needs at least one source', async () => {
    const { component } = open(null);
    component.form.patchValue({ name: 'x', url: 'https://logs.example.com/in' });
    component.refresh();
    component.toggleSource('application', false);

    await component.save();

    expect(api.create).not.toHaveBeenCalled();
  });

  it('keeps a stored secret when the field stays empty and cannot change the type', async () => {
    const { fixture, component } = open(drain());
    fixture.detectChanges();

    expect(component.form.controls.type.disabled).toBeTrue();
    expect(fixture.nativeElement.querySelector('[data-testid="drain-header-value-hint"]').textContent).toContain('studio_log_drains.hints.secret_keep');

    await component.save();

    const [id, changes] = api.update.calls.mostRecent().args;
    expect(id).toBe(1);
    expect(changes.secrets).toEqual({});
    expect('type' in changes).toBeFalse();
    expect(changes.clear_secrets).toBeUndefined();
  });

  it('removes the stored header value when the header is no longer sent', async () => {
    const { component } = open(drain());
    component.form.patchValue({ header_name: '' });

    await component.save();

    expect(api.update.calls.mostRecent().args[1].clear_secrets).toEqual(['header_value']);
  });

  it('shows what the API refuses under the field it names', async () => {
    api.create.and.resolveTo({ data: null, error: new OpsError('Invalid', 422, 'validation_failed', { 'settings.url': ['Refused address.'] }) });
    const { fixture, component } = open(null);
    component.form.patchValue({ name: 'x', url: 'http://169.254.169.254/', header_name: '' });
    component.refresh();

    await component.save();
    fixture.detectChanges();

    expect(ref.close).not.toHaveBeenCalled();
    expect(fixture.nativeElement.querySelector('[data-testid="drain-form-error"]').textContent).toContain('studio_log_drains.errors.invalid');
    expect(fixture.nativeElement.textContent).toContain('Refused address.');
  });

  it('asks for the password again when the API says so', async () => {
    api.create.and.resolveTo({ data: null, error: new OpsError('Auth', 403, 'reauthentication_required') });
    const { component } = open(null);
    component.form.patchValue({ name: 'x', url: 'https://logs.example.com/in' });
    component.refresh();

    await component.save();

    expect(component.formError()).toBe('studio_log_drains.errors.reauthentication_required');
  });
});
