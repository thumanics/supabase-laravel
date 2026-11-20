import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNativeDateAdapter } from '@angular/material/core';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { OpsDetailData } from '../ops-detail-dialog.component';
import { OpsError, OpsPage, OpsResult } from '../ops-http';
import { JobsComponent } from './jobs.component';
import { JobHistoryEntry, JobsService } from './jobs.service';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

const job = (overrides: Partial<JobHistoryEntry> = {}): JobHistoryEntry => ({
  id: 1,
  uuid: 'uuid-1',
  job_id: '1',
  type: 'App\\Jobs\\SendReport',
  queue: 'high',
  connection: 'redis',
  status: 'failed',
  attempts: 3,
  progress_now: null,
  progress_max: null,
  started_at: '2026-11-10T10:00:00+00:00',
  finished_at: '2026-11-10T10:00:02+00:00',
  duration_ms: 2000,
  error: 'RuntimeException: boom',
  payload: { class: 'App\\Jobs\\SendReport' },
  output: null,
  user: null,
  created_at: '2026-11-10T10:00:00+00:00',
  updated_at: '2026-11-10T10:00:02+00:00',
  ...overrides
});

describe('JobsComponent', () => {
  let fixture: ComponentFixture<JobsComponent>;
  let component: JobsComponent;
  let jobs: jasmine.SpyObj<JobsService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  beforeEach(async () => {
    jobs = jasmine.createSpyObj<JobsService>('JobsService', ['list', 'get', 'retry'], { horizonUrl: 'http://api.test/horizon' });
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    jobs.list.and.resolveTo({
      data: { items: [job(), job({ id: 2, status: 'finished', error: null })], total: 2, page: 1, perPage: 25 },
      error: null
    });

    await TestBed.configureTestingModule({
      imports: [JobsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideNativeDateAdapter(),
        { provide: JobsService, useValue: jobs },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    fixture = TestBed.createComponent(JobsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('lists the history, links to Horizon and offers the retry on failed jobs only', () => {
    const host: HTMLElement = fixture.nativeElement;

    expect(host.querySelectorAll('tr[mat-row]').length).toBe(2);
    expect(host.textContent).toContain('SendReport');
    expect(host.querySelector('a[target="_blank"]')?.getAttribute('href')).toBe('http://api.test/horizon');
    expect(host.querySelectorAll('button[aria-label="studio_ops.jobs.retry"]').length).toBe(1);
  });

  it('sends the filters and goes back to the first page', async () => {
    component.page.set(3);
    component.filters.patchValue({ status: 'failed', queue: ' high ', type: 'Report', from: new Date(2026, 10, 1), to: new Date(2026, 10, 2) });

    component.applyFilters();
    await fixture.whenStable();

    const filters = jobs.list.calls.mostRecent().args[0];
    expect(filters).toEqual(jasmine.objectContaining({ status: 'failed', queue: 'high', type: 'Report', page: 1, per_page: 25 }));
    expect(new Date(filters?.from as string).getDate()).toBe(1);
    expect(new Date(filters?.to as string).getHours()).toBe(23);
  });

  it('ignores the answer of a listing that a newer one replaced', async () => {
    let answerOld: (value: OpsResult<OpsPage<JobHistoryEntry>>) => void = () => undefined;
    jobs.list.and.returnValues(
      new Promise((resolve) => (answerOld = resolve)),
      Promise.resolve({ data: { items: [], total: 0, page: 2, perPage: 25 }, error: null })
    );

    const old = component.load();
    component.page.set(2);
    await component.load();
    expect(component.rows()).toEqual([]);

    // The first request answers last: its rows must not replace the newer ones.
    answerOld({ data: { items: [job()], total: 1, page: 1, perPage: 25 }, error: null });
    await old;

    expect(component.rows()).toEqual([]);
    expect(component.total()).toBe(0);
    expect(component.loading()).toBeFalse();
  });

  it('follows the paginator', async () => {
    component.onPage({ pageIndex: 2, pageSize: 50, length: 200 });
    await fixture.whenStable();

    expect(jobs.list.calls.mostRecent().args[0]).toEqual(jasmine.objectContaining({ page: 3, per_page: 50 }));
  });

  it('opens the detail read from the API, with the error, the duration and the attempts', async () => {
    jobs.get.and.resolveTo({ data: job({ attempts: 4 }), error: null });
    await component.openDetail(job());

    expect(jobs.get).toHaveBeenCalledOnceWith(1);
    let data = dialog.open.calls.mostRecent().args[1]?.data as OpsDetailData;
    expect(data.rows).toContain({ label: 'studio_ops.jobs.columns.attempts', value: 4 });

    // The row of the listing is the fallback when the detail cannot be read.
    jobs.get.and.resolveTo({ data: null, error: new OpsError('Gone.', 404, 'http_error') });
    await component.openDetail(job());

    data = dialog.open.calls.mostRecent().args[1]?.data as OpsDetailData;
    expect(data.title).toBe('SendReport #1');
    expect(data.rows).toContain({ label: 'studio_ops.jobs.columns.attempts', value: 3 });
    expect(data.rows).toContain({ label: 'studio_ops.jobs.columns.duration', value: '2.0 s' });
    expect(data.blocks?.[0]).toEqual({ label: 'studio_ops.jobs.detail.error', content: 'RuntimeException: boom' });
  });

  it('retries a failed job then reloads the list', async () => {
    jobs.retry.and.resolveTo({ data: job({ status: 'queued' }), error: null });
    jobs.list.calls.reset();

    await component.retry(job());

    expect(jobs.retry).toHaveBeenCalledOnceWith(1);
    expect(jobs.list).toHaveBeenCalledTimes(1);
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_ops.jobs.retried');
  });

  it('explains a job that can no longer be retried and never retries a finished one', async () => {
    jobs.retry.and.resolveTo({ data: null, error: new OpsError('Gone.', 409, 'conflict') });

    await component.retry(job());
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_ops.jobs.retry_conflict');

    jobs.retry.calls.reset();
    await component.retry(job({ status: 'finished' }));
    expect(jobs.retry).not.toHaveBeenCalled();
  });

  it('shows the error of a refused listing', async () => {
    jobs.list.and.resolveTo({ data: null, error: new OpsError('Forbidden.', 403, 'forbidden') });

    await component.load();
    fixture.detectChanges();

    expect(component.rows()).toEqual([]);
    expect(fixture.nativeElement.querySelector('[role="alert"]')?.textContent).toContain('Forbidden.');
  });
});
