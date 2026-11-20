import { Clipboard } from '@angular/cdk/clipboard';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { Router, provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { OPS_API_URL, OpsError } from '../ops-http';
import { DatabaseRemoteDialogComponent } from './database-remote-dialog.component';
import { DatabaseRemotesComponent, REMOTES_PENDING_POLL_MS, REMOTES_REFRESH_MS } from './database-remotes.component';
import { DatabaseRestoreDialogComponent } from './database-restore-dialog.component';
import { DATABASE_REFRESH_MS, DATABASE_RESTORE_POLL_MS, DatabaseStatusComponent } from './database-status.component';
import {
  ArchivingStatus,
  BackupsStatus,
  DatabaseStatus,
  DatabaseStatusService,
  REMOTE_SUMMARY_STATES,
  RemoteStorage,
  RemoteStorages,
  RemotesSummary,
  RestoreRequest,
  archivingState,
  archivingTone,
  formatSeconds,
  fromLocalInput,
  isOpenRestore,
  lateAfterSeconds,
  remoteTone,
  replicaTone,
  restoreTone,
  restoreWindow,
  targetProblem,
  toLocalInput
} from './database-status.service';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

const archiving = (overrides: Partial<ArchivingStatus> = {}): ArchivingStatus => ({
  available: true,
  reason: null,
  enabled: true,
  archived_count: 42,
  last_archived_wal: '00000001000000000000002A',
  last_archived_time: '2026-11-17T10:00:00Z',
  failed_count: 0,
  last_failed_wal: null,
  last_failed_time: null,
  healthy: true,
  restorable_until: '2026-11-17T10:00:00Z',
  restorable_age_seconds: 42,
  ...overrides
});

const backups = (overrides: Partial<BackupsStatus> = {}): BackupsStatus => ({
  available: true,
  reason: null,
  checked_at: '2026-11-17T10:00:30Z',
  items: [
    {
      label: '20261116-020000F_20261117-020000I',
      type: 'incr',
      started_at: '2026-11-17T02:00:00Z',
      stopped_at: '2026-11-17T02:01:00Z',
      size: 52428800,
      repository: { key: 1, name: 'local', remote: false }
    },
    {
      label: '20261115-020000F',
      type: 'full',
      started_at: '2026-11-15T02:00:00Z',
      stopped_at: '2026-11-15T02:10:00Z',
      size: 52428800,
      repository: { key: 2, name: 'Offsite A', remote: true }
    }
  ],
  repositories: [
    { key: 1, name: 'local', remote: false, ok: true, message: 'ok' },
    { key: 2, name: 'Offsite A', remote: true, ok: true, message: 'ok' }
  ],
  restorable_from: '2026-11-15T02:10:00Z',
  ...overrides
});

const storage = (overrides: Partial<RemoteStorage> = {}): RemoteStorage => ({
  id: 7,
  name: 'Offsite A',
  repo_key: 2,
  enabled: true,
  s3_endpoint: 's3.example.com',
  s3_region: 'eu-west-1',
  s3_bucket: 'my-backups',
  s3_path: '/pgbackrest',
  s3_uri_style: 'host',
  s3_key_id: 'AKIAEXAMPLE',
  verify_tls: true,
  retention_full: 2,
  state: 'ok',
  error: null,
  checked_at: '2026-11-17T10:00:30Z',
  created_at: '2026-11-17T09:00:00Z',
  updated_at: '2026-11-17T09:00:00Z',
  ...overrides
});

const storages = (items: RemoteStorage[] = [storage()], overrides: Partial<RemoteStorages> = {}): RemoteStorages => ({
  available: true,
  reason: null,
  key_configured: true,
  max: 8,
  items,
  ...overrides
});

const summary = (overrides: Partial<RemotesSummary> = {}): RemotesSummary => ({
  available: true,
  reason: null,
  total: 2,
  ok: 2,
  error: 0,
  pending: 0,
  disabled: 0,
  key_configured: true,
  ...overrides
});

/** What the form sends for a new storage. */
const typed = {
  name: 'Offsite B',
  enabled: true,
  s3_endpoint: 'minio.internal:9000',
  s3_region: 'us-east-1',
  s3_bucket: 'backups',
  s3_path: '/pgbackrest',
  s3_uri_style: 'path' as const,
  s3_key_id: 'key',
  s3_secret: 'typed-secret',
  verify_tls: false,
  retention_full: 3
};

const status = (overrides: Partial<DatabaseStatus> = {}): DatabaseStatus => ({
  checked_at: '2026-11-17T10:00:42+00:00',
  primary: {
    available: true,
    reason: null,
    version: '18.1',
    in_recovery: false,
    wal_level: 'logical',
    archive_mode: 'on',
    archive_command_set: true,
    archive_timeout: 60,
    current_lsn: '0/2A000148',
    database_size: 52428800
  },
  archiving: archiving(),
  replicas: {
    available: true,
    reason: null,
    items: [
      {
        application_name: 'walreceiver',
        client_addr: '172.18.0.5',
        state: 'streaming',
        sync_state: 'async',
        sent_lsn: '0/2A000148',
        replay_lsn: '0/2A000100',
        lag_bytes: 2048,
        write_lag_seconds: 0.001,
        flush_lag_seconds: 0.002,
        replay_lag_seconds: 0.25
      }
    ]
  },
  read_connection: {
    configured: true,
    host: 'postgres-replica',
    port: 5432,
    reachable: true,
    reason: null,
    in_recovery: true,
    replay_lag_seconds: 0.4
  },
  restore: {
    script: 'apps/api/production/postgres-ha/scripts/restore-pitr.sh',
    directory: 'apps/api/production/postgres-ha',
    target: '2026-11-17 10:00:00+00',
    command: 'docker compose run --rm --entrypoint restore-pitr.sh postgres "2026-11-17 10:00:00+00"',
    steps: [
      'docker compose stop postgres postgres-backup postgres-replica',
      'docker compose run --rm --entrypoint restore-pitr.sh postgres "2026-11-17 10:00:00+00"',
      'docker compose up -d postgres postgres-backup'
    ]
  },
  backups: backups(),
  remotes: summary(),
  restore_requests: { enabled: true, available: true, reason: null, items: [] },
  network: {
    server: { available: true, reason: null, ssl: true },
    session: { available: true, reason: null, ssl: true, version: 'TLSv1.3', cipher: 'TLS_AES_256_GCM_SHA384', bits: 256 },
    hba: {
      available: true,
      reason: null,
      items: [{ line: 1, type: 'hostssl', database: 'all', user: 'all', address: '10.0.0.0/8', method: 'scram-sha-256' }]
    },
    how: { env: ['POSTGRES_ALLOWED_CIDRS', 'POSTGRES_SSL'], directory: 'apps/api/production/postgres-ha' }
  },
  ...overrides
});

const restoreRequest = (overrides: Partial<RestoreRequest> = {}): RestoreRequest => ({
  id: '0b0e3c1e-0000-4000-8000-000000000001',
  target: '2026-11-16T12:00:00Z',
  status: 'pending',
  message: null,
  requested_by: 1,
  requested_at: '2026-11-17T10:01:00Z',
  finished_at: null,
  ...overrides
});

/** A dialog that closes at once with `result`. */
const closing = (result: unknown): MatDialogRef<unknown> =>
  ({ afterClosed: () => of(result) }) as unknown as MatDialogRef<unknown>;

describe('DatabaseStatusService', () => {
  it('reads the state of the database', async () => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    const http = TestBed.inject(HttpTestingController);

    const pending = TestBed.inject(DatabaseStatusService).status();
    http.expectOne({ method: 'GET', url: 'http://api.test/api/studio/database/status' }).flush({ data: status() });

    expect((await pending).data).toEqual(status());
    http.verify();
  });

  it('resolves to an error instead of throwing', async () => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    const http = TestBed.inject(HttpTestingController);

    const pending = TestBed.inject(DatabaseStatusService).status();
    http
      .expectOne('http://api.test/api/studio/database/status')
      .flush({ message: 'Forbidden.' }, { status: 403, statusText: 'Forbidden' });

    const { data, error } = await pending;
    expect(data).toBeNull();
    expect(error?.code).toBe('forbidden');
  });

  it('lists, adds, changes and removes a remote storage, and asks for a restore', async () => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    const http = TestBed.inject(HttpTestingController);
    const service = TestBed.inject(DatabaseStatusService);
    const url = 'http://api.test/api/studio/database/remotes';

    const listing = service.remotes();
    http.expectOne({ method: 'GET', url }).flush({ data: storages() });
    expect((await listing).data).toEqual(storages());

    const adding = service.createRemote(typed);
    const post = http.expectOne({ method: 'POST', url });
    expect(post.request.body).toEqual(typed);
    post.flush({ data: storage({ id: 8, name: 'Offsite B', repo_key: 3, state: 'pending' }) }, { status: 201, statusText: 'Created' });
    expect((await adding).data?.repo_key).toBe(3);

    const changing = service.updateRemote(7, { enabled: false });
    const put = http.expectOne({ method: 'PUT', url: `${url}/7` });
    expect(put.request.body).toEqual({ enabled: false });
    put.flush({ data: storage({ enabled: false, state: 'pending' }) });
    expect((await changing).data?.enabled).toBeFalse();

    const removing = service.deleteRemote(7);
    http.expectOne({ method: 'DELETE', url: `${url}/7` }).flush(null, { status: 204, statusText: 'No Content' });
    expect(await removing).toEqual({ data: true, error: null });

    const asking = service.requestRestore('2026-11-16T12:00:00Z');
    const restore = http.expectOne({ method: 'POST', url: 'http://api.test/api/studio/database/restore' });
    expect(restore.request.body).toEqual({ target: '2026-11-16T12:00:00Z', confirm: 'RESTORE' });
    restore.flush({ data: restoreRequest() }, { status: 201, statusText: 'Created' });
    expect((await asking).data).toEqual(restoreRequest());

    http.verify();
  });

  it('asks the password again when a write needs a recent authentication', async () => {
    const dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    dialog.open.and.returnValue(closing(true));
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: 'http://api.test/api' },
        { provide: MatDialog, useValue: dialog }
      ]
    });
    const http = TestBed.inject(HttpTestingController);
    const url = 'http://api.test/api/studio/database/restore';

    const asking = TestBed.inject(DatabaseStatusService).requestRestore('2026-11-16T12:00:00Z');
    http
      .expectOne(url)
      .flush({ message: 'No.', reauthentication_required: true }, { status: 403, statusText: 'Forbidden' });
    await Promise.resolve();
    await Promise.resolve();
    await new Promise((resolve) => setTimeout(resolve));
    expect(dialog.open).toHaveBeenCalledTimes(1);
    http.expectOne(url).flush({ data: restoreRequest() });

    expect((await asking).data?.status).toBe('pending');
    http.verify();
  });
});

