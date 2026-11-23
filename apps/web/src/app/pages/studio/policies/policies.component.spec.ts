import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { OPS_API_URL } from '../ops/ops-http';
import { PoliciesComponent } from './policies.component';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

describe('PoliciesComponent', () => {
  let fixture: ComponentFixture<PoliciesComponent>;
  let http: HttpTestingController;
  const byTestId = <T extends HTMLElement>(id: string): T | null => fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  // The component awaits the request before it writes its signals: let the
  // promise chain run, then render.
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    await fixture.whenStable();
  };
  const body = (writable: boolean) => ({
    data: [
      {
        table: 'notes',
        rls: true,
        forced: false,
        columns: [{ name: 'id', type: 'bigint' }, { name: 'user_id', type: 'bigint' }],
        policies: [{ name: 'notes_owner', command: 'select', permissive: true, roles: ['authenticated'], using: 'owner_id = auth.uid()', check: null }]
      },
      { table: 'tags', rls: false, forced: false, policies: [] }
    ],
    meta: { writable, roles: ['anon', 'authenticated'], commands: ['all', 'select'] }
  });

  async function mount(writable: boolean): Promise<void> {
    await TestBed.configureTestingModule({
      imports: [PoliciesComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(PoliciesComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
    http.expectOne('/api/studio/policies').flush(body(writable));
    await settle();
  }

  afterEach(() => http.verify());

  it('shows the policies of the first table, read only when the API says so', async () => {
    await mount(false);

    expect(byTestId('policies-table')?.textContent).toContain('notes');
    expect(byTestId('policies-list')?.textContent).toContain('notes_owner');
    expect(byTestId('policies-list')?.textContent).toContain('owner_id = auth.uid()');
    expect(byTestId('policies-add')).toBeNull();
    expect(byTestId('policy-drop')).toBeNull();
    // The assistant only proposes: it stays reachable while writes are off.
    expect(byTestId('ai-assistant-open')).not.toBeNull();
  });

  it('drops a policy and reloads when writing is allowed', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('policy-drop')?.click();
    http.expectOne({ method: 'DELETE', url: '/api/studio/policies/notes/notes_owner' }).flush({ data: {} });
    await settle();
    http.expectOne('/api/studio/policies').flush(body(true));
    await settle();

    expect(byTestId('policies-error')).toBeNull();
  });

  it('fills the editor from a proposal of the assistant without saving anything', async () => {
    await mount(true);
    expect(byTestId('ai-assistant-open')).not.toBeNull();

    const component = fixture.componentInstance as unknown as { adopt(proposal: unknown): void };
    const draft = { table: 'notes', name: 'notes_ai', command: 'select', roles: ['authenticated'], permissive: true, using: 'owner_id = auth.uid()', check: null };
    // A proposal for another table is ignored.
    component.adopt({ action: 'policy', draft: { ...draft, table: 'other' } });
    await settle();
    expect(byTestId('policies-form')).toBeNull();

    component.adopt({ action: 'policy', draft });
    await settle();

    expect(byTestId<HTMLInputElement>('policy-name')?.value).toBe('notes_ai');
    expect(byTestId<HTMLTextAreaElement>('policy-using')?.value).toBe('owner_id = auth.uid()');
  });

  it('fills the editor from a template without saving anything', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('policies-add')?.click();
    await settle();
    // The menu items are in an overlay: drive the component the way the menu does.
    const component = fixture.componentInstance as unknown as { chooseTemplate(t: unknown): void; templates: { id: string }[]; applyTemplate(): void };
    component.chooseTemplate(component.templates.find((entry) => entry.id === 'own_rows'));
    await settle();
    expect(byTestId('tpl-owner')).not.toBeNull();

    component.applyTemplate();
    await settle();

    expect((byTestId<HTMLTextAreaElement>('policy-using'))?.value).toBe('"user_id" = auth.uid()');
    expect((byTestId<HTMLInputElement>('policy-name'))?.value).toBe('notes_own_select');
  });
});
