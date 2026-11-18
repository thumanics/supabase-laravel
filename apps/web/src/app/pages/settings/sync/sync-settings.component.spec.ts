import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { TranslateModule } from '@ngx-translate/core';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { OfflineCache } from 'src/app/core/offline/offline-cache.service';
import { StorageBudgetService } from 'src/app/core/offline/storage-budget.service';
import { SyncService, TableSyncStatus } from 'src/app/core/offline/sync.service';
import { SyncSettingsComponent } from './sync-settings.component';

describe('SyncSettingsComponent (pull section)', () => {
  let fixture: ComponentFixture<SyncSettingsComponent>;
  let syncAll: jasmine.Spy;
  const online = signal(true);
  const running = signal(false);
  const status = signal<TableSyncStatus[]>([]);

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
    status.set([line('countries', { rows: 12, lastPullAt: 1_760_000_000_000, cursor: 'current', ready: true }), line('menus', { error: 'HTTP 403' })]);

    await TestBed.configureTestingModule({
      imports: [SyncSettingsComponent, TranslateModule.forRoot()],
      providers: [
        { provide: SyncService, useValue: { status, running, syncAll } },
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
            report: signal(null),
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
});