describe('database backup helpers', () => {
  it('gives a tone to the state of a remote storage', () => {
    expect(remoteTone('ok')).toBe('sp-pill--ok');
    expect(remoteTone('error')).toBe('sp-pill--danger');
    expect(remoteTone('pending')).toBe('sp-pill--warn');
    expect(remoteTone('disabled')).toBe('');
    // What needs attention comes first in the summary.
    expect(REMOTE_SUMMARY_STATES).toEqual(['error', 'pending', 'ok', 'disabled']);
  });

  it('bounds a restore by the oldest full backup and the last archived segment', () => {
    expect(restoreWindow(status())).toEqual({ from: '2026-11-15T02:10:00Z', until: '2026-11-17T10:00:00Z' });
    expect(restoreWindow(status({ backups: backups({ restorable_from: null }) }))).toBeNull();
    expect(restoreWindow(status({ backups: backups({ available: false, reason: 'no_report' }) }))).toBeNull();
    // A backup more recent than what was archived: nothing in between.
    expect(restoreWindow(status({ archiving: archiving({ restorable_until: '2026-11-14T00:00:00Z' }) }))).toBeNull();
    // The archiving cannot be read: the window ends now.
    const now = new Date('2026-11-17T11:00:00Z');
    expect(restoreWindow(status({ archiving: archiving({ restorable_until: null }) }), now)).toEqual({
      from: '2026-11-15T02:10:00Z',
      until: '2026-11-17T11:00:00.000Z'
    });
  });

  it('says why an instant cannot be asked', () => {
    const range = { from: '2026-11-15T02:10:00Z', until: '2026-11-17T10:00:00Z' };
    expect(targetProblem(null, range)).toBe('missing');
    expect(targetProblem('2026-11-15T02:09:59Z', range)).toBe('too_old');
    expect(targetProblem('2026-11-17T10:00:01Z', range)).toBe('too_recent');
    expect(targetProblem('2026-11-15T02:10:00Z', range)).toBeNull();
    expect(targetProblem('2026-11-17T10:00:00Z', range)).toBeNull();
  });

  it('converts between an instant and the value of a date-time field', () => {
    const local = toLocalInput('2026-11-16T12:34:56Z');
    expect(local).toMatch(/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/);
    // Whatever the time zone of the browser, the round trip is the instant.
    expect(fromLocalInput(local)).toBe('2026-11-16T12:34:56Z');
    expect(toLocalInput(null)).toBe('');
    expect(toLocalInput('nonsense')).toBe('');
    expect(fromLocalInput('')).toBeNull();
    expect(fromLocalInput('nonsense')).toBeNull();
  });

  it('knows an open request and its tone', () => {
    expect(isOpenRestore(restoreRequest({ status: 'pending' }))).toBeTrue();
    expect(isOpenRestore(restoreRequest({ status: 'accepted' }))).toBeTrue();
    expect(isOpenRestore(restoreRequest({ status: 'completed' }))).toBeFalse();
    expect(isOpenRestore(restoreRequest({ status: 'failed' }))).toBeFalse();
    expect(isOpenRestore(restoreRequest({ status: 'refused' }))).toBeFalse();

    expect(restoreTone('pending')).toBe('sp-pill--warn');
    expect(restoreTone('accepted')).toBe('sp-pill--info');
    expect(restoreTone('completed')).toBe('sp-pill--ok');
    expect(restoreTone('failed')).toBe('sp-pill--danger');
    expect(restoreTone('refused')).toBe('sp-pill--danger');
    expect(restoreTone('unknown')).toBe('');
  });
});

