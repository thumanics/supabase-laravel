import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL } from '../ops/ops-http';
import { FunctionsComponent } from './functions.component';
import { PgFunction } from './functions.service';

const fn = (overrides: Partial<PgFunction> = {}): PgFunction => ({
  id: 4101,
  schema: 'public',
  name: 'add_one',
  kind: 'function',
  arguments: 'IN a integer',
  return_type: 'integer',
  language: 'sql',
  security_definer: false,
  volatility: 'immutable',
  ...overrides
});

describe('FunctionsComponent', () => {
  let fixture: ComponentFixture<FunctionsComponent>;
  let http: HttpTestingController;
  const byTestId = <T extends HTMLElement>(id: string): T | null => fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    await fixture.whenStable();
  };
  const body = (writable: boolean) => ({
    data: [fn(), fn({ id: 4102, name: 'rotate_keys', security_definer: true, language: 'plpgsql', volatility: 'volatile' })],
    meta: { writable }
  });

  async function mount(writable: boolean): Promise<void> {
    await TestBed.configureTestingModule({
      imports: [FunctionsComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(FunctionsComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
    http.expectOne('/api/studio/functions').flush(body(writable));
    await settle();
  }

  afterEach(() => http.verify());

  it('lists the functions, flags a security definer and offers no write when read only', async () => {
    await mount(false);

    expect(byTestId('function-add_one')?.textContent).toContain('IN a integer');
    expect(byTestId('function-rotate_keys')?.querySelector('[data-testid="function-definer"]')).not.toBeNull();
    expect(byTestId('functions-add')).toBeNull();
    expect(byTestId('function-drop')).toBeNull();
  });

  it('reads the definition of a function', async () => {
    await mount(false);

    byTestId<HTMLButtonElement>('function-show')?.click();
    http.expectOne('/api/studio/functions/4101').flush({ data: { ...fn(), definition: 'CREATE FUNCTION public.add_one()' } });
    await settle();

    expect(byTestId('function-definition')?.textContent).toContain('CREATE FUNCTION public.add_one()');
  });

  it('runs the statement of the editor', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('functions-add')?.click();
    fixture.detectChanges();
    byTestId<HTMLButtonElement>('function-save')?.click();

    const request = http.expectOne('/api/studio/functions');
    expect(request.request.method).toBe('POST');
    expect((request.request.body as { query: string }).query).toContain('create or replace function');
    request.flush({ data: { statement: 'x' } }, { status: 201, statusText: 'Created' });
    await settle();
    http.expectOne('/api/studio/functions').flush(body(true));
    await settle();

    expect(byTestId('functions-form')).toBeNull();
  });

  it('drops after a confirmation and shows what the API refused', async () => {
    await mount(true);

    byTestId<HTMLButtonElement>('function-drop')?.click();
    fixture.detectChanges();
    http.expectNone('/api/studio/functions/4101');
    byTestId<HTMLButtonElement>('function-drop-confirm')?.click();

    http.expectOne('/api/studio/functions/4101').flush({ message: 'Other objects depend on it.' }, { status: 422, statusText: 'Unprocessable' });
    await settle();
    http.expectOne('/api/studio/functions').flush(body(true));
    await settle();

    expect(byTestId('functions-error')?.textContent).toContain('Other objects depend on it.');
  });
});
