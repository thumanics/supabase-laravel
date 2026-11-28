import { Clipboard } from '@angular/cdk/clipboard';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { By } from '@angular/platform-browser';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import {
  OutboxStats,
  RealtimeAdminService,
  RealtimeKey,
  RealtimePublication,
  RealtimePublications,
  parseColumns
} from './realtime-admin.service';
import { RealtimeComponent } from './realtime.component';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const publication = (overrides: Partial<RealtimePublication> = {}): RealtimePublication => ({
  table: 'notes',
  events: ['insert', 'update'],
  visibility: 'row',
  hidden: ['secret'],
  source: 'database',
  read_only: false,
  table_exists: true,
  trigger_events: ['insert', 'update'],
  subscribers: 2,
  ...overrides
});

const listing = (items: RealtimePublication[]): RealtimePublications => ({
  items,
  enabled: true,
  publishable: ['documents', 'users'],
  rooms: ['lobby']
});

const stats: OutboxStats = {
  pending: 3,
  failed: 1,
  published: 40,
  oldest_pending_at: '2026-11-11T10:00:00+00:00',
  max_attempts: 5,
  failures: [
    { id: 9, table: 'notes', operation: 'INSERT', attempts: 5, abandoned: true, last_error: 'RuntimeException: gave up', created_at: '2026-11-11T09:00:00+00:00' }
  ],
  broadcasts: { stored: 12, pending: 2, failed: 0, retention_days: 3, max_replay_limit: 100 }
};

const realtimeKey = (overrides: Partial<RealtimeKey> = {}): RealtimeKey => ({
  enabled: true,
  tenant: 'acme',
  anon_key: 'eyJhbGciOiJIUzI1NiJ9.payload.signature',
  api_url: 'https://acme.test',
  websocket_url: 'wss://acme.test/realtime/v1/websocket',
  ...overrides
});

describe('RealtimeAdminService', () => {
  let service: RealtimeAdminService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    service = TestBed.inject(RealtimeAdminService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads the publications with what can still be published and the rooms', async () => {
    const pending = service.publications();
    http
      .expectOne('http://api.test/realtime/v1/admin/publications')
      .flush({ data: [publication()], meta: { enabled: false, publishable: ['users'], rooms: ['lobby'] } });

    expect((await pending).data).toEqual({ items: [publication()], enabled: false, publishable: ['users'], rooms: ['lobby'] });
  });

  it('publishes and unpublishes a table', async () => {
    const created = service.publish({ table: 'notes', events: ['insert'], visibility: 'table', hidden: [] });
    const post = http.expectOne('http://api.test/realtime/v1/admin/publications');
    expect(post.request.method).toBe('POST');
    expect(post.request.body).toEqual({ table: 'notes', events: ['insert'], visibility: 'table', hidden: [] });
    post.flush({ data: publication() });
    expect((await created).data?.table).toBe('notes');

    const removed = service.unpublish('notes');
    const del = http.expectOne('http://api.test/realtime/v1/admin/publications/notes');
    expect(del.request.method).toBe('DELETE');
    del.flush(null, { status: 204, statusText: 'No Content' });
    expect((await removed).data).toBeTrue();
  });

  it('reads the outbox and turns a refusal into an error', async () => {
    const ok = service.outbox();
    http.expectOne('http://api.test/realtime/v1/admin/outbox/stats').flush({ data: stats });
    expect((await ok).data?.pending).toBe(3);

    const refused = service.outbox();
    http
      .expectOne('http://api.test/realtime/v1/admin/outbox/stats')
      .flush({ message: 'This action is unauthorized.' }, { status: 403, statusText: 'Forbidden' });
    expect((await refused).error?.status).toBe(403);
  });

  it('reads the anon key of the tenant from the studio endpoint', async () => {
    const pending = service.key();
    http.expectOne('http://api.test/api/studio/realtime-key').flush({ data: realtimeKey() });

    expect((await pending).data).toEqual(realtimeKey());
  });

  it('splits a list of columns', () => {
    expect(parseColumns(' password, token ,,password ')).toEqual(['password', 'token']);
    expect(parseColumns(null)).toEqual([]);
  });
});

