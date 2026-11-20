import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideNativeDateAdapter } from '@angular/material/core';
import { MatDialog } from '@angular/material/dialog';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { CronService } from '../cron/cron.service';
import { OpsDetailData } from '../ops-detail-dialog.component';
import { WebhookDelivery, WebhooksService } from '../webhooks/webhooks.service';
import { LogsComponent, detailOf } from './logs.component';
import { OpsPage, OpsResult } from '../ops-http';
import { LogEntry, LogsService, activityEntry, deliveryEntry } from './logs.service';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

const ACTIVITY: LogEntry = activityEntry({
  id: 1,
  log_name: 'default',
  description: 'logged in',
  event: 'login',
  subject_id: null,
  subject_type: null,
  causer_id: 4,
  causer_type: 'Ada',
  properties: { ip: '127.0.0.1' },
  created_at: '2026-11-10 10:00:00',
  updated_at: '2026-11-10 10:00:00'
});

const DELIVERY: WebhookDelivery = {
  id: 7,
  webhook_id: 3,
  event_id: 'evt-1',
  attempt: 1,
  manual: false,
  type: 'INSERT',
  table: 'notes',
  status: 'failed',
  response_status: 500,
  error: 'HTTP 500',
  duration_ms: 42,
  scheduled_at: '2026-11-10T10:00:00.000Z',
  completed_at: null,
  created_at: '2026-11-10T10:00:00.000Z'
};

describe('LogsComponent', () => {
  let fixture: ComponentFixture<LogsComponent>;
  let component: LogsComponent;
  let logs: jasmine.SpyObj<LogsService>;
  let webhooks: jasmine.SpyObj<WebhooksService>;
  let cron: jasmine.SpyObj<CronService>;
  let dialog: jasmine.SpyObj<MatDialog>;

  beforeEach(async () => {
    logs = jasmine.createSpyObj<LogsService>('LogsService', ['list', 'users']);
    webhooks = jasmine.createSpyObj<WebhooksService>('WebhooksService', ['list', 'delivery']);
    cron = jasmine.createSpyObj<CronService>('CronService', ['list']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);

    logs.list.and.resolveTo({ data: { items: [ACTIVITY], total: 1, page: 1, perPage: 25 }, error: null });
    logs.users.and.resolveTo({ data: [{ id: 4, name: 'Ada Lovelace', email: 'ada@example.test' }], error: null });
    webhooks.list.and.resolveTo({ data: [{ id: 3, name: 'CRM' } as never], error: null });
    cron.list.and.resolveTo({ data: { items: [{ id: 2, name: 'prune' } as never], total: 1, page: 1, perPage: 100 }, error: null });

    await TestBed.configureTestingModule({
      imports: [LogsComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideNativeDateAdapter(),
        { provide: LogsService, useValue: logs },
        { provide: WebhooksService, useValue: webhooks },
        { provide: CronService, useValue: cron }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    fixture = TestBed.createComponent(LogsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('opens on the activity journal with its user filter', () => {
    expect(logs.list.calls.first().args[0]).toEqual(jasmine.objectContaining({ source: 'activity', page: 1, perPage: 25 }));
    expect(component.users().length).toBe(1);
    expect(fixture.nativeElement.querySelectorAll('tr[mat-row]').length).toBe(1);
    expect(fixture.nativeElement.textContent).toContain('logged in');
    expect(fixture.nativeElement.textContent).toContain('Ada');
  });

  it('ignores the answer of a listing that a newer one replaced', async () => {
    let answerOld: (value: OpsResult<OpsPage<LogEntry>>) => void = () => undefined;
    logs.list.and.returnValues(
      new Promise((resolve) => (answerOld = resolve)),
      Promise.resolve({ data: { items: [], total: 0, page: 2, perPage: 25 }, error: null })
    );

    const old = component.load();
    component.page.set(2);
    await component.load();
    expect(component.rows()).toEqual([]);

    // The first request answers last: its rows must not replace the newer ones.
    answerOld({ data: { items: [ACTIVITY], total: 1, page: 1, perPage: 25 }, error: null });
    await old;

    expect(component.rows()).toEqual([]);
    expect(component.total()).toBe(0);
    expect(component.loading()).toBeFalse();
  });

  it('filters the activity journal by user, event, text and period', async () => {
    component.filters.patchValue({ userId: 4, status: ' login ', search: 'profile', from: new Date(2026, 10, 1) });

    component.applyFilters();
    await fixture.whenStable();

    const filters = logs.list.calls.mostRecent().args[0];
    expect(filters).toEqual(jasmine.objectContaining({ source: 'activity', userId: 4, status: 'login', search: 'profile', page: 1 }));
    expect(filters.from).toBeTruthy();
    expect(filters.to).toBeNull();
  });

  it('switches to the deliveries of the first webhook and drops the filters of the other journal', async () => {
    component.filters.patchValue({ userId: 4, status: 'login' });

    await component.setSource('webhook');
    fixture.detectChanges();

    expect(component.statuses()).toEqual(['pending', 'succeeded', 'failed']);
    expect(logs.list.calls.mostRecent().args[0]).toEqual(
      jasmine.objectContaining({ source: 'webhook', parentId: 3, userId: null, status: null, page: 1 })
    );
  });

  it('reads the runs of the first scheduled job', async () => {
    await component.setSource('cron');

    expect(component.parents()).toEqual([{ id: 2, label: 'prune' }]);
    expect(logs.list.calls.mostRecent().args[0]).toEqual(jasmine.objectContaining({ source: 'cron', parentId: 2 }));
  });

  it('fetches the payload of a delivery before showing its detail', async () => {
    webhooks.delivery.and.resolveTo({ data: { ...DELIVERY, payload: { type: 'INSERT' }, response_body: 'down' }, error: null });

    await component.openDetail(deliveryEntry(DELIVERY));

    expect(webhooks.delivery).toHaveBeenCalledOnceWith(3, 7);
    const data = dialog.open.calls.mostRecent().args[1]?.data as OpsDetailData;
    expect(data.blocks).toContain({ label: 'studio_ops.webhooks.deliveries.payload', content: { type: 'INSERT' } });
    expect(data.blocks).toContain({ label: 'studio_ops.webhooks.deliveries.response_body', content: 'down' });
  });

  it('describes an activity line without any extra request', async () => {
    await component.openDetail(ACTIVITY);

    expect(webhooks.delivery).not.toHaveBeenCalled();
    expect(detailOf(ACTIVITY).rows).toContain({ label: 'studio_ops.logs.columns.actor', value: 'Ada' });
    expect(detailOf(ACTIVITY).blocks?.[0].content).toEqual({ ip: '127.0.0.1' });
  });
});
