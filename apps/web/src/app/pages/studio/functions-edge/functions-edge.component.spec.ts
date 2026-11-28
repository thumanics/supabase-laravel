import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatIconTestingModule } from '@angular/material/icon/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL } from '../ops/ops-http';
import { FunctionsEdgeComponent } from './functions-edge.component';
import { EdgeFunction, EdgeFunctionsMeta } from './functions-edge.service';

const fn = (overrides: Partial<EdgeFunction> = {}): EdgeFunction => ({
  id: 1,
  slug: 'hello',
  name: 'hello',
  status: 'ACTIVE',
  version: 3,
  verify_jwt: true,
  entrypoint: 'index.ts',
  checksum: 'c'.repeat(64),
  files: ['index.ts'],
  size: 40,
  url: '/functions/v1/hello',
  created_at: null,
  updated_at: null,
  ...overrides
});

const meta = (enabled: boolean): EdgeFunctionsMeta => ({
  enabled,
  relay_secret: true,
  max_files: 50,
  max_bytes: 2097152,
  extensions: ['ts'],
  reserved: ['main'],
  statuses: ['ACTIVE', 'INACTIVE']
});

describe('FunctionsEdgeComponent', () => {
  let fixture: ComponentFixture<FunctionsEdgeComponent>;
  let http: HttpTestingController;
  const URL = '/api/studio/edge-functions';
  const byTestId = <T extends HTMLElement>(id: string): T | null => fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const settle = async (): Promise<void> => {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
    await fixture.whenStable();
  };
  const type = (id: string, value: string): void => {
    const field = byTestId<HTMLInputElement | HTMLTextAreaElement>(id);
    if (!field) {
      throw new Error(`no field ${id}`);
    }
    field.value = value;
    field.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };

  async function mount(enabled = true, items: EdgeFunction[] = [fn()]): Promise<void> {
    await TestBed.configureTestingModule({
      imports: [FunctionsEdgeComponent, MatIconTestingModule],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: '/api' }
      ]
    }).compileComponents();
    fixture = TestBed.createComponent(FunctionsEdgeComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
    http.expectOne(URL).flush({ data: items, meta: meta(enabled) });
    await settle();
  }

  afterEach(() => http.verify());

  it('lists the functions and says when no runtime is connected', async () => {
    await mount(false);

    expect(byTestId('edge-hello')?.textContent).toContain('/functions/v1/hello');
    expect(byTestId('edge-hello')?.textContent).toContain('v3');
    expect(byTestId('edge-disabled')).not.toBeNull();
    expect(byTestId('edge-runtime')?.textContent).toContain('studio_functions_edge.runtime_off');
  });

  it('deploys a new function with the files of the editor', async () => {
    await mount(true, []);
    expect(byTestId('edge-empty')).not.toBeNull();

    byTestId<HTMLButtonElement>('edge-add')?.click();
    fixture.detectChanges();
    expect(byTestId<HTMLTextAreaElement>('edge-code')?.value).toContain('Deno.serve');

    type('edge-slug', 'greet');
    type('edge-code', 'Deno.serve(() => new Response("hi"));\n');
    type('edge-new-file', '_shared/cors.ts');
    byTestId<HTMLButtonElement>('edge-add-file')?.click();
    fixture.detectChanges();
    type('edge-code', 'export const cors = {};');
    byTestId<HTMLButtonElement>('edge-deploy')?.click();

    const request = http.expectOne(URL);
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({
      slug: 'greet',
      name: null,
      verify_jwt: true,
      entrypoint: 'index.ts',
      files: [
        { path: 'index.ts', content: 'Deno.serve(() => new Response("hi"));\n' },
        { path: '_shared/cors.ts', content: 'export const cors = {};' }
      ]
    });
    request.flush({ data: fn({ slug: 'greet', version: 1 }) }, { status: 201, statusText: 'Created' });
    await settle();
    http.expectOne(URL).flush({ data: [fn({ slug: 'greet', version: 1 })], meta: meta(true) });
    await settle();

    expect(byTestId('edge-notice')?.textContent).toContain('studio_functions_edge.deployed');
    expect(byTestId('edge-invoke')).not.toBeNull();
  });

  it('opens a function, runs the test call and shows the answer', async () => {
    await mount();

    byTestId<HTMLButtonElement>('edge-open')?.click();
    http.expectOne(`${URL}/hello`).flush({ data: { ...fn(), sources: [{ path: 'index.ts', content: 'export {}' }], sources_missing: false } });
    await settle();
    expect(byTestId<HTMLTextAreaElement>('edge-code')?.value).toBe('export {}');
    expect(byTestId<HTMLInputElement>('edge-slug')?.disabled).toBeTrue();

    type('edge-invoke-path', '/greet');
    byTestId<HTMLButtonElement>('edge-invoke-run')?.click();
    const call = http.expectOne(`${URL}/hello/invoke`);
    expect(call.request.body).toEqual({ method: 'POST', path: '/greet', headers: { 'Content-Type': 'application/json' }, body: '{\n  "name": "Functions"\n}' });
    call.flush({ data: { status: 200, headers: { 'content-type': 'application/json' }, body: '{"message":"Hello"}', truncated: false, duration_ms: 12 } });
    await settle();

    expect(byTestId('edge-answer-status')?.textContent).toContain('200');
    expect(byTestId('edge-answer-body')?.textContent).toContain('"message": "Hello"');
  });

  it('switches verify_jwt and deletes after a confirmation, showing what the API refused', async () => {
    await mount();

    byTestId<HTMLElement>('edge-row-verify')?.querySelector('button')?.click();
    const patch = http.expectOne(`${URL}/hello`);
    expect(patch.request.method).toBe('PATCH');
    expect(patch.request.body).toEqual({ verify_jwt: false });
    patch.flush({ data: fn({ verify_jwt: false }) });
    await settle();
    http.expectOne(URL).flush({ data: [fn({ verify_jwt: false })], meta: meta(true) });
    await settle();

    byTestId<HTMLButtonElement>('edge-delete')?.click();
    fixture.detectChanges();
    http.expectNone(`${URL}/hello`);
    byTestId<HTMLButtonElement>('edge-delete-confirm')?.click();
    http.expectOne(`${URL}/hello`).flush({ message: 'The code of the function cannot be removed.' }, { status: 503, statusText: 'Unavailable' });
    await settle();
    http.expectOne(URL).flush({ data: [fn()], meta: meta(true) });
    await settle();

    expect(byTestId('edge-error')?.textContent).toContain('cannot be removed');
  });
});
