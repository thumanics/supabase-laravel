import { Clipboard } from '@angular/cdk/clipboard';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL, OpsError } from '../ops-http';
import { DATABASE_REFRESH_MS, DatabaseStatusComponent } from './database-status.component';
import {
  ArchivingStatus,
  DatabaseStatus,
  DatabaseStatusService,
  archivingState,
  archivingTone,
  formatSeconds,
  lateAfterSeconds,
  replicaTone
} from './database-status.service';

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
  ...overrides
});

describe('DatabaseStatusService', () => {
  it('reads the state of the database', async () => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    const http = TestBed.inject(HttpTestingController);

    const pending = TestBed.inject(DatabaseStatusService).status();
    http.expectOne({ method: 'GET', url: 'http://api.test/api/studio/database/status' }).flush({ data: status() });

    expect((await pending).data).toEqual(status());
    http.verify();
  });

  it('resolves to an error instead of throwing', async () => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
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

  beforeEach(async () => {
    api = jasmine.createSpyObj<DatabaseStatusService>('DatabaseStatusService', ['status']);
    clipboard = jasmine.createSpyObj<Clipboard>('Clipboard', ['copy']);
    api.status.and.resolveTo({ data: status(), error: null });
    clipboard.copy.and.returnValue(true);

    await TestBed.configureTestingModule({
      imports: [DatabaseStatusComponent],
      providers: [
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: DatabaseStatusService, useValue: api },
        { provide: Clipboard, useValue: clipboard }
      ]
    }).compileComponents();
  });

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