describe('RealtimeComponent', () => {
  let fixture: ComponentFixture<RealtimeComponent>;
  let component: RealtimeComponent;
  let realtime: jasmine.SpyObj<RealtimeAdminService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;
  let clipboard: jasmine.SpyObj<Clipboard>;

  const closing = (result: unknown) => ({ afterClosed: () => of(result) }) as never;

  beforeEach(async () => {
    realtime = jasmine.createSpyObj<RealtimeAdminService>('RealtimeAdminService', ['publications', 'publish', 'unpublish', 'outbox', 'key']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);

    realtime.publications.and.resolveTo({
      data: listing([publication(), publication({ table: 'categories', source: 'config', read_only: true, subscribers: 1, trigger_events: null })]),
      error: null
    });
    realtime.outbox.and.resolveTo({ data: stats, error: null });
    realtime.key.and.resolveTo({ data: realtimeKey(), error: null });
    clipboard = jasmine.createSpyObj<Clipboard>('Clipboard', ['copy']);
    clipboard.copy.and.returnValue(true);

    await TestBed.configureTestingModule({
      imports: [RealtimeComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: RealtimeAdminService, useValue: realtime },
        { provide: MatSnackBar, useValue: snackbar },
        { provide: Clipboard, useValue: clipboard }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    fixture = TestBed.createComponent(RealtimeComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    // The two reads are awaited together: let their continuation run.
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  });

  it('lists the publications, the outbox and the rooms', () => {
    const element: HTMLElement = fixture.nativeElement;
    const rows = element.querySelectorAll('[data-testid="realtime-publications"] tbody tr');

    expect(rows.length).toBe(2);
    expect(rows[0].textContent).toContain('notes');
    expect(rows[0].querySelector('button')).not.toBeNull();
    // A publication of the config has no delete button.
    expect(rows[1].querySelector('button')).toBeNull();
    expect(rows[1].textContent).toContain('studio_realtime.read_only');
    expect(element.querySelector('[data-testid="outbox-pending"]')?.textContent).toContain('3');
    expect(element.querySelector('[data-testid="broadcasts-stored"]')?.textContent).toContain('12');
    expect(element.querySelector('[data-testid="broadcasts-pending"]')?.textContent).toContain('2');
    expect(element.querySelector('[data-testid="outbox-failures"]')?.textContent).toContain('gave up');
    expect(element.querySelector('[data-testid="realtime-rooms"]')?.textContent).toContain('lobby');
    expect(component.subscribers()).toBe(3);
    // The select of the form is a Material one: "choose" plus one option per publishable table.
    expect(element.querySelector('mat-form-field mat-select#realtime-table')).not.toBeNull();
    expect(fixture.debugElement.query(By.css('#realtime-table')).componentInstance.options.length).toBe(3);
  });

  it('publishes the chosen table with the checked events and reloads', async () => {
    realtime.publish.and.resolveTo({ data: publication({ table: 'documents' }), error: null });
    realtime.publications.calls.reset();

    component.form.patchValue({ table: 'documents', delete: false, visibility: 'table', hidden: 'password, token' });
    await component.publish();

    expect(realtime.publish).toHaveBeenCalledOnceWith({
      table: 'documents',
      events: ['insert', 'update'],
      visibility: 'table',
      hidden: ['password', 'token']
    });
    expect(realtime.publications).toHaveBeenCalledTimes(1);
    expect(component.form.controls.table.value).toBe('');
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_realtime.published');
  });

  it('never publishes without a table or without an event', async () => {
    await component.publish();
    component.form.patchValue({ table: 'documents', insert: false, update: false, delete: false });
    await component.publish();

    expect(realtime.publish).not.toHaveBeenCalled();
    expect(component.canPublish()).toBeFalse();
  });

  it('shows why the API refuses a publication', async () => {
    realtime.publish.and.resolveTo({
      data: null,
      error: new OpsError('Invalid.', 422, 'validation_failed', { table: ['The table [users] is already published.'] })
    });
    realtime.publications.calls.reset();

    component.form.patchValue({ table: 'users' });
    await component.publish();
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('[data-testid="realtime-add-error"]').textContent).toContain('already published');
    expect(realtime.publications).not.toHaveBeenCalled();
  });

  it('unpublishes only after the confirmation and never a publication of the config', async () => {
    await component.unpublish(publication({ read_only: true, source: 'config' }));
    expect(dialog.open).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(false));
    await component.unpublish(publication());
    expect(realtime.unpublish).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(true));
    realtime.unpublish.and.resolveTo({ data: true, error: null });
    await component.unpublish(publication());
    expect(realtime.unpublish).toHaveBeenCalledOnceWith('notes');
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_realtime.unpublished');
    expect(component.busy()).toBeNull();
  });

  it('reports a failed load and a trigger out of sync', async () => {
    realtime.publications.and.resolveTo({ data: null, error: new OpsError('Forbidden.', 403, 'forbidden') });
    await component.load();
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('[role="alert"]').textContent).toContain('Forbidden.');
    expect(component.inSync(publication())).toBeTrue();
    expect(component.inSync(publication({ trigger_events: ['insert'] }))).toBeFalse();
    expect(component.inSync(publication({ trigger_events: null }))).toBeFalse();
  });

  it('masks the anon key until it is revealed and copies the real one', () => {
    const element: HTMLElement = fixture.nativeElement;
    const shown = (): string => element.querySelector('[data-testid="realtime-key-value"]')?.textContent ?? '';

    expect(element.querySelector('[data-testid="realtime-key-tenant"]')?.textContent).toContain('acme');
    expect(element.querySelector('[data-testid="realtime-key-websocket"]')?.textContent).toContain('wss://acme.test/realtime/v1/websocket');
    expect(shown()).not.toContain('signature');
    expect(element.querySelector('[data-testid="realtime-key-snippet"]')?.textContent).not.toContain('signature');

    (element.querySelector('[data-testid="realtime-key-reveal"]') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(shown()).toContain('eyJhbGciOiJIUzI1NiJ9.payload.signature');

    (element.querySelector('[data-testid="realtime-key-copy"]') as HTMLButtonElement).click();
    expect(clipboard.copy).toHaveBeenCalledWith('eyJhbGciOiJIUzI1NiJ9.payload.signature');
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_realtime.key.copied');

    (element.querySelector('[data-testid="realtime-key-copy-url"]') as HTMLButtonElement).click();
    expect(clipboard.copy).toHaveBeenCalledWith('wss://acme.test/realtime/v1/websocket');

    component.copy('snippet');
    expect(clipboard.copy.calls.mostRecent().args[0]).toContain('createClient');
    expect(clipboard.copy.calls.mostRecent().args[0]).toContain('eyJhbGciOiJIUzI1NiJ9.payload.signature');
  });

  it('says so when the realtime server is not configured', async () => {
    realtime.key.and.resolveTo({ data: realtimeKey({ enabled: false, tenant: null, anon_key: null }), error: null });
    await component.load();
    fixture.detectChanges();

    const element: HTMLElement = fixture.nativeElement;
    expect(element.querySelector('[data-testid="realtime-key-disabled"]')).not.toBeNull();
    expect(element.querySelector('[data-testid="realtime-key-anon"]')).toBeNull();
  });

  it('reports an unreadable key without hiding the rest of the page', async () => {
    realtime.key.and.resolveTo({ data: null, error: new OpsError('Forbidden.', 403, 'forbidden') });
    await component.load();
    fixture.detectChanges();

    const element: HTMLElement = fixture.nativeElement;
    expect(element.querySelector('[data-testid="realtime-key-error"]')?.textContent).toContain('Forbidden.');
    expect(element.querySelector('[data-testid="realtime-key"]')).toBeNull();
    expect(element.querySelectorAll('[data-testid="realtime-publications"] tbody tr').length).toBe(2);
  });
});
