import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { importProvidersFrom } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MatSnackBar } from '@angular/material/snack-bar';
import { provideNoopAnimations } from '@angular/platform-browser/animations';
import { TranslateModule } from '@ngx-translate/core';
import { DATA_API_URL } from 'src/app/core/data-client';
import { OPS_API_URL, OpsError } from '../ops/ops-http';
import { VectorAdminService, VectorStatus, VectorTable, coverage } from './vector-admin.service';
import { VectorComponent } from './vector.component';
import { providePageToolbarTesting } from '../../../shared/page-toolbar/page-toolbar.testing';

const table = (overrides: Partial<VectorTable> = {}): VectorTable => ({
  table: 'documents',
  sources: ['name', 'description'],
  column: 'embedding',
  hash_column: 'embedding_hash',
  dimensions: 64,
  provider: null,
  exists: true,
  column_exists: true,
  rows: 10,
  embedded: 4,
  missing: 6,
  searchable: true,
  ...overrides
});

const status = (overrides: Partial<VectorStatus> = {}): VectorStatus => ({
  enabled: true,
  extension: { postgres: true, available: true, installed: true, version: '0.8.0' },
  provider: { name: 'ollama', driver: 'ollama', model: 'nomic-embed-text', dimensions: null },
  queue: { connection: null, queue: 'embeddings' },
  tables: [table()],
  ...overrides
});

describe('VectorAdminService', () => {
  let service: VectorAdminService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        ...providePageToolbarTesting(),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: OPS_API_URL, useValue: 'http://api.test/api' },
        { provide: DATA_API_URL, useValue: 'http://api.test/rest/v1' }
      ]
    });
    service = TestBed.inject(VectorAdminService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads the status', async () => {
    const pending = service.status();
    http.expectOne('http://api.test/vector/v1/admin/status').flush({ data: status() });

    expect((await pending).data?.provider.name).toBe('ollama');
  });

  it('queues the re-indexing of a table', async () => {
    const pending = service.reindex('documents', true);
    const request = http.expectOne('http://api.test/vector/v1/admin/tables/documents/reindex');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({ force: true });
    request.flush({ data: { table: 'documents', queued: 10, force: true } }, { status: 202, statusText: 'Accepted' });

    expect((await pending).data?.queued).toBe(10);
  });

  it('calls match_{table} of the Data API with the text to embed', async () => {
    const pending = service.match('documents', 'invoice', 3, 0.5);
    const request = http.expectOne('http://api.test/rest/v1/rpc/match_documents');
    expect(request.request.body).toEqual({ query_text: 'invoice', match_count: 3, match_threshold: 0.5 });
    request.flush([{ id: 1, similarity: 0.91 }]);
    expect((await pending).data).toEqual([{ id: 1, similarity: 0.91 }]);

    const refused = service.match('documents', 'invoice');
    const second = http.expectOne('http://api.test/rest/v1/rpc/match_documents');
    expect(second.request.body).toEqual({ query_text: 'invoice', match_count: 5 });
    second.flush({ message: 'pgvector is not installed.' }, { status: 409, statusText: 'Conflict' });
    expect((await refused).error?.message).toBe('pgvector is not installed.');
  });

  it('computes the share of embedded rows', () => {
    expect(coverage({ rows: 10, embedded: 4 })).toBe(40);
    expect(coverage({ rows: 0, embedded: 0 })).toBe(100);
    expect(coverage({ rows: null, embedded: null })).toBeNull();
  });
});