describe('database status helpers', () => {
  it('decides the state of the archiving', () => {
    expect(archivingState(archiving({ available: false, reason: 'insufficient_privilege' }), 60)).toBe('unavailable');
    expect(archivingState(archiving({ enabled: false, healthy: false }), 60)).toBe('off');
    expect(archivingState(archiving({ healthy: false }), 60)).toBe('failing');
    expect(archivingState(archiving({ restorable_until: null, restorable_age_seconds: null }), 60)).toBe('waiting');
    expect(archivingState(archiving({ restorable_age_seconds: 901 }), 60)).toBe('late');
    expect(archivingState(archiving({ restorable_age_seconds: 900 }), 60)).toBe('ok');
    // Without an archive timeout a quiet server is never "late".
    expect(archivingState(archiving({ restorable_age_seconds: 86_400 }), 0)).toBe('ok');
    expect(archivingState(archiving({ restorable_age_seconds: 86_400 }), null)).toBe('ok');
  });

  it('is late after ten timeouts, never before 15 minutes', () => {
    expect(lateAfterSeconds(60)).toBe(900);
    expect(lateAfterSeconds(300)).toBe(3000);
    expect(lateAfterSeconds(0)).toBeNull();
    expect(lateAfterSeconds(null)).toBeNull();
  });

  it('gives green, amber, red and neutral tones', () => {
    expect(archivingTone('ok')).toBe('sp-pill--ok');
    expect(archivingTone('off')).toBe('sp-pill--warn');
    expect(archivingTone('waiting')).toBe('sp-pill--warn');
    expect(archivingTone('late')).toBe('sp-pill--warn');
    expect(archivingTone('failing')).toBe('sp-pill--danger');
    expect(archivingTone('unavailable')).toBe('');

    expect(replicaTone('streaming')).toBe('sp-pill--ok');
    expect(replicaTone('catchup')).toBe('sp-pill--warn');
    expect(replicaTone(null)).toBe('');
  });

  it('writes seconds for a reader', () => {
    expect(formatSeconds(null)).toBe('—');
    expect(formatSeconds(0.25)).toBe('250 ms');
    expect(formatSeconds(42)).toBe('42.0 s');
    expect(formatSeconds(125)).toBe('2 min 5 s');
    expect(formatSeconds(3 * 3600 + 12 * 60 + 5)).toBe('3 h 12 min');
    expect(formatSeconds(5 * 86_400 + 60, 'j')).toBe('5 j');
  });
});

