import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL } from '../ops/ops-http';
import { ExtensionsComponent } from './extensions.component';
import { PgExtension } from './extensions.service';

const extension = (overrides: Partial<PgExtension> = {}): PgExtension => ({
  name: 'citext',
  default_version: '1.6',
  installed_version: null,
  installed: false,
  schema: null,
  relocatable: true,
  comment: 'case-insensitive text',
  protected: false,
  ...overrides
});

describe('ExtensionsComponent', () => {
  let fixture: ComponentFixture<ExtensionsComponent>;
  let http: HttpTestingController;
  const byTestId = <T extends HTMLElement>(id: string): T | null => fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    await fixture.whenStable();
  };
  const body = (writable: boolean) => ({
    data: [
      extension(),
      extension({ name: 'pg_trgm', installed: true, installed_version: '1.6', schema: 'public' }),
      extension({ name: 'plpgsql', installed: true, installed_version: '1.0', default_version: '1.0', schema: 'pg_catalog', protected: true })
    ],
    meta: { writable, schemas: ['public', 'extensions'], default_schema: 'public' }
  });

  async function mount(writable: boolean): Promise<void> {
    await TestBed.configureTestingModule({
      imports: [ExtensionsComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(ExtensionsComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
    http.expectOne('/api/studio/extensions').flush(body(writable));
    await settle();
  }

  afterEach(() => http.verify());

  it('lists the available extensions with their state, without actions when read only', async () => {
    await mount(false);

    expect(byTestId('extension-citext')?.textContent).toContain('studio_extensions.not_installed');
    expect(byTestId('extension-pg_trgm')?.textContent).toContain('studio_extensions.installed');
    expect(byTestId('extension-pg_trgm')?.textContent).toContain('public');
    expect(byTestId('extension-enable')).toBeNull();
    expect(byTestId('extension-disable')).toBeNull();
  });

  it('keeps the installed ones when asked', async () => {
    await mount(false);

    byTestId<HTMLButtonElement>('extensions-installed-only')?.click();
    fixture.detectChanges();

    expect(byTestId('extension-citext')).toBeNull();
    expect(byTestId('extension-pg_trgm')).not.toBeNull();
  });

  it('enables an extension in the chosen schema, then reloads', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('extension-enable')?.click();

    const request = http.expectOne('/api/studio/extensions');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({ name: 'citext', schema: 'public' });
    request.flush({ data: { statement: 'create extension' } }, { status: 201, statusText: 'Created' });
    await settle();
    http.expectOne('/api/studio/extensions').flush(body(true));
    await settle();
  });

  it('disables only after a confirmation, never a protected one, and shows a refusal', async () => {
    await mount(true);

    expect(fixture.nativeElement.querySelectorAll('[data-testid="extension-disable"]').length).toBe(1);
    byTestId<HTMLButtonElement>('extension-disable')?.click();
    fixture.detectChanges();
    http.expectNone('/api/studio/extensions/pg_trgm');
    byTestId<HTMLButtonElement>('extension-disable-confirm')?.click();

    http.expectOne('/api/studio/extensions/pg_trgm').flush({ message: 'Other objects depend on it.' }, { status: 422, statusText: 'Unprocessable' });
    await settle();
    http.expectOne('/api/studio/extensions').flush(body(true));
    await settle();

    expect(byTestId('extensions-error')?.textContent).toContain('Other objects depend on it.');
  });
});
