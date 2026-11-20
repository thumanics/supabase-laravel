import { Clipboard } from '@angular/cdk/clipboard';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { of } from 'rxjs';
import { OpsError } from '../ops-http';
import { WebhookDeliveriesDialogComponent, deliveryDetail } from './webhook-deliveries-dialog.component';
import {
  WebhookDialogComponent,
  WebhookDialogData,
  generateSecret,
  parseHeaders,
  webhookUrlValidator
} from './webhook-dialog.component';
import { WebhooksComponent } from './webhooks.component';
import { Webhook, WebhookDelivery, WebhookTable, WebhooksService } from './webhooks.service';
import { providePageToolbarTesting } from '../../../../shared/page-toolbar/page-toolbar.testing';

const TABLES: WebhookTable[] = [
  { table: 'notes', events: ['insert', 'update', 'delete'] },
  { table: 'audit', events: ['insert'] }
];

const webhook = (overrides: Partial<Webhook> = {}): Webhook => ({
  id: 3,
  name: 'CRM',
  table: 'notes',
  events: ['insert', 'update'],
  url: 'https://hooks.example.com/notes',
  enabled: true,
  headers: { 'X-Api-Key': 'abc' },
  timeout_seconds: null,
  created_at: null,
  updated_at: null,
  ...overrides
});

const delivery = (overrides: Partial<WebhookDelivery> = {}): WebhookDelivery => ({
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
  created_at: '2026-11-10T10:00:00.000Z',
  ...overrides
});

const closing = (result: unknown) => ({ afterClosed: () => of(result) }) as never;

