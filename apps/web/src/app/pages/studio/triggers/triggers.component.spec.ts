import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL } from '../ops/ops-http';
import { TriggersComponent } from './triggers.component';
import { PgTrigger } from './triggers.service';

const trigger = (overrides: Partial<PgTrigger> = {}): PgTrigger => ({
  id: 5101,
  schema: 'public',
  table: 'notes',
  name: 'notes_touch',
  timing: 'before',
  events: ['insert', 'update'],
  orientation: 'row',
  function: 'public.touch',
  enabled: true,
  state: 'enabled',
  definition: 'CREATE TRIGGER notes_touch ...',
  ...overrides
});

describe('TriggersComponent', () => {
  let fixture: ComponentFixture<TriggersComponent>;
  let http: HttpTestingController;
  const byTestId = <T extends HTMLElement>(id: string): T | null => fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    await fixture.whenStable();
  };
  const body = (writable: boolean, overrides: Partial<PgTrigger> = {}) => ({
    data: [trigger(overrides)],
    meta: { writable, tables: [{ schema: 'public', table: 'notes' }], functions: [{ schema: 'public', name: 'touch' }] }
  });

  async function mount(writable: boolean): Promise<void> {
    await TestBed.configureTestingModule({
      imports: [TriggersComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(TriggersComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
    http.expectOne('/api/studio/triggers').flush(body(writable));
    await settle();
  }

  afterEach(() => http.verify());

  it('lists the triggers with timing, events, function and state, read only', async () => {
    await mount(false);

    const row = byTestId('trigger-notes_touch');
    expect(row?.textContent).toContain('public.notes');
    expect(row?.textContent).toContain('INSERT, UPDATE'.toLowerCase());
    expect(row?.textContent).toContain('public.touch');
    expect(byTestId('trigger-state')?.textContent).toContain('studio_triggers.states.enabled');
    expect(byTestId('triggers-add')).toBeNull();
    expect(byTestId('trigger-toggle')).toBeNull();
    expect(byTestId('trigger-drop')).toBeNull();
  });

  it('disables a trigger with its switch, then reloads', async () => {
    await mount(true);

    fixture.nativeElement.querySelector('[data-testid="trigger-toggle"] button').click();

    const request = http.expectOne('/api/studio/triggers/5101/enabled');
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ enabled: false });
    request.flush({ data: { statement: 'alter table' } });
    await settle();
    http.expectOne('/api/studio/triggers').flush(body(true, { enabled: false, state: 'disabled' }));
    await settle();

    expect(byTestId('trigger-state')?.textContent).toContain('studio_triggers.states.disabled');
  });

  it('drops after a confirmation', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('trigger-drop')?.click();
    fixture.detectChanges();
    http.expectNone('/api/studio/triggers/5101');
    byTestId<HTMLButtonElement>('trigger-drop-confirm')?.click();

    http.expectOne('/api/studio/triggers/5101').flush({ data: { statement: 'drop trigger' } });
    await settle();
    http.expectOne('/api/studio/triggers').flush({ data: [], meta: { writable: true, tables: [], functions: [] } });
    await settle();

    expect(byTestId('triggers-empty')).not.toBeNull();
  });

  it('creates a trigger from the table, events, timing and function picked', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('triggers-add')?.click();
    fixture.detectChanges();
    const component = fixture.componentInstance as unknown as { form: { patchValue(value: object): void } };
    component.form.patchValue({ table: 'public.notes', name: 'notes_audit', timing: 'after', events: ['insert', 'delete'], function: 'public.touch' });
    fixture.detectChanges();
    byTestId<HTMLButtonElement>('trigger-save')?.click();

    const request = http.expectOne('/api/studio/triggers');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({
      schema: 'public',
      table: 'notes',
      name: 'notes_audit',
      timing: 'after',
      events: ['insert', 'delete'],
      orientation: 'row',
      function_schema: 'public',
      function: 'touch'
    });
    request.flush({ data: { statement: 'create trigger' } }, { status: 201, statusText: 'Created' });
    await settle();
    http.expectOne('/api/studio/triggers').flush(body(true));
    await settle();

    expect(byTestId('triggers-form')).toBeNull();
  });
});
