import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ChangeDetectionStrategy, Component, importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { Subject } from 'rxjs';
import { BackupService, UiBackupState } from 'src/app/services/BackupService';
import { BackupComponent } from '../../backup/backup.component';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { BackupArchivesService, BackupOverview } from './backup-archives.service';
import { BackupsComponent } from './backups.component';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

@Component({ selector: 'vex-backup', template: '', changeDetection: ChangeDetectionStrategy.OnPush })
class BackupStubComponent {}

const overview = (overrides: Partial<BackupOverview> = {}): BackupOverview => ({
  archives: [
    { name: '2026-11-10-02-00-00.zip', size: 1536, last_modified: '2026-11-10T02:00:00+00:00' },
    { name: '2026-11-09-02-00-00.zip', size: 1024, last_modified: '2026-11-09T02:00:00+00:00' }
  ],
  disk: 'local',
  running: false,
  schedule: { enabled: true, run_at: '02:00', clean_at: '01:30', only_db: false, timezone: 'UTC' },
  retention: { keep_all_days: 7, keep_daily_days: 16, keep_weekly_weeks: 8, keep_monthly_months: 4, keep_yearly_years: 2 },
  restore: { doc: 'docs/RESTAURATION.md', command: 'php artisan backup:restore latest' },
  ...overrides
});

describe('BackupArchivesService', () => {
  let service: BackupArchivesService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }]
    });
    service = TestBed.inject(BackupArchivesService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads the archives, the schedule and the retention', async () => {
    const state = overview();
    const pending = service.overview();
    http.expectOne('http://api.test/api/backup/archives').flush({
      data: state.archives,
      meta: { disk: 'local', running: true, schedule: state.schedule, retention: state.retention, restore: state.restore }
    });

    expect((await pending).data).toEqual({ ...state, running: true });
  });

  it('tolerates an answer without meta', async () => {
    const pending = service.overview();
    http.expectOne('http://api.test/api/backup/archives').flush({ data: [] });

    expect((await pending).data).toEqual({ archives: [], disk: '', running: false, schedule: null, retention: null, restore: null });
  });

  it('asks for a download link by archive name', async () => {
    const pending = service.link('2026-11-10-02-00-00.zip');
    const request = http.expectOne('http://api.test/api/backup/archives/2026-11-10-02-00-00.zip/link');
    expect(request.request.method).toBe('POST');
    request.flush({ data: { name: '2026-11-10-02-00-00.zip', url: 'http://api.test/signed', expires_at: '2026-11-11T10:05:00+00:00' } });

    expect((await pending).data?.url).toBe('http://api.test/signed');
  });
});

describe('BackupsComponent', () => {
  let fixture: ComponentFixture<BackupsComponent>;
  let component: BackupsComponent;
  let archives: jasmine.SpyObj<BackupArchivesService>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;
  let uiState: Subject<UiBackupState>;
  let open: jasmine.Spy;

  beforeEach(async () => {
    archives = jasmine.createSpyObj<BackupArchivesService>('BackupArchivesService', ['overview', 'link']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    uiState = new Subject<UiBackupState>();
    archives.overview.and.resolveTo({ data: overview(), error: null });
    open = spyOn(window, 'open');

    await TestBed.configureTestingModule({
      imports: [BackupsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: BackupArchivesService, useValue: archives },
        { provide: BackupService, useValue: { uiState$: uiState.asObservable() } },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    })
      .overrideComponent(BackupsComponent, {
        remove: { imports: [BackupComponent] },
        add: { imports: [BackupStubComponent] }
      })
      .compileComponents();

    fixture = TestBed.createComponent(BackupsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('lists the archives with the schedule, the retention and the restore reminder', () => {
    const element: HTMLElement = fixture.nativeElement;
    const rows = element.querySelectorAll('[data-testid="backup-archives"] tbody tr');

    expect(rows.length).toBe(2);
    expect(rows[0].textContent).toContain('2026-11-10-02-00-00.zip');
    expect(rows[0].textContent).toContain('1.5');
    expect(element.querySelector('[data-testid="backup-schedule"]')?.textContent).toContain('02:00');
    expect(element.querySelector('[data-testid="backup-retention"]')).not.toBeNull();
    expect(element.querySelector('[data-testid="backup-restore"]')?.textContent).toContain('docs/RESTAURATION.md');
    expect(element.querySelector('[data-testid="backup-restore"]')?.textContent).toContain('backup:restore');
    expect(element.querySelector('vex-backup')).not.toBeNull();
    expect(element.querySelector('[data-testid="backup-running"]')).toBeNull();
  });

  it('downloads an archive through the signed link', async () => {
    archives.link.and.resolveTo({
      data: { name: '2026-11-10-02-00-00.zip', url: 'http://api.test/signed', expires_at: '2026-11-11T10:05:00+00:00' },
      error: null
    });

    await component.download(overview().archives[0]);

    expect(archives.link).toHaveBeenCalledOnceWith('2026-11-10-02-00-00.zip');
    expect(open).toHaveBeenCalledOnceWith('http://api.test/signed', '_self');
    expect(component.busy()).toBeNull();
  });

  it('opens nothing when the link is refused', async () => {
    archives.link.and.resolveTo({ data: null, error: new OpsError('Backup archive not found.', 404, 'http_error') });

    await component.download(overview().archives[0]);

    expect(open).not.toHaveBeenCalled();
    expect(snackbar.open.calls.mostRecent().args[0]).toContain('Backup archive not found.');
  });

  it('lists again once a backup completes', async () => {
    archives.overview.calls.reset();

    uiState.next({ status: 'dispatched', message: '' });
    expect(archives.overview).not.toHaveBeenCalled();

    uiState.next({ status: 'completed', message: 'done' });
    await fixture.whenStable();
    expect(archives.overview).toHaveBeenCalledTimes(1);
  });

  it('shows an empty list, a running backup and a failed load', async () => {
    archives.overview.and.resolveTo({ data: overview({ archives: [], running: true, schedule: null, restore: null }), error: null });
    await component.load();
    fixture.detectChanges();
    const element: HTMLElement = fixture.nativeElement;

    expect(element.querySelector('[data-testid="backup-archives"]')?.textContent).toContain('studio_backups.archives.empty');
    expect(element.querySelector('[data-testid="backup-running"]')).not.toBeNull();
    expect(element.querySelector('[data-testid="backup-schedule"]')).toBeNull();

    archives.overview.and.resolveTo({ data: null, error: new OpsError('Forbidden.', 403, 'forbidden') });
    await component.load();
    fixture.detectChanges();
    expect(element.querySelector('[role="alert"]')?.textContent).toContain('Forbidden.');
  });
});