describe('VectorComponent', () => {
  let fixture: ComponentFixture<VectorComponent>;
  let component: VectorComponent;
  let vector: jasmine.SpyObj<VectorAdminService>;
  let snackbar: jasmine.SpyObj<MatSnackBar>;

  async function create(state: VectorStatus | null, error: OpsError | null = null): Promise<void> {
    vector.status.and.resolveTo({ data: state, error });
    fixture = TestBed.createComponent(VectorComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(async () => {
    vector = jasmine.createSpyObj<VectorAdminService>('VectorAdminService', ['status', 'reindex', 'match']);
    snackbar = jasmine.createSpyObj<MatSnackBar>('MatSnackBar', ['open']);

    await TestBed.configureTestingModule({
      imports: [VectorComponent],
      providers: [
        ...providePageToolbarTesting(),
        importProvidersFrom(TranslateModule.forRoot()),
        provideNoopAnimations(),
        { provide: VectorAdminService, useValue: vector },
        { provide: MatSnackBar, useValue: snackbar }
      ]
    }).compileComponents();
  });

  it('shows the extension, the provider and the tables', async () => {
    await create(status());
    const element: HTMLElement = fixture.nativeElement;

    expect(element.querySelector('[data-testid="vector-extension"]')?.textContent).toContain('0.8.0');
    expect(element.querySelector('[data-testid="vector-provider"]')?.textContent).toContain('nomic-embed-text');
    const row = element.querySelector('[data-testid="vector-tables"] tbody tr');
    expect(row?.textContent).toContain('documents');
    expect(row?.textContent).toContain('name + description');
    expect(row?.textContent).toContain('40 %');
    expect(component.search.controls.table.value).toBe('documents');
  });

  it('says plainly that pgvector is missing and offers no re-indexing nor search', async () => {
    await create(
      status({
        extension: { postgres: true, available: false, installed: false, version: null },
        tables: [table({ column_exists: false, embedded: null, missing: null, searchable: false })]
      })
    );
    const element: HTMLElement = fixture.nativeElement;

    expect(element.querySelector('[data-testid="vector-extension"]')?.textContent).toContain('studio_vector.extension.missing');
    expect(element.querySelector<HTMLButtonElement>('[data-testid="vector-tables"] button')?.disabled).toBeTrue();
    expect(element.querySelector('[data-testid="vector-search-unavailable"]')).not.toBeNull();
    expect(element.querySelector('[data-testid="vector-search"]')).toBeNull();

    await component.reindex(table());
    expect(vector.reindex).not.toHaveBeenCalled();
  });

  it('queues the re-indexing of a table and reports a refusal', async () => {
    await create(status());
    vector.reindex.and.resolveTo({ data: { table: 'documents', queued: 10, force: true }, error: null });

    await component.reindex(table());
    expect(vector.reindex).toHaveBeenCalledOnceWith('documents', true);
    expect(snackbar.open.calls.mostRecent().args[0]).toBe('studio_vector.reindex_queued');
    expect(component.busy()).toBeNull();

    vector.reindex.and.resolveTo({ data: null, error: new OpsError('Not installed.', 409, 'conflict') });
    await component.reindex(table());
    expect(snackbar.open.calls.mostRecent().args[0]).toContain('Not installed.');
  });

  it('runs a semantic search and lists the rows without their vector', async () => {
    await create(status());
    vector.match.and.resolveTo({
      data: [{ id: 7, name: 'Invoice', embedding: '[0.1,0.2]', embedding_hash: 'abc', similarity: 0.87654 }],
      error: null
    });

    component.search.patchValue({ query: ' invoice ', count: 3 });
    await component.runSearch();
    fixture.detectChanges();

    expect(vector.match).toHaveBeenCalledOnceWith('documents', 'invoice', 3);
    expect(component.resultColumns()).toEqual(['id', 'name']);
    const text = fixture.nativeElement.querySelector('[data-testid="vector-results"]').textContent;
    expect(text).toContain('0.877');
    expect(text).toContain('Invoice');
    expect(text).not.toContain('0.1,0.2');
  });

  it('does not search without a text and shows the error of the API', async () => {
    await create(status());

    await component.runSearch();
    expect(vector.match).not.toHaveBeenCalled();

    vector.match.and.resolveTo({ data: null, error: new OpsError('Provider unreachable.', 502, 'http_error') });
    component.search.patchValue({ query: 'invoice' });
    await component.runSearch();
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('[data-testid="vector-search-error"]').textContent).toContain('Provider unreachable.');
    expect(component.results()).toBeNull();
  });

  it('reports a failed load', async () => {
    await create(null, new OpsError('Forbidden.', 403, 'forbidden'));

    expect(fixture.nativeElement.querySelector('[role="alert"]').textContent).toContain('Forbidden.');
    expect(component.canReindex()).toBeFalse();
    expect(component.cell({ a: { b: 1 } }, 'a')).toBe('{"b":1}');
    expect(component.cell({}, 'a')).toBe('—');
  });
});
