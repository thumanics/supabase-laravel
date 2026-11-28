import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { providePageToolbarTesting } from 'src/app/shared/page-toolbar/page-toolbar.testing';
import { OPS_API_URL } from '../ops/ops-http';
import { buildExamples, sampleValue } from './api-docs.examples';
import { ApiDocsComponent } from './api-docs.component';
import { ApiDocResource, ApiDocsOverview, ApiDocsService } from './api-docs.service';

const users: ApiDocResource = {
  kind: 'table',
  name: 'users',
  public: false,
  primary_key: ['id'],
  operations: ['select', 'insert', 'update', 'delete'],
  columns: [
    { name: 'id', type: 'int8', nullable: false, default: null, description: 'Primary key.', primary_key: true, writable: false, required: false },
    { name: 'email', type: 'varchar', nullable: false, default: null, description: null, writable: true, required: true },
    { name: 'active', type: 'bool', nullable: true, default: 'true', description: null, writable: true, required: false }
  ]
};

const rpc: ApiDocResource = {
  kind: 'rpc',
  name: 'add_numbers',
  public: true,
  returns: 'scalar',
  volatility: 'immutable',
  columns: [],
  arguments: [
    { name: 'a', type: 'integer', required: true },
    { name: 'note', type: 'text', required: false }
  ]
};

const overview = (): ApiDocsOverview => ({
  resources: [users, rpc],
  meta: { api_url: 'https://api.test', rest_url: 'https://api.test/rest/v1', openapi_enabled: true, schema: 'public' }
});

async function settle(fixture: { whenStable(): Promise<unknown>; detectChanges(): void }): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }
  await fixture.whenStable();
}

describe('api docs examples', () => {
  it('writes supabase-js and curl examples with the API URL and the apikey header', () => {
    const examples = Object.fromEntries(buildExamples(users, 'https://api.test/rest/v1').map((example) => [example.id, example.code]));

    expect(examples['js-select']).toContain(".from('users')");
    expect(examples['js-insert']).toContain('email: "value"');
    expect(examples['js-insert']).not.toContain('active');
    expect(examples['js-update']).toContain(".eq('id', 1)");
    expect(examples['js-delete']).toContain('.delete()');
    expect(examples['curl-select']).toContain("curl 'https://api.test/rest/v1/users?select=*&limit=10'");
    expect(examples['curl-select']).toContain('apikey: <API_KEY>');
    expect(examples['curl-update']).toContain('-X PATCH');
    expect(examples['curl-delete']).toContain('users?id=eq.1');
  });

  it('writes an rpc call with its required arguments only', () => {
    const [js, curl] = buildExamples(rpc, 'https://api.test/rest/v1');

    expect(js.code).toContain("supabase.rpc('add_numbers'");
    expect(js.code).toContain('a: 1');
    expect(js.code).not.toContain('note');
    expect(curl.code).toContain("https://api.test/rest/v1/rpc/add_numbers");
    expect(curl.code).toContain('"a": 1');
  });

  it('leaves out the operations a table does not serve and picks values by type', () => {
    const readOnly = buildExamples({ ...users, operations: ['select'] }, 'u');
    expect(readOnly.map((example) => example.id)).toEqual(['js-select', 'curl-select']);
    expect(sampleValue('uuid')).toContain('0000');
    expect(sampleValue('jsonb')).toBe('{}');
    expect(sampleValue('timestamptz')).toContain('2026');
    expect(sampleValue('timestamp with time zone')).toContain('2026');
    expect(sampleValue('int4[]')).toBe('[]');
  });
});

describe('ApiDocsService', () => {
  it('reads /api/studio/api-docs', async () => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting(), { provide: OPS_API_URL, useValue: 'http://api.test/api' }] });
    const http = TestBed.inject(HttpTestingController);

    const result = TestBed.inject(ApiDocsService).overview();
    http.expectOne('http://api.test/api/studio/api-docs').flush({ data: overview() });
    expect((await result).data?.resources.length).toBe(2);
    http.verify();
  });
});

describe('ApiDocsComponent', () => {
  const setup = (data: ApiDocsOverview = overview()) => {
    TestBed.configureTestingModule({
      imports: [ApiDocsComponent, TranslateModule.forRoot()],
      providers: [provideNoopAnimations(), ...providePageToolbarTesting(), { provide: ApiDocsService, useValue: { overview: () => Promise.resolve({ data, error: null }) } }]
    });
    const fixture = TestBed.createComponent(ApiDocsComponent);
    fixture.detectChanges();
    return fixture;
  };
  const el = (fixture: { nativeElement: HTMLElement }, testid: string) => fixture.nativeElement.querySelector(`[data-testid="${testid}"]`) as HTMLElement | null;

  it('lists the resources and shows the columns and examples of the first one', async () => {
    const fixture = setup();
    await settle(fixture);

    expect(el(fixture, 'api-docs-url')?.textContent).toContain('https://api.test/rest/v1');
    expect(el(fixture, 'api-docs-count')?.textContent).toContain('2');
    expect(el(fixture, 'api-docs-resource-table-users')).not.toBeNull();
    expect(el(fixture, 'api-docs-resource-rpc-add_numbers')).not.toBeNull();
    expect(el(fixture, 'api-docs-column-email')?.textContent).toContain('varchar');
    expect(el(fixture, 'api-docs-column-id')?.textContent).toContain('Primary key.');
    expect(el(fixture, 'api-docs-example-curl-select')?.textContent).toContain('apikey');
  });

  it('switches to a function and shows its arguments and rpc examples', async () => {
    const fixture = setup();
    await settle(fixture);

    el(fixture, 'api-docs-resource-rpc-add_numbers')?.click();
    await settle(fixture);

    expect(el(fixture, 'api-docs-argument-a')?.textContent).toContain('integer');
    expect(el(fixture, 'api-docs-example-js-rpc')?.textContent).toContain("rpc('add_numbers'");
    expect(el(fixture, 'api-docs-example-js-select')).toBeNull();
  });

  it('says so when nothing is exposed', async () => {
    const fixture = setup({ ...overview(), resources: [] });
    await settle(fixture);

    expect(el(fixture, 'api-docs-empty')).not.toBeNull();
    expect(el(fixture, 'api-docs-detail')).toBeNull();
  });
});
