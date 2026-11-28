import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL } from '../ops/ops-http';
import { RolesComponent } from './roles.component';
import { PgRole } from './roles.service';

const role = (overrides: Partial<PgRole> = {}): PgRole => ({
  name: 'reporting',
  login: true,
  superuser: false,
  createrole: false,
  createdb: false,
  bypassrls: false,
  inherit: true,
  connection_limit: -1,
  valid_until: null,
  member_of: [],
  system: false,
  current: false,
  protected_reason: null,
  ...overrides
});

describe('RolesComponent', () => {
  let fixture: ComponentFixture<RolesComponent>;
  let http: HttpTestingController;
  const byTestId = <T extends HTMLElement>(id: string): T | null => fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    await fixture.whenStable();
  };
  const body = (writable: boolean) => ({
    data: [role(), role({ name: 'postgres', superuser: true, protected_reason: 'superuser' })],
    meta: { writable }
  });

  async function mount(writable: boolean): Promise<void> {
    await TestBed.configureTestingModule({
      imports: [RolesComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(RolesComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
    http.expectOne((request) => request.url === '/api/studio/roles' && request.params.get('system') === '0').flush(body(writable));
    await settle();
  }

  afterEach(() => http.verify());

  it('lists the roles read only, flags the protected ones and offers no action', async () => {
    await mount(false);

    expect(byTestId('roles-mode')?.textContent).toContain('studio_roles.mode_read');
    expect(byTestId('role-reporting')).not.toBeNull();
    expect(byTestId('role-postgres')?.querySelector('[data-testid="role-protected"]')?.textContent).toContain('studio_roles.protected.superuser');
    expect(byTestId('roles-add')).toBeNull();
    expect(byTestId('role-edit')).toBeNull();
    expect(byTestId('role-drop')).toBeNull();
  });

  it('asks for the system roles when the toggle is switched', async () => {
    await mount(false);

    fixture.nativeElement.querySelector('[data-testid="roles-system"] button').click();
    http.expectOne((request) => request.url === '/api/studio/roles' && request.params.get('system') === '1').flush(body(false));
    await settle();

    expect(fixture.nativeElement.querySelector('[data-testid="roles-list"]')).not.toBeNull();
  });

  it('creates a role through the form and reloads', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('roles-add')?.click();
    fixture.detectChanges();
    const name = byTestId<HTMLInputElement>('role-name');
    name!.value = 'analyst';
    name!.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    byTestId<HTMLButtonElement>('role-save')?.click();

    const request = http.expectOne('/api/studio/roles');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual(jasmine.objectContaining({ name: 'analyst', login: false, connection_limit: -1, valid_until: null }));
    request.flush({ data: { statement: 'create role' } }, { status: 201, statusText: 'Created' });
    await settle();
    http.expectOne((r) => r.url === '/api/studio/roles' && r.method === 'GET').flush(body(true));
    await settle();
  });

  it('drops a role only after its confirmation, and shows a refusal', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('role-drop')?.click();
    fixture.detectChanges();
    http.expectNone('/api/studio/roles/reporting');
    byTestId<HTMLButtonElement>('role-drop-confirm')?.click();

    http.expectOne('/api/studio/roles/reporting').flush({ message: 'Role owns objects.' }, { status: 422, statusText: 'Unprocessable' });
    await settle();
    http.expectOne((r) => r.url === '/api/studio/roles' && r.method === 'GET').flush(body(true));
    await settle();

    expect(byTestId('roles-error')?.textContent).toContain('Role owns objects.');
  });
});