describe('WebhooksComponent', () => {
  let fixture: ComponentFixture<WebhooksComponent>;
  let component: WebhooksComponent;
  let webhooks: jasmine.SpyObj<WebhooksService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  beforeEach(async () => {
    webhooks = jasmine.createSpyObj<WebhooksService>('WebhooksService', ['list', 'tables', 'update', 'remove', 'test']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    webhooks.list.and.resolveTo({ data: [webhook()], error: null });
    webhooks.tables.and.resolveTo({ data: TABLES, error: null });

    await TestBed.configureTestingModule({
      imports: [WebhooksComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: WebhooksService, useValue: webhooks },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    fixture = TestBed.createComponent(WebhooksComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('lists the webhooks without ever showing a secret', () => {
    const text: string = fixture.nativeElement.textContent;

    expect(fixture.nativeElement.querySelectorAll('tr[mat-row]').length).toBe(1);
    expect(text).toContain('CRM');
    expect(text).toContain('INSERT, UPDATE');
    expect(text).toContain('https://hooks.example.com/notes');
  });

  it('opens the editor with the published tables, not closable by a stray click', async () => {
    dialog.open.and.returnValue(closing(webhook({ id: 4 })));
    webhooks.list.calls.reset();

    await component.openEditor();

    const [type, config] = dialog.open.calls.mostRecent().args;
    expect(type).toBe(WebhookDialogComponent);
    expect(config?.disableClose).toBeTrue();
    expect(config?.data).toEqual({ webhook: undefined, tables: TABLES });
    expect(webhooks.list).toHaveBeenCalledTimes(1);
  });

  it('sends a test delivery and says how the endpoint answered', async () => {
    webhooks.test.and.resolveTo({ data: delivery({ status: 'succeeded', response_status: 200, error: null }), error: null });
    await component.sendTest(webhook());
    expect(webhooks.test).toHaveBeenCalledOnceWith(3);
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_ops.webhooks.test_succeeded');

    webhooks.test.and.resolveTo({ data: delivery(), error: null });
    await component.sendTest(webhook());
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_ops.webhooks.test_failed');
    expect(component.busy()).toBeNull();
  });

  it('enables or disables a webhook in place', async () => {
    webhooks.update.and.resolveTo({ data: webhook({ enabled: false }), error: null });

    await component.toggle(webhook(), false);

    expect(webhooks.update).toHaveBeenCalledOnceWith(3, { enabled: false });
    expect(component.rows()[0].enabled).toBeFalse();
  });

  it('opens the deliveries of a webhook', () => {
    component.openDeliveries(webhook());

    expect(dialog.open.calls.mostRecent().args[0]).toBe(WebhookDeliveriesDialogComponent);
    expect(dialog.open.calls.mostRecent().args[1]?.data).toEqual(webhook());
  });

  it('deletes only after the confirmation', async () => {
    dialog.open.and.returnValue(closing(false));
    await component.remove(webhook());
    expect(webhooks.remove).not.toHaveBeenCalled();

    dialog.open.and.returnValue(closing(true));
    webhooks.remove.and.resolveTo({ data: true, error: null });
    await component.remove(webhook());
    expect(webhooks.remove).toHaveBeenCalledOnceWith(3);
  });
});

describe('WebhookDialogComponent', () => {
  let fixture: ComponentFixture<WebhookDialogComponent>;
  let component: WebhookDialogComponent;
  let webhooks: jasmine.SpyObj<WebhooksService>;
  let dialogRef: jasmine.SpyObj<MatDialogRef<WebhookDialogComponent, Webhook>>;
  let clipboard: jasmine.SpyObj<Clipboard>;

  function create(data: WebhookDialogData): void {
    TestBed.configureTestingModule({
      imports: [WebhookDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: WebhooksService, useValue: webhooks },
        { provide: MatDialogRef, useValue: dialogRef },
        { provide: Clipboard, useValue: clipboard },
        { provide: MAT_DIALOG_DATA, useValue: data }
      ]
    });
    fixture = TestBed.createComponent(WebhookDialogComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  beforeEach(() => {
    webhooks = jasmine.createSpyObj<WebhooksService>('WebhooksService', ['create', 'update']);
    dialogRef = jasmine.createSpyObj<MatDialogRef<WebhookDialogComponent, Webhook>>('MatDialogRef', ['close']);
    clipboard = jasmine.createSpyObj<Clipboard>('Clipboard', ['copy']);
    clipboard.copy.and.returnValue(true);
  });

  it('offers only the events the publication of the table captures', () => {
    create({ tables: TABLES });

    component.form.controls.table.setValue('notes');
    component.form.controls.events.setValue(['insert', 'delete']);
    expect(component.events()).toEqual(['insert', 'update', 'delete']);

    component.form.controls.table.setValue('audit');
    component['onTableChange']();
    expect(component.events()).toEqual(['insert']);
    expect(component.form.controls.events.value).toEqual(['insert']);
  });

  it('validates the URL and the headers on the client', () => {
    create({ tables: TABLES });

    component.form.controls.url.setValue('ftp://example.com');
    expect(component.form.controls.url.hasError('url')).toBeTrue();
    component.form.controls.url.setValue('https://hooks.example.com/x');
    expect(component.form.controls.url.valid).toBeTrue();

    component.form.controls.headers.setValue('{"X-Api-Key": 1}');
    expect(component.form.controls.headers.hasError('json')).toBeTrue();

    expect(webhookUrlValidator({ value: 'not a url' } as never)).toEqual({ url: true });
    expect(parseHeaders('')).toBeNull();
    expect(parseHeaders('{"A": "b"}')).toEqual({ A: 'b' });
    expect(parseHeaders('[]')).toBeUndefined();
  });

  it('shows the secret of a new webhook once, then closes without it', async () => {
    create({ tables: TABLES });
    const secret = 'a'.repeat(64);
    webhooks.create.and.resolveTo({ data: webhook({ secret }), error: null });

    component.form.patchValue({ name: 'CRM', table: 'notes', events: ['insert'], url: 'https://hooks.example.com/notes' });
    await component.save();
    fixture.detectChanges();

    expect(webhooks.create).toHaveBeenCalledOnceWith(
      jasmine.objectContaining({ name: 'CRM', table: 'notes', events: ['insert'], headers: null })
    );
    expect(webhooks.create.calls.mostRecent().args[0].secret).toBeUndefined();
    expect(dialogRef.close).not.toHaveBeenCalled();
    expect(fixture.nativeElement.querySelector('[data-testid="webhook-secret"]').textContent).toBe(secret);

    component.copySecret();
    expect(clipboard.copy).toHaveBeenCalledOnceWith(secret);
    expect(component.copied()).toBeTrue();

    component.done();
    const closedWith = dialogRef.close.calls.mostRecent().args[0];
    expect(closedWith?.id).toBe(3);
    expect(closedWith?.secret).toBeUndefined();
  });

  it('edits without touching the secret unless a rotation is asked', async () => {
    create({ webhook: webhook(), tables: TABLES });
    webhooks.update.and.resolveTo({ data: webhook({ name: 'CRM v2' }), error: null });

    component.form.controls.name.setValue('CRM v2');
    await component.save();

    expect(webhooks.update.calls.mostRecent().args[1].secret).toBeUndefined();
    expect(dialogRef.close).toHaveBeenCalledOnceWith(webhook({ name: 'CRM v2' }));
  });

  it('rotates the secret with a random value and reveals the new one', async () => {
    create({ webhook: webhook(), tables: TABLES });
    webhooks.update.and.callFake(async (_id, input) => ({ data: webhook({ secret: input.secret }), error: null }));

    component.form.controls.rotate_secret.setValue(true);
    await component.save();

    const sent = webhooks.update.calls.mostRecent().args[1].secret;
    expect(sent).toMatch(/^[0-9a-f]{64}$/);
    expect(component.revealed()?.secret).toBe(sent);
    expect(generateSecret()).not.toBe(generateSecret());
  });

  it('keeps the dialog open and shows the messages of the API on a refusal', async () => {
    create({ tables: TABLES });
    webhooks.create.and.resolveTo({
      data: null,
      error: new OpsError('Invalid.', 422, 'validation_failed', { url: ['The url must not target a private address.'] })
    });

    component.form.patchValue({ name: 'CRM', table: 'notes', events: ['insert'], url: 'https://10.0.0.1/x' });
    await component.save();
    fixture.detectChanges();

    expect(dialogRef.close).not.toHaveBeenCalled();
    expect(fixture.nativeElement.textContent).toContain('must not target a private address');
  });
});

describe('WebhookDeliveriesDialogComponent', () => {
  let fixture: ComponentFixture<WebhookDeliveriesDialogComponent>;
  let component: WebhookDeliveriesDialogComponent;
  let webhooks: jasmine.SpyObj<WebhooksService>;
  let dialog: jasmine.SpyObj<MatDialog>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  beforeEach(async () => {
    webhooks = jasmine.createSpyObj<WebhooksService>('WebhooksService', ['deliveries', 'delivery', 'replay']);
    dialog = jasmine.createSpyObj<MatDialog>('MatDialog', ['open']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);
    webhooks.deliveries.and.resolveTo({ data: { items: [delivery()], total: 1, page: 1, perPage: 10 }, error: null });

    await TestBed.configureTestingModule({
      imports: [WebhookDeliveriesDialogComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: WebhooksService, useValue: webhooks },
        { provide: MatSnackBar, useValue: snackbar },
        { provide: MAT_DIALOG_DATA, useValue: webhook() }
      ]
    })
      .overrideProvider(MatDialog, { useValue: dialog })
      .compileComponents();

    fixture = TestBed.createComponent(WebhookDeliveriesDialogComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('lists the deliveries with their status, code and duration', () => {
    const text: string = fixture.nativeElement.textContent;

    expect(webhooks.deliveries).toHaveBeenCalledOnceWith(3, { status: null, page: 1, per_page: 10 });
    expect(text).toContain('INSERT');
    expect(text).toContain('500');
    expect(text).toContain('42 ms');
  });

  it('filters by status from the first page', async () => {
    component.page.set(2);

    component.setStatus('failed');
    await fixture.whenStable();

    expect(webhooks.deliveries.calls.mostRecent().args).toEqual([3, { status: 'failed', page: 1, per_page: 10 }]);
  });

  it('replays a delivery and reloads the history', async () => {
    webhooks.replay.and.resolveTo({ data: delivery({ id: 8, manual: true, status: 'succeeded' }), error: null });
    webhooks.deliveries.calls.reset();

    await component.replay(delivery());

    expect(webhooks.replay).toHaveBeenCalledOnceWith(3, 7);
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_ops.webhooks.deliveries.replayed');
    expect(webhooks.deliveries).toHaveBeenCalledTimes(1);
  });

  it('shows the payload and the answer of one delivery', async () => {
    webhooks.delivery.and.resolveTo({ data: delivery({ payload: { type: 'INSERT' }, response_body: 'down' }), error: null });

    await component.openDetail(delivery());

    expect(webhooks.delivery).toHaveBeenCalledOnceWith(3, 7);
    expect(dialog.open.calls.mostRecent().args[1]?.data).toEqual(
      deliveryDetail(delivery({ payload: { type: 'INSERT' }, response_body: 'down' }))
    );
  });
});