describe('DatabaseStatusComponent', () => {
  let fixture: ComponentFixture<DatabaseStatusComponent>;
  let component: DatabaseStatusComponent;
  let api: jasmine.SpyObj<DatabaseStatusService>;
  let clipboard: jasmine.SpyObj<Clipboard>;

  const element = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  /** Creates the page inside a fakeAsync zone and lets the first load finish. */
  const create = (): void => {
    fixture = TestBed.createComponent(DatabaseStatusComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  beforeEach(async () => {
    api = jasmine.createSpyObj<DatabaseStatusService>('DatabaseStatusService', ['status', 'remotes', 'requestRestore']);
    clipboard = jasmine.createSpyObj<Clipboard>('Clipboard', ['copy']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.status.and.resolveTo({ data: status(), error: null });
    api.remotes.and.resolveTo({ data: storages(), error: null });
    clipboard.copy.and.returnValue(true);

    await TestBed.configureTestingModule({
      imports: [DatabaseStatusComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideRouter([]),
        { provide: DatabaseStatusService, useValue: api },
        { provide: Clipboard, useValue: clipboard },
        { provide: MatDialog, useValue: dialog },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  it('lists the backups, the repositories and the restorable window', fakeAsync(() => {
    create();

    const card = element('database-backups');
    expect(card?.querySelectorAll('tbody tr').length).toBe(2);
    expect(card?.textContent).toContain('studio_database.backups.types.incr');
    expect(card?.textContent).toContain('studio_database.backups.types.full');
    // A backup is shown with the name of its storage, the local one with its word.
    const places = Array.from(card?.querySelectorAll('[data-testid="database-backup-place"]') ?? []).map((place) =>
      place.textContent?.trim()
    );
    expect(places).toEqual(['studio_database.backups.places.local', 'Offsite A']);
    expect(card?.textContent).toContain('50 MB');
    expect(card?.textContent).toContain('20261115-020000F');
    expect(element('database-backups-window')?.textContent).toContain('studio_database.backups.window');
    expect(element('database-backups-repositories')?.querySelectorAll('.sp-pill--ok').length).toBe(2);
    expect(element('database-backups-repositories')?.textContent).toContain('studio_database.backups.repositories.local');
    expect(element('database-backups-repositories')?.textContent).toContain('Offsite A');

    discardPeriodicTasks();
  }));

  it('says when the backup service reported nothing, or a repository in error', fakeAsync(() => {
    api.status.and.resolveTo({
      data: status({ backups: backups({ available: false, reason: 'no_report', items: [], repositories: [], restorable_from: null }) }),
      error: null
    });
    create();

    expect(element('database-backups-unavailable')?.textContent).toContain('studio_database.reasons.no_report');
    expect(element('database-backups')?.querySelector('table')).toBeNull();
    expect(element('database-pitr-empty')?.textContent).toContain('studio_database.pitr.no_window');
    expect(element('database-pitr-submit')).toBeNull();

    api.status.and.resolveTo({
      data: status({
        backups: backups({
          items: [],
          restorable_from: null,
          repositories: [
            { key: 1, name: 'local', remote: false, ok: true, message: 'ok' },
            { key: 2, name: 'Offsite A', remote: true, ok: false, message: 'access denied' },
            // A storage removed since: its repository is still reported.
            { key: 5, name: null, remote: true, ok: true, message: 'ok' }
          ]
        })
      }),
      error: null
    });
    element('database-refresh')?.click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('database-backups-empty')).not.toBeNull();
    expect(element('database-backups-window')?.textContent).toContain('studio_database.backups.no_window');
    expect(element('database-backups-repositories')?.querySelectorAll('.sp-pill--danger').length).toBe(1);
    expect(element('database-backups-repositories')?.textContent).toContain('access denied');
    expect(element('database-backups-repositories')?.textContent).toContain('studio_database.backups.removed_storage');

    discardPeriodicTasks();
  }));

  it('sums the remote storages up in one line, with a link to their tab', fakeAsync(() => {
    create();

    expect(element('database-tab-overview')?.getAttribute('aria-selected')).toBe('true');
    expect(element('database-remotes-tab')).toBeNull();
    expect(api.remotes).not.toHaveBeenCalled();
    expect(element('database-remotes-line')?.textContent).toContain('studio_database.remotes.summary.count');
    expect(element('database-remotes-ok')?.className).toContain('sp-pill--ok');
    expect(element('database-remotes-error')).toBeNull();
    expect(element('database-remotes-pending')).toBeNull();
    expect(element('database-remotes-link')?.textContent).toContain('studio_database.remotes.summary.manage');
    expect(element('database-tab-remotes')?.textContent).toContain('2');
    // The card of the single remote is gone.
    expect(element('database-remote')).toBeNull();

    api.status.and.resolveTo({
      data: status({ remotes: summary({ total: 3, ok: 1, error: 1, pending: 1 }) }),
      error: null
    });
    element('database-refresh')?.click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('database-remotes-error')?.className).toContain('sp-pill--danger');
    expect(element('database-remotes-pending')?.className).toContain('sp-pill--warn');
    expect(element('database-remotes-ok')).not.toBeNull();
    expect(element('database-remotes-disabled')).toBeNull();

    discardPeriodicTasks();
  }));

  it('invites to add a storage when there is none, and says when they cannot be read', fakeAsync(() => {
    api.status.and.resolveTo({ data: status({ remotes: summary({ total: 0, ok: 0 }) }), error: null });
    create();

    expect(element('database-remotes-line')?.textContent).toContain('studio_database.remotes.summary.none');
    expect(element('database-remotes-link')?.textContent).toContain('studio_database.remotes.summary.add');
    expect(element('database-tab-remotes')?.textContent).not.toContain('0');

    api.status.and.resolveTo({
      data: status({ remotes: summary({ available: false, reason: 'unsupported', total: 0, ok: 0 }) }),
      error: null
    });
    element('database-refresh')?.click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(element('database-remotes-unavailable')?.textContent).toContain('studio_database.reasons.unsupported');
    expect(element('database-remotes-link')).toBeNull();

    discardPeriodicTasks();
  }));

  it('keeps the tab in the URL, so a reload stays on it', fakeAsync(() => {
    const router = TestBed.inject(Router);
    void router.navigateByUrl('/?tab=remotes');
    tick();
    create();

    // Opened straight on the tab of the storages.
    expect(component.tab()).toBe('remotes');
    expect(element('database-tab-remotes')?.getAttribute('aria-selected')).toBe('true');
    expect(element('database-remotes-tab')).not.toBeNull();
    expect(element('database-overview-tab')).toBeNull();
    expect(api.remotes).toHaveBeenCalledTimes(1);
    flushMicrotasks();
    fixture.detectChanges();
    expect(element('remotes-table')?.textContent).toContain('Offsite A');

    // The button of the header reloads what is shown as well.
    element('database-refresh')?.click();
    flushMicrotasks();
    expect(api.remotes).toHaveBeenCalledTimes(2);

    element('database-tab-overview')?.click();
    tick();
    fixture.detectChanges();
    expect(router.url).toBe('/');
    expect(component.tab()).toBe('overview');
    expect(element('database-overview-tab')).not.toBeNull();
    expect(element('database-remotes-tab')).toBeNull();

    // The link of the summary and the tab lead to the same place.
    element('database-remotes-link')?.click();
    tick();
    fixture.detectChanges();
    expect(router.url).toBe('/?tab=remotes');
    expect(element('database-remotes-tab')).not.toBeNull();

    // Anything else than a known tab is the overview.
    void router.navigateByUrl('/?tab=nonsense');
    tick();
    fixture.detectChanges();
    expect(component.tab()).toBe('overview');

    discardPeriodicTasks();
  }));

  it('hides the restore, with the reason, when the API does not allow it', fakeAsync(() => {
    api.status.and.resolveTo({
      data: status({ restore_requests: { enabled: false, available: true, reason: null, items: [] } }),
      error: null
    });
    create();

    expect(element('database-pitr-disabled')?.textContent).toContain('studio_database.pitr.disabled');
    expect(element('database-pitr-target')).toBeNull();
    expect(element('database-pitr-submit')).toBeNull();
    // The manual commands stay.
    expect(element('database-restore-steps')).not.toBeNull();

    discardPeriodicTasks();
  }));

  it('bounds the instant by the restorable window', fakeAsync(() => {
    create();
    const field = element('database-pitr-target') as HTMLInputElement;
    const submit = (): HTMLButtonElement => element('database-pitr-submit') as HTMLButtonElement;

    expect(field.min).toBe(toLocalInput('2026-11-15T02:10:00Z'));
    expect(field.max).toBe(toLocalInput('2026-11-17T10:00:00Z'));
    expect(submit().disabled).toBeTrue();

    component.targetInput.set(toLocalInput('2026-11-14T00:00:00Z'));
    fixture.detectChanges();
    expect(component.targetProblem()).toBe('too_old');
    expect(element('database-pitr-problem')?.textContent).toContain('studio_database.pitr.problems.too_old');
    expect(submit().disabled).toBeTrue();

    element('database-pitr-latest')?.click();
    fixture.detectChanges();
    expect(component.target()).toBe('2026-11-17T10:00:00Z');
    expect(component.targetProblem()).toBeNull();
    expect(submit().disabled).toBeFalse();

    component.targetInput.set(toLocalInput('2026-11-18T00:00:00Z'));
    expect(component.targetProblem()).toBe('too_recent');

    discardPeriodicTasks();
  }));

  it('asks for a restore only once the confirmation is given, then follows it', fakeAsync(() => {
    create();
    component.targetInput.set(toLocalInput('2026-11-16T12:00:00Z'));
    fixture.detectChanges();

    dialog.open.and.returnValue(closing(undefined));
    element('database-pitr-submit')?.click();
    flushMicrotasks();
    expect(dialog.open.calls.mostRecent().args[0]).toBe(DatabaseRestoreDialogComponent);
    expect(dialog.open.calls.mostRecent().args[1]?.data).toEqual({ target: '2026-11-16T12:00:00Z' });
    expect(api.requestRestore).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(true));
    api.requestRestore.and.resolveTo({ data: restoreRequest(), error: null });
    element('database-pitr-submit')?.click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(api.requestRestore).toHaveBeenCalledOnceWith('2026-11-16T12:00:00Z');
    expect(element('database-pitr-running')?.textContent).toContain('studio_database.pitr.statuses.pending');
    expect(element('database-pitr-progress')).not.toBeNull();
    expect(element('database-pitr-submit')).toBeNull();
    expect(element('database-pitr-history')?.querySelectorAll('tbody tr').length).toBe(1);

    // Followed every few seconds until the companion is done.
    const calls = api.status.calls.count();
    api.status.and.resolveTo({
      data: status({ restore_requests: { enabled: true, available: true, reason: null, items: [restoreRequest({ status: 'accepted' })] } }),
      error: null
    });
    tick(DATABASE_RESTORE_POLL_MS);
    fixture.detectChanges();
    expect(api.status.calls.count()).toBe(calls + 1);
    expect(element('database-pitr-running')?.textContent).toContain('studio_database.pitr.statuses.accepted');

    api.status.and.resolveTo({
      data: status({
        restore_requests: {
          enabled: true,
          available: true,
          reason: null,
          items: [restoreRequest({ status: 'failed', message: 'archive missing', finished_at: '2026-11-17T10:05:00Z' })]
        }
      }),
      error: null
    });
    tick(DATABASE_RESTORE_POLL_MS);
    fixture.detectChanges();
    expect(element('database-pitr-running')).toBeNull();
    expect(element('database-pitr-history')?.textContent).toContain('archive missing');
    expect(element('database-pitr-history')?.textContent).toContain('studio_database.pitr.statuses.failed');
    expect(element('database-pitr-submit')).not.toBeNull();

    // Nothing open: back to the slow reload only.
    const settled = api.status.calls.count();
    tick(DATABASE_RESTORE_POLL_MS * 2);
    expect(api.status.calls.count()).toBe(settled);

    discardPeriodicTasks();
  }));

  it('shows why the API refused a restore', fakeAsync(() => {
    create();
    component.targetInput.set(toLocalInput('2026-11-16T12:00:00Z'));
    fixture.detectChanges();

    dialog.open.and.returnValue(closing(true));
    api.requestRestore.and.resolveTo({
      data: null,
      error: new OpsError('Invalid.', 422, 'validation_failed', { target: ['No backup reaches that far back.'] })
    });
    element('database-pitr-submit')?.click();
    flushMicrotasks();
    fixture.detectChanges();

    expect(snackbar.open.calls.mostRecent().args[0]).toContain('No backup reaches that far back.');
    expect(element('database-pitr-running')).toBeNull();
    expect(component.targetInput()).not.toBe('');

    discardPeriodicTasks();
  }));

  it('shows the network and TLS block, read only', fakeAsync(() => {
    create();

    expect(element('database-network-server')?.textContent).toContain('studio_database.network.on');
    expect(element('database-network-session')?.textContent).toContain('TLSv1.3');
    expect(element('database-network-hba')?.querySelectorAll('tbody tr').length).toBe(1);
    expect(element('database-network-hba')?.textContent).toContain('hostssl');
    expect(element('database-network-how')?.textContent).toContain('POSTGRES_ALLOWED_CIDRS');
    expect(element('database-network-how')?.textContent).toContain('POSTGRES_SSL');

    discardPeriodicTasks();
  }));

  it('says the access rules are unavailable without the privilege', fakeAsync(() => {
    api.status.and.resolveTo({
      data: status({
        network: {
          ...status().network!,
          hba: { available: false, reason: 'insufficient_privilege', items: [] }
        }
      }),
      error: null
    });
    create();

    expect(element('database-network-hba')).toBeNull();
    expect(element('database-network-hba-unavailable')?.textContent).toContain('studio_database.reasons.insufficient_privilege');

    discardPeriodicTasks();
  }));

  it('shows the four cards and the restore help', fakeAsync(() => {
    create();

    expect(element('database-archiving-state')?.className).toContain('sp-pill--ok');
    expect(element('database-archiving-state')?.textContent).toContain('studio_database.archiving.states.ok');
    expect(element('database-restorable')?.textContent).toContain('studio_database.archiving.restorable_until');
    expect(element('database-primary')?.textContent).toContain('PostgreSQL 18.1');
    expect(element('database-primary')?.textContent).toContain('50 MB');
    expect(element('database-primary')?.textContent).toContain('studio_database.primary.command_set');
    expect(element('database-replicas')?.querySelectorAll('tbody tr').length).toBe(1);
    expect(element('database-replicas')?.textContent).toContain('walreceiver');
    expect(element('database-replicas')?.textContent).toContain('2.0 KB');
    expect(element('database-replicas')?.textContent).toContain('250 ms');
    expect(element('database-read')?.textContent).toContain('postgres-replica:5432');
    expect(element('database-read')?.textContent).toContain('studio_database.read.replica');
    expect(element('database-restore-steps')?.textContent).toContain('restore-pitr.sh postgres "2026-11-17 10:00:00+00"');
    expect(element('database-empty')).toBeNull();

    discardPeriodicTasks();
  }));

  it('turns red when a failure is more recent than the last success', fakeAsync(() => {
    api.status.and.resolveTo({ data: status({ archiving: archiving({ healthy: false, failed_count: 3 }) }), error: null });
    create();

    expect(component.archivingState()).toBe('failing');
    expect(element('database-archiving-state')?.className).toContain('sp-pill--danger');

    discardPeriodicTasks();
  }));

  it('says what cannot be read, block by block', fakeAsync(() => {
    api.status.and.resolveTo({
      data: status({
        archiving: archiving({ available: false, reason: 'insufficient_privilege', enabled: null, healthy: null }),
        replicas: { available: false, reason: 'insufficient_privilege', items: [] },
        read_connection: {
          configured: true,
          host: 'replica.internal',
          port: 5434,
          reachable: false,
          reason: 'unreachable',
          in_recovery: null,
          replay_lag_seconds: null
        }
      }),
      error: null
    });
    create();

    expect(element('database-archiving-unavailable')?.textContent).toContain('studio_database.reasons.insufficient_privilege');
    expect(element('database-archiving-state')?.className).not.toContain('sp-pill--');
    expect(element('database-replicas-unavailable')?.textContent).toContain('studio_database.replicas.privilege_help');
    expect(element('database-read')?.textContent).toContain('studio_database.read.unreachable');
    expect(element('database-read')?.textContent).toContain('studio_database.reasons.unreachable');
    expect(element('database-primary')?.textContent).toContain('PostgreSQL 18.1');

    discardPeriodicTasks();
  }));

  it('explains how a replica gets connected when there is none', fakeAsync(() => {
    api.status.and.resolveTo({
      data: status({
        replicas: { available: true, reason: null, items: [] },
        read_connection: {
          configured: false,
          host: null,
          port: null,
          reachable: null,
          reason: null,
          in_recovery: null,
          replay_lag_seconds: null
        }
      }),
      error: null
    });
    create();

    expect(element('database-replicas-empty')?.textContent).toContain('studio_database.replicas.empty_help');
    expect(element('database-replicas')?.querySelector('table')).toBeNull();
    expect(element('database-read-off')?.textContent).toContain('studio_database.read.not_configured_help');

    discardPeriodicTasks();
  }));

  it('shows the error, and keeps the last state when a reload fails', fakeAsync(() => {
    api.status.and.resolveTo({ data: null, error: new OpsError('Boom.', 500, 'http_error') });
    create();

    expect(fixture.nativeElement.querySelector('[role="alert"]')?.textContent).toContain('Boom.');
    expect(element('database-archiving')).toBeNull();
    expect(element('database-empty')).toBeNull();

    api.status.and.resolveTo({ data: status(), error: null });
    element('database-refresh')?.click();
    flushMicrotasks();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('[role="alert"]')).toBeNull();
    expect(element('database-archiving')).not.toBeNull();

    api.status.and.resolveTo({ data: null, error: new OpsError('Boom.', 500, 'http_error') });
    element('database-refresh')?.click();
    flushMicrotasks();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('[role="alert"]')).not.toBeNull();
    expect(element('database-archiving')).not.toBeNull();

    discardPeriodicTasks();
  }));

  it('reloads every 30 seconds and stops when the page is left', fakeAsync(() => {
    create();
    expect(api.status).toHaveBeenCalledTimes(1);

    tick(DATABASE_REFRESH_MS);
    expect(api.status).toHaveBeenCalledTimes(2);
    tick(DATABASE_REFRESH_MS);
    expect(api.status).toHaveBeenCalledTimes(3);

    fixture.destroy();
    tick(DATABASE_REFRESH_MS * 3);
    expect(api.status).toHaveBeenCalledTimes(3);
  }));

  it('does not start a reload while one is running', fakeAsync(() => {
    api.status.and.returnValue(new Promise(() => undefined));
    create();

    tick(DATABASE_REFRESH_MS * 2);
    expect(api.status).toHaveBeenCalledTimes(1);
    expect(component.loading()).toBeTrue();

    discardPeriodicTasks();
  }));

  it('copies the restore command', fakeAsync(() => {
    create();

    element('database-copy')?.click();
    fixture.detectChanges();

    expect(clipboard.copy).toHaveBeenCalledOnceWith(status().restore.command);
    expect(component.copied()).toBeTrue();
    expect(element('database-copy')?.textContent).toContain('studio_database.restore.copied');

    discardPeriodicTasks();
  }));
});

describe('DatabaseRemotesComponent', () => {
  let fixture: ComponentFixture<DatabaseRemotesComponent>;
  let component: DatabaseRemotesComponent;
  let api: jasmine.SpyObj<DatabaseStatusService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;
  let changed: number;

  const element = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const row = (id: number): HTMLElement | null => element(`remote-row-${id}`);
  const inRow = (id: number, testId: string): HTMLElement | null =>
    row(id)?.querySelector(`[data-testid="${testId}"]`) ?? null;

  /** Creates the tab inside a fakeAsync zone and lets the first load finish. */
  const create = (): void => {
    fixture = TestBed.createComponent(DatabaseRemotesComponent);
    component = fixture.componentInstance;
    changed = 0;
    component.changed.subscribe(() => changed++);
    fixture.detectChanges();
    flushMicrotasks();
    fixture.detectChanges();
  };

  const settle = (): void => {
    flushMicrotasks();
    fixture.detectChanges();
  };

  beforeEach(async () => {
    api = jasmine.createSpyObj<DatabaseStatusService>('DatabaseStatusService', ['remotes', 'updateRemote', 'deleteRemote']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    api.remotes.and.resolveTo({ data: storages(), error: null });

    await TestBed.configureTestingModule({
      imports: [DatabaseRemotesComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: DatabaseStatusService, useValue: api },
        { provide: MatDialog, useValue: dialog },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  it('lists the storages with their target, state, error and last check, never a secret', fakeAsync(() => {
    api.remotes.and.resolveTo({
      data: storages([
        storage(),
        storage({
          id: 8,
          name: 'Offsite B',
          repo_key: 3,
          s3_endpoint: 'minio.internal:9000',
          s3_bucket: 'second',
          s3_path: '/pg',
          state: 'error',
          error: 'unable to list the bucket'
        }),
        storage({ id: 9, name: 'Offsite C', repo_key: 4, enabled: false, state: 'disabled', checked_at: null })
      ]),
      error: null
    });
    create();

    expect(element('remotes-table')?.querySelectorAll('tbody tr').length).toBe(3);
    expect(row(7)?.textContent).toContain('Offsite A');
    expect(row(7)?.textContent).toContain('s3.example.com');
    expect(row(7)?.textContent).toContain('my-backups/pgbackrest');
    expect(row(7)?.textContent).toContain('studio_database.remotes.repository');
    expect(inRow(7, 'remote-state')?.className).toContain('sp-pill--ok');
    expect(inRow(7, 'remote-error')).toBeNull();
    expect(inRow(7, 'remote-checked')?.textContent).toContain('studio_database.remote.checked_at');

    expect(inRow(8, 'remote-state')?.className).toContain('sp-pill--danger');
    expect(inRow(8, 'remote-state')?.textContent).toContain('studio_database.remote.states.error');
    expect(inRow(8, 'remote-error')?.textContent).toContain('unable to list the bucket');
    expect(row(8)?.textContent).toContain('second/pg');

    expect(inRow(9, 'remote-state')?.className).not.toContain('sp-pill--');
    expect(inRow(9, 'remote-checked')?.textContent).toContain('studio_database.remotes.never_checked');
    expect(inRow(9, 'remote-toggle')?.querySelector('button')?.getAttribute('aria-checked')).toBe('false');
    expect(inRow(7, 'remote-toggle')?.querySelector('button')?.getAttribute('aria-checked')).toBe('true');

    expect(fixture.nativeElement.textContent).not.toContain('AKIAEXAMPLE');
    expect(element('remotes-add')).not.toBeNull();
    expect(element('remotes-empty')).toBeNull();

    discardPeriodicTasks();
  }));

  it('explains what a remote storage is for when there is none', fakeAsync(() => {
    api.remotes.and.resolveTo({ data: storages([]), error: null });
    create();

    expect(element('remotes-empty')?.textContent).toContain('studio_database.remotes.empty_help');
    expect(element('remotes-table')).toBeNull();
    expect((element('remotes-add') as HTMLButtonElement).disabled).toBeFalse();
    expect(element('remotes-lead')?.textContent).toContain('studio_database.remote.pickup');

    discardPeriodicTasks();
  }));

  it('explains how to set the key instead of the button when it is missing', fakeAsync(() => {
    api.remotes.and.resolveTo({ data: storages([storage()], { key_configured: false }), error: null });
    create();

    expect(element('remotes-key')?.textContent).toContain('studio_database.remote.key_missing');
    expect(fixture.nativeElement.textContent).toContain('BACKUP_SETTINGS_KEY');
    expect(element('remotes-add')).toBeNull();
    // What is stored stays listed; it can only be removed.
    expect((inRow(7, 'remote-edit') as HTMLButtonElement).disabled).toBeTrue();
    expect((inRow(7, 'remote-delete') as HTMLButtonElement).disabled).toBeFalse();

    discardPeriodicTasks();
  }));

  it('says when the storages cannot be read, and keeps the last list when a reload fails', fakeAsync(() => {
    api.remotes.and.resolveTo({ data: storages([], { available: false, reason: 'unsupported' }), error: null });
    create();
    expect(element('remotes-unavailable')?.textContent).toContain('studio_database.reasons.unsupported');
    expect(element('remotes-add')).toBeNull();

    api.remotes.and.resolveTo({ data: storages(), error: null });
    void component.load();
    settle();
    expect(row(7)).not.toBeNull();

    api.remotes.and.resolveTo({ data: null, error: new OpsError('Boom.', 500, 'http_error') });
    void component.load();
    settle();
    expect(element('remotes-error')?.textContent).toContain('Boom.');
    expect(row(7)).not.toBeNull();

    discardPeriodicTasks();
  }));

  it('adds a storage through the dialog and shows it at once', fakeAsync(() => {
    create();
    const added = storage({ id: 8, name: 'Offsite B', repo_key: 3, state: 'pending', checked_at: null });

    dialog.open.and.returnValue(closing(undefined));
    element('remotes-add')?.click();
    settle();
    expect(dialog.open.calls.mostRecent().args[0]).toBe(DatabaseRemoteDialogComponent);
    expect(dialog.open.calls.mostRecent().args[1]?.data).toEqual({ remote: null });
    expect(snackbar.open).not.toHaveBeenCalled();
    expect(changed).toBe(0);

    dialog.open.and.returnValue(closing(added));
    api.remotes.and.returnValue(new Promise(() => undefined));
    element('remotes-add')?.click();
    settle();

    expect(component.remotes()?.items.map((item) => item.id)).toEqual([7, 8]);
    expect(inRow(8, 'remote-state')?.className).toContain('sp-pill--warn');
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_database.remotes.created');
    expect(changed).toBe(1);

    discardPeriodicTasks();
  }));

  it('opens the form of a stored storage', fakeAsync(() => {
    create();
    dialog.open.and.returnValue(closing(storage({ name: 'Renamed' })));

    inRow(7, 'remote-edit')?.click();
    settle();

    expect(dialog.open.calls.mostRecent().args[1]?.data).toEqual({ remote: storage() });
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_database.remotes.saved');
    expect(changed).toBe(1);

    discardPeriodicTasks();
  }));

  it('refuses another storage once the maximum is reached', fakeAsync(() => {
    api.remotes.and.resolveTo({
      data: storages(
        [storage(), storage({ id: 8, name: 'Offsite B', repo_key: 3 })],
        { max: 2 }
      ),
      error: null
    });
    create();

    expect(component.full()).toBeTrue();
    expect((element('remotes-add') as HTMLButtonElement).disabled).toBeTrue();
    expect(element('remotes-lead')?.textContent).toContain('studio_database.remotes.limit');

    discardPeriodicTasks();
  }));

  it('switches a storage off, and puts the switch back when the API refuses', fakeAsync(() => {
    create();
    const toggle = (): HTMLButtonElement => inRow(7, 'remote-toggle')?.querySelector('button') as HTMLButtonElement;

    api.updateRemote.and.resolveTo({ data: null, error: new OpsError('No.', 403, 'reauthentication_required') });
    toggle().click();
    settle();
    expect(api.updateRemote).toHaveBeenCalledOnceWith(7, { enabled: false });
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_database.errors.reauthentication_required');
    expect(toggle().getAttribute('aria-checked')).toBe('true');
    expect(changed).toBe(0);

    api.updateRemote.and.resolveTo({ data: storage({ enabled: false, state: 'pending' }), error: null });
    api.remotes.and.resolveTo({ data: storages([storage({ enabled: false, state: 'pending' })]), error: null });
    toggle().click();
    settle();
    expect(toggle().getAttribute('aria-checked')).toBe('false');
    expect(inRow(7, 'remote-state')?.className).toContain('sp-pill--warn');
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_database.remotes.switched_off');
    expect(changed).toBe(1);

    discardPeriodicTasks();
  }));

  it('removes a storage only once confirmed', fakeAsync(() => {
    create();

    dialog.open.and.returnValue(closing(false));
    inRow(7, 'remote-delete')?.click();
    settle();
    expect(api.deleteRemote).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(true));
    api.deleteRemote.and.resolveTo({ data: null, error: new OpsError('Gone.', 404, 'http_error') });
    inRow(7, 'remote-delete')?.click();
    settle();
    expect(api.deleteRemote).toHaveBeenCalledOnceWith(7);
    expect(snackbar.open.calls.mostRecent().args[0]).toContain('Gone.');
    expect(row(7)).not.toBeNull();

    api.deleteRemote.and.resolveTo({ data: true, error: null });
    api.remotes.and.resolveTo({ data: storages([]), error: null });
    inRow(7, 'remote-delete')?.click();
    settle();
    expect(row(7)).toBeNull();
    expect(element('remotes-empty')).not.toBeNull();
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_database.remotes.deleted');
    expect(changed).toBe(1);

    discardPeriodicTasks();
  }));

  it('follows a pending storage until the backup service has answered', fakeAsync(() => {
    api.remotes.and.resolveTo({ data: storages([storage({ state: 'pending', checked_at: null })]), error: null });
    create();
    expect(component.waiting()).toBeTrue();
    expect(api.remotes).toHaveBeenCalledTimes(1);

    tick(REMOTES_PENDING_POLL_MS);
    expect(api.remotes).toHaveBeenCalledTimes(2);

    api.remotes.and.resolveTo({ data: storages(), error: null });
    tick(REMOTES_PENDING_POLL_MS);
    fixture.detectChanges();
    expect(api.remotes).toHaveBeenCalledTimes(3);
    expect(inRow(7, 'remote-state')?.className).toContain('sp-pill--ok');
    expect(component.waiting()).toBeFalse();

    // Nothing pending: back to the slow reload only.
    tick(REMOTES_PENDING_POLL_MS * 2);
    expect(api.remotes).toHaveBeenCalledTimes(3);
    tick(REMOTES_REFRESH_MS - REMOTES_PENDING_POLL_MS * 4);
    expect(api.remotes).toHaveBeenCalledTimes(4);

    fixture.destroy();
    tick(REMOTES_REFRESH_MS * 3);
    expect(api.remotes).toHaveBeenCalledTimes(4);
  }));
});

describe('DatabaseRemoteDialogComponent', () => {
  let fixture: ComponentFixture<DatabaseRemoteDialogComponent>;
  let component: DatabaseRemoteDialogComponent;
  let api: jasmine.SpyObj<DatabaseStatusService>;
  let dialogRef: jasmine.SpyObj<MatDialogRef<DatabaseRemoteDialogComponent, RemoteStorage>>;

  const element = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  const open = async (stored: RemoteStorage | null): Promise<void> => {
    api = jasmine.createSpyObj<DatabaseStatusService>('DatabaseStatusService', ['createRemote', 'updateRemote']);
    dialogRef = jasmine.createSpyObj<MatDialogRef<DatabaseRemoteDialogComponent, RemoteStorage>>('MatDialogRef', ['close']);

    await TestBed.configureTestingModule({
      imports: [DatabaseRemoteDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: DatabaseStatusService, useValue: api },
        { provide: MatDialogRef, useValue: dialogRef },
        { provide: MAT_DIALOG_DATA, useValue: { remote: stored } }
      ]
    }).compileComponents();

    fixture = TestBed.createComponent(DatabaseRemoteDialogComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  };

  it('keeps the stored secret when the field is left empty', async () => {
    await open(storage());
    api.updateRemote.and.resolveTo({ data: storage({ retention_full: 5 }), error: null });

    expect(element('remote-dialog-title')?.textContent).toContain('studio_database.remotes.dialog.edit_title');
    expect((element('remote-name') as HTMLInputElement).value).toBe('Offsite A');
    expect(element('remote-secret-hint')?.textContent).toContain('studio_database.remote.hints.secret_keep');
    expect((element('remote-secret') as HTMLInputElement).type).toBe('password');
    expect((element('remote-secret') as HTMLInputElement).value).toBe('');

    component.form.controls.retention_full.setValue(5);
    await component.save();

    expect(api.updateRemote.calls.mostRecent().args[0]).toBe(7);
    const sent = api.updateRemote.calls.mostRecent().args[1];
    expect('s3_secret' in sent).toBeFalse();
    expect(sent.retention_full).toBe(5);
    expect(sent.name).toBe('Offsite A');
    expect(sent.s3_bucket).toBe('my-backups');
    expect(api.createRemote).not.toHaveBeenCalled();
    expect(dialogRef.close).toHaveBeenCalledOnceWith(storage({ retention_full: 5 }));

    // A secret typed replaces the stored one.
    component.form.controls.s3_secret.setValue('another-secret');
    await component.save();
    expect(api.updateRemote.calls.mostRecent().args[1].s3_secret).toBe('another-secret');
  });

  it('needs a name, every field and a secret for a new storage', async () => {
    await open(null);

    expect(element('remote-dialog-title')?.textContent).toContain('studio_database.remotes.dialog.add_title');
    expect(element('remote-secret-hint')?.textContent).toContain('studio_database.remote.hints.secret');
    expect(component.form.controls.enabled.value).toBeTrue();
    await component.save();

    expect(api.createRemote).not.toHaveBeenCalled();
    for (const name of ['name', 's3_endpoint', 's3_region', 's3_bucket', 's3_key_id', 's3_secret'] as const) {
      expect(component.form.controls[name].hasError('required')).withContext(name).toBeTrue();
    }

    // Spaces are not a name.
    component.form.patchValue({ ...typed, name: '   ' });
    expect(component.form.controls.name.invalid).toBeTrue();
    await component.save();
    expect(api.createRemote).not.toHaveBeenCalled();
  });

  it('refuses an endpoint with a scheme, a bad bucket, path or retention', async () => {
    await open(storage());
    const controls = component.form.controls;

    controls.s3_endpoint.setValue('http://minio.internal:9000');
    expect(controls.s3_endpoint.hasError('pattern')).toBeTrue();
    controls.s3_endpoint.setValue('minio.internal/path');
    expect(controls.s3_endpoint.hasError('pattern')).toBeTrue();
    controls.s3_endpoint.setValue('minio.internal:9000');
    expect(controls.s3_endpoint.valid).toBeTrue();

    controls.s3_bucket.setValue('My_Bucket');
    expect(controls.s3_bucket.hasError('pattern')).toBeTrue();
    controls.s3_path.setValue('pgbackrest');
    expect(controls.s3_path.hasError('pattern')).toBeTrue();
    controls.retention_full.setValue(31);
    expect(controls.retention_full.hasError('max')).toBeTrue();

    await component.save();
    expect(api.updateRemote).not.toHaveBeenCalled();
  });

  it('sends the typed secret, trimmed fields, and shows what the API refuses', async () => {
    await open(null);
    component.form.setValue({ ...typed, name: ' Offsite B ', s3_region: ' us-east-1 ', s3_secret: ' secret with spaces ' });
    api.createRemote.and.resolveTo({
      data: null,
      error: new OpsError('Invalid.', 422, 'validation_failed', { s3_bucket: ['Another remote storage already points there.'] })
    });

    await component.save();
    fixture.detectChanges();

    expect(api.createRemote).toHaveBeenCalledOnceWith({ ...typed, s3_secret: ' secret with spaces ' });
    expect(dialogRef.close).not.toHaveBeenCalled();
    expect(element('remote-form-error')?.textContent).toContain('studio_database.errors.invalid');
    expect(fixture.nativeElement.textContent).toContain('Another remote storage already points there.');

    // The ninth storage: the reason of the API is shown as it is.
    api.createRemote.and.resolveTo({ data: null, error: new OpsError('There are already 8 remote storages.', 422, 'http_error') });
    await component.save();
    fixture.detectChanges();
    expect(element('remote-form-error')?.textContent).toContain('There are already 8 remote storages.');

    api.createRemote.and.resolveTo({ data: null, error: new OpsError('No.', 403, 'reauthentication_required') });
    await component.save();
    fixture.detectChanges();
    expect(element('remote-form-error')?.textContent).toContain('studio_database.errors.reauthentication_required');

    api.createRemote.and.resolveTo({ data: storage({ id: 8, name: 'Offsite B', repo_key: 3, state: 'pending' }), error: null });
    await component.save();
    expect(dialogRef.close).toHaveBeenCalledTimes(1);
    expect(component.form.controls.s3_secret.value).toBe('');
  });
});

describe('DatabaseRestoreDialogComponent', () => {
  it('confirms only once the word RESTORE is typed', async () => {
    const dialogRef = jasmine.createSpyObj<MatDialogRef<DatabaseRestoreDialogComponent, boolean>>('MatDialogRef', ['close']);
    await TestBed.configureTestingModule({
      imports: [DatabaseRestoreDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: MatDialogRef, useValue: dialogRef },
        { provide: MAT_DIALOG_DATA, useValue: { target: '2026-11-16T12:00:00Z' } }
      ]
    }).compileComponents();
    const fixture = TestBed.createComponent(DatabaseRestoreDialogComponent);
    const component = fixture.componentInstance;
    fixture.detectChanges();
    const button = (): HTMLButtonElement => fixture.nativeElement.querySelector('[data-testid="restore-confirm"]');
    const text: string = fixture.nativeElement.textContent;

    // What is lost is said before anything can be confirmed.
    expect(text).toContain('studio_database.pitr.confirm.lost');
    expect(text).toContain('studio_database.pitr.confirm.restart');
    expect(button().disabled).toBeTrue();

    component.confirm();
    expect(dialogRef.close).not.toHaveBeenCalled();

    for (const typed of ['restore', 'RESTOR', ' RESTORE']) {
      component.typed.set(typed);
      fixture.detectChanges();
      expect(button().disabled).withContext(typed).toBeTrue();
    }

    component.typed.set('RESTORE');
    fixture.detectChanges();
    expect(button().disabled).toBeFalse();
    component.confirm();
    expect(dialogRef.close).toHaveBeenCalledOnceWith(true);
  });
});
