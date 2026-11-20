import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { TranslateModule } from '@ngx-translate/core';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { OfflineCache } from 'src/app/core/offline/offline-cache.service';
import { PushService } from 'src/app/core/offline/push.service';
import { StorageBudgetService, StorageReport } from 'src/app/core/offline/storage-budget.service';
import { SyncService, TableSyncStatus } from 'src/app/core/offline/sync.service';
import { SyncSettingsComponent } from './sync-settings.component';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

describe('SyncSettingsComponent', () => {
  let fixture: ComponentFixture<SyncSettingsComponent>;
  let syncAll: jasmine.Spy;
  const online = signal(true);
  const running = signal(false);
  const status = signal<TableSyncStatus[]>([]);
  const report = signal<StorageReport | null>(null);
  const pushRunning = signal(false);
  let sendNow: jasmine.Spy;

  const line = (table: string, extra: Partial<TableSyncStatus> = {}): TableSyncStatus => ({
    table,
    rows: 0,
    lastPullAt: null,
    cursor: 'none',
    ready: false,
    syncing: false,
    error: null,
    sweeping: false,
    ...extra
  });

  const text = (id: string): string => (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${id}"]`)?.textContent?.replace(/\s+/g, ' ').trim() ?? '';

  beforeEach(async () => {
    syncAll = jasmine.createSpy('syncAll').and.resolveTo();
    online.set(true);
    running.set(false);
    report.set(null);
    pushRunning.set(false);
    sendNow = jasmine.createSpy('sendNow').and.resolveTo();
    status.set([line('countries', { rows: 12, lastPullAt: 1_760_000_000_000, cursor: 'current', ready: true }), line('menus', { error: 'HTTP 403' })]);

    await TestBed.configureTestingModule({
      imports: [SyncSettingsComponent, TranslateModule.forRoot()],
      providers: [
        ...providePageToolbarTesting(),
        { provide: SyncService, useValue: { status, running, syncAll } },
        { provide: PushService, useValue: { running: pushRunning, paused: signal(null), sendNow } },
        { provide: ConnectivityService, useValue: { online } },
        {
          provide: OfflineCache,
          useValue: {
            revision: signal(0),
            lastFetchAt: signal(null),
            stale: signal(false),
            summary: () => Promise.resolve([]),
            timestamp: () => Date.now(),
            currentUserId: () => null,
            captureOwner: () => null
          }
        },
        {
          provide: StorageBudgetService,
          useValue: {
            report,
            persisted: signal(null),
            persistSupported: signal(false),
            warning: signal(false),
            full: signal(false),
            degraded: signal(null),
            refresh: () => Promise.resolve(null),
            persist: () => Promise.resolve(null)
          }
        }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(SyncSettingsComponent);
    fixture.detectChanges();
  });

  it('shows rows, last pull and cursor state per table', () => {
    expect(text('pull-countries')).toContain('12');
    expect(text('pull-countries')).toContain('offline.sync.pull.cursor.current');
    expect(text('pull-menus')).toContain('offline.sync.pull.never');
    expect(text('pull-menus')).toContain('offline.sync.pull.error');
  });

  it('synchronises everything or one table on demand', () => {
    (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('[data-testid="pull-now"]')!.click();
    expect(syncAll).toHaveBeenCalledWith();

    (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('[data-testid="pull-now-menus"]')!.click();
    expect(syncAll).toHaveBeenCalledWith('menus');
  });

  it('disables the buttons while offline or running', () => {
    online.set(false);
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('[data-testid="pull-now"]')!.disabled).toBeTrue();

    online.set(true);
    running.set(true);
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('[data-testid="pull-now-menus"]')!.disabled).toBeTrue();
  });

  it('puts the title, "send now" and "clear" in the secondary toolbar, not in a page header of its own', () => {
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.sp-header')).toBeNull();
    const bar = el.querySelector('vex-page-toolbar')!;
    expect(bar.querySelector('h1')?.textContent).toContain('offline.sync.title');
    expect(bar.querySelector('[data-testid="outbox-send-now"]')).not.toBeNull();
    expect(bar.querySelector('[data-testid="sync-clear"]')).not.toBeNull();
  });

  it('shows the six tiles: network, waiting, conflicts, refused, files and storage', () => {
    const tiles = [...(fixture.nativeElement as HTMLElement).querySelectorAll('[data-testid="sync-kpis"] > .sp-kpi')].map((tile) => tile.getAttribute('data-testid'));
    expect(tiles).toEqual(['kpi-network', 'kpi-pending', 'kpi-conflicts', 'kpi-refused', 'kpi-files', 'kpi-storage']);
    expect(text('sync-status')).toContain('offline.sync.online');
    expect(text('kpi-pending')).toContain('0');
  });

  it('fills the storage tile with a bar of the device quota', () => {
    report.set({ used: 1024, budget: 4096, usage: 250, quota: 1000, byTable: {}, outbox: 0, pool: 0, uploads: 0, files: 0, chat: 0 });
    fixture.detectChanges();
    const bar = (fixture.nativeElement as HTMLElement).querySelector('[data-testid="kpi-storage"] mat-progress-bar');
    expect(bar?.getAttribute('aria-valuenow')).toBe('25');
    expect(text('kpi-storage')).toContain('1.0 KB');
  });

  it('keeps "send now" disabled while nothing waits', () => {
    const button = () => (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('[data-testid="outbox-send-now"]')!;
    expect(button().disabled).toBeTrue();
  });
});
