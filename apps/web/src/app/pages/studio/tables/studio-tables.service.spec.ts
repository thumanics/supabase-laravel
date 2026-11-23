import { provideHttpClient, withXhr } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { firstValueFrom } from 'rxjs';
import { DATA_API_URL } from 'src/app/core/data-client/data-client.service';
import { RestRequest } from 'src/app/core/data-client/rest-types';
import { column, countriesTable } from './studio-tables.fixtures';
import { GridQuery, TableSecurity } from './studio-tables.model';
import { StudioTablesService, foreignKeyTargets } from './studio-tables.service';
import { OPS_API_URL } from '../ops/ops-http';
import { SchemaRelation } from './schema/schema.model';

/** Decoded `[key, value]` pairs of a request, in order (keys may repeat). */
function params(request: RestRequest): [string, string][] {
  return [...new URLSearchParams(request.query).entries()];
}

function queryOf(urlWithParams: string): URLSearchParams {
  return new URL(urlWithParams).searchParams;
}

function gridQuery(change: Partial<GridQuery> = {}): GridQuery {
  return { page: 0, pageSize: 25, sort: null, filters: [], search: '', ...change };
}

describe('StudioTablesService', () => {
  const base = 'http://api.test/rest/v1';
  let service: StudioTablesService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: DATA_API_URL, useValue: base },
        { provide: OPS_API_URL, useValue: 'http://api.test/api' }
      ]
    });
    service = TestBed.inject(StudioTablesService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  describe('discovery', () => {
    it('reads the catalogue from /rest/v1/admin/tables, with the session cookie', async () => {
      const tables = firstValueFrom(service.tables());

      const req = http.expectOne(`${base}/admin/tables`);
      expect(req.request.method).toBe('GET');
      expect(req.request.withCredentials).toBeTrue();
      req.flush({ data: [countriesTable()] });

      expect((await tables).map((table) => table.name)).toEqual(['countries']);
    });

    it('caches the catalogue until a reload is asked', async () => {
      const first = firstValueFrom(service.tables());
      http.expectOne(`${base}/admin/tables`).flush({ data: [countriesTable()] });
      await first;

      await firstValueFrom(service.tables());
      http.expectNone(`${base}/admin/tables`);

      const reloaded = firstValueFrom(service.tables(true));
      http.expectOne(`${base}/admin/tables`).flush({ data: [] });
      expect(await reloaded).toEqual([]);
    });

    it('does not cache a failure: the next call asks again', async () => {
      const failed = firstValueFrom(service.tables()).catch(
        (error: { status: number }) => error.status
      );
      http
        .expectOne(`${base}/admin/tables`)
        .flush(null, { status: 503, statusText: 'Service Unavailable' });
      expect(await failed).toBe(503);

      const retried = firstValueFrom(service.tables());
      http.expectOne(`${base}/admin/tables`).flush({ data: [countriesTable()] });
      expect((await retried).length).toBe(1);
    });

    it('lets a refusal (403, non-admin) reach the caller', async () => {
      const tables = firstValueFrom(service.tables()).catch(
        (error: { status: number }) => error.status
      );
      http
        .expectOne(`${base}/admin/tables`)
        .flush(
          { code: '42501', message: 'permission denied', details: null, hint: null },
          { status: 403, statusText: 'Forbidden' }
        );

      expect(await tables).toBe(403);
    });

    it('reads the row policies of a table', async () => {
      const security: TableSecurity = {
        name: 'atlas',
        table: 'countries',
        rls_enabled: true,
        rls_forced: false,
        policies: [
          {
            name: 'atlas_select_anon',
            command: 'SELECT',
            permissive: true,
            roles: ['anon'],
            using: 'true',
            check: null
          }
        ]
      };
      const policies = firstValueFrom(service.policies('atlas'));

      const req = http.expectOne(`${base}/admin/tables/atlas/policies`);
      expect(req.request.method).toBe('GET');
      expect(req.request.withCredentials).toBeTrue();
      req.flush({ data: security });

      expect(await policies).toEqual(security);
    });
  });

  describe('grid state to PostgREST request', () => {
    const table = countriesTable();

    it('asks for a page with the exact count', () => {
      const request = service
        .rowsRequest(table, gridQuery({ page: 2, pageSize: 10 }))
        .toRequest();

      expect(request.method).toBe('GET');
      expect(request.table).toBe('countries');
      expect(request.headers['Prefer']).toBe('count=exact');
      expect(params(request)).toEqual([
        ['select', '*'],
        ['offset', '20'],
        ['limit', '10']
      ]);
    });

    it('maps the sort to order=column.direction', () => {
      const asc = service
        .rowsRequest(
          table,
          gridQuery({ sort: { column: 'country_name', direction: 'asc' } })
        )
        .toRequest();
      const desc = service
        .rowsRequest(table, gridQuery({ sort: { column: 'id', direction: 'desc' } }))
        .toRequest();

      expect(new URLSearchParams(asc.query).get('order')).toBe('country_name.asc');
      expect(new URLSearchParams(desc.query).get('order')).toBe('id.desc');
    });

    it('maps every column filter to its operator', () => {
      const request = service
        .rowsRequest(
          table,
          gridQuery({
            filters: [
              { column: 'country_code', operator: 'eq', value: 'CI' },
              { column: 'country_code', operator: 'neq', value: 'FR' },
              { column: 'calling_code', operator: 'gt', value: '100' },
              { column: 'calling_code', operator: 'gte', value: '101' },
              { column: 'calling_code', operator: 'lt', value: '300' },
              { column: 'calling_code', operator: 'lte', value: '299' },
              { column: 'country_name', operator: 'ilike', value: 'ivo' },
              { column: 'calling_code', operator: 'is_null', value: 'ignored' },
              { column: 'country_name', operator: 'is_not_null', value: '' }
            ]
          })
        )
        .toRequest();

      const filters = params(request).filter(
        ([key]) => !['select', 'offset', 'limit'].includes(key)
      );
      expect(filters).toEqual([
        ['country_code', 'eq.CI'],
        ['country_code', 'neq.FR'],
        ['calling_code', 'gt.100'],
        ['calling_code', 'gte.101'],
        ['calling_code', 'lt.300'],
        ['calling_code', 'lte.299'],
        ['country_name', 'ilike.*ivo*'],
        ['calling_code', 'is.null'],
        ['country_name', 'not.is.null']
      ]);
    });

    it('keeps a wildcard typed by the user and skips incomplete filters', () => {
      const request = service
        .rowsRequest(
          table,
          gridQuery({
            filters: [
              { column: 'country_name', operator: 'ilike', value: 'Fr*' },
              { column: 'country_code', operator: 'eq', value: '' },
              { column: '', operator: 'eq', value: 'x' }
            ]
          })
        )
        .toRequest();

      const query = new URLSearchParams(request.query);
      expect(query.get('country_name')).toBe('ilike.Fr*');
      expect(query.has('country_code')).toBeFalse();
      expect(query.has('')).toBeFalse();
    });

    it('searches the filterable text columns with or=(ilike)', () => {
      const request = service
        .rowsRequest(table, gridQuery({ search: ' ivo ' }))
        .toRequest();

      // `notes` is text but not filterable; `calling_code` is not text.
      expect(new URLSearchParams(request.query).get('or')).toBe(
        '(country_name.ilike.*ivo*,country_code.ilike.*ivo*)'
      );
    });

    it('quotes a search term holding a space or a reserved character', () => {
      const request = service
        .rowsRequest(table, gridQuery({ search: 'cote, ivoire' }))
        .toRequest();

      expect(new URLSearchParams(request.query).get('or')).toBe(
        '(country_name.ilike."*cote, ivoire*",country_code.ilike."*cote, ivoire*")'
      );
    });

    it('keeps the spaces of a quoted term that also holds a double quote', () => {
      const request = service
        .rowsRequest(table, gridQuery({ search: 'a "b c' }))
        .toRequest();

      expect(new URLSearchParams(request.query).get('or')).toBe(
        '(country_name.ilike."*a \\"b c*",country_code.ilike."*a \\"b c*")'
      );
    });

    it('adds no search when the table has no filterable text column', () => {
      const numbers = {
        ...table,
        columns: [column('id', 'int8', { primary_key: true })]
      };
      const request = service
        .rowsRequest(numbers, gridQuery({ search: 'abc' }))
        .toRequest();

      expect(new URLSearchParams(request.query).has('or')).toBeFalse();
    });
  });

  describe('writes', () => {
    const table = countriesTable();

    it('inserts through /rest/v1/{table} and asks for the row back', async () => {
      const response = firstValueFrom(
        service.insert(table, { country_code: 'CI' })
      );

      const req = http.expectOne((request) =>
        request.url.startsWith(`${base}/countries`)
      );
      expect(req.request.method).toBe('POST');
      expect(req.request.body).toEqual({ country_code: 'CI' });
      expect(req.request.headers.get('Prefer')).toContain('return=representation');
      req.flush([{ id: 7, country_code: 'CI' }], {
        status: 201,
        statusText: 'Created'
      });

      expect((await response).data).toEqual([{ id: 7, country_code: 'CI' }]);
    });

    it('pins an update and a delete to the primary key of the row', async () => {
      const update = firstValueFrom(
        service.update(table, { id: 7, country_code: 'CI' }, { country_code: 'CIV' })
      );
      const patch = http.expectOne((request) => request.method === 'PATCH');
      expect(queryOf(patch.request.urlWithParams).get('id')).toBe('eq.7');
      expect(patch.request.body).toEqual({ country_code: 'CIV' });
      patch.flush([{ id: 7, country_code: 'CIV' }]);
      await update;

      const removal = firstValueFrom(service.delete(table, { id: 7 }));
      const del = http.expectOne((request) => request.method === 'DELETE');
      expect(queryOf(del.request.urlWithParams).get('id')).toBe('eq.7');
      del.flush([{ id: 7 }]);
      await removal;
    });

    it('returns a policy refusal as a value, never as a thrown error', async () => {
      const response = firstValueFrom(
        service.insert(table, { country_code: 'CI' })
      );
      http
        .expectOne((request) => request.method === 'POST')
        .flush(
          {
            code: '42501',
            message: 'new row violates row-level security policy',
            details: null,
            hint: null
          },
          { status: 403, statusText: 'Forbidden' }
        );

      const { data, error, status } = await response;
      expect(data).toBeNull();
      expect(error?.code).toBe('42501');
      expect(status).toBe(403);
    });

    it('refuses to write a row it cannot target', () => {
      const keyless = { ...table, primary_key: [] };

      expect(() =>
        service.update(keyless, { id: 1 }, { country_code: 'X' })
      ).toThrowError(/no primary key/);
      expect(() => service.delete(table, { country_code: 'CI' })).toThrowError(
        /no value for its key id/
      );
      http.expectNone(() => true);
    });
  });

  describe('foreign keys', () => {
    const cities = {
      name: 'towns',
      table: 'cities',
      public: false,
      primary_key: ['id'],
      columns: [column('id', 'int8', { primary_key: true }), column('country_id', 'int8'), column('mayor_id', 'int8'), column('zone_id', 'int8')]
    };
    const people = {
      name: 'people',
      table: 'persons',
      public: false,
      primary_key: ['id'],
      columns: [column('id', 'int8', { primary_key: true, filterable: false }), column('title', 'int4'), column('email', 'varchar', { filterable: false })]
    };
    const relation = (columnName: string, foreignTable: string, foreignColumns = ['id']): SchemaRelation => ({
      name: `cities_${columnName}_fkey`,
      table: 'cities',
      columns: [columnName],
      foreign_table: foreignTable,
      foreign_columns: foreignColumns,
      on_delete: 'restrict'
    });

    it('maps a foreign key to the exposed table it references and guesses the column shown', () => {
      const targets = foreignKeyTargets(
        cities,
        [cities, people, { ...countriesTable(), columns: [...countriesTable().columns, column('name', 'varchar')] }],
        [
          relation('country_id', 'countries'),
          relation('mayor_id', 'persons'),
          // Not exposed, or a relation of another table: the plain input stays.
          relation('zone_id', 'zones'),
          { ...relation('id', 'countries'), table: 'elsewhere' }
        ]
      );

      expect(targets).toEqual({
        country_id: { resource: 'countries', key: 'id', display: 'name', keyFilterable: true },
        // `title` is not a text, `email` cannot be filtered: the key alone, under the name of the resource.
        mayor_id: { resource: 'people', key: 'id', display: null, keyFilterable: false }
      });
    });

    it('searches the display column through the Data API, ten rows at most', () => {
      const request = service
        .lookupRequest({ resource: 'countries', key: 'id', display: 'name', keyFilterable: true }, ' fra ')
        .toRequest();

      expect(request.method).toBe('GET');
      expect(request.table).toBe('countries');
      expect(params(request)).toEqual([
        ['select', 'id,name'],
        ['name', 'ilike.*fra*'],
        ['limit', '10']
      ]);
    });

    it('matches the key itself when the target has no display column', () => {
      const byKey = { resource: 'people', key: 'id', display: null, keyFilterable: true };

      expect(params(service.lookupRequest(byKey, '12').toRequest())).toEqual([
        ['select', 'id'],
        ['id', 'eq.12'],
        ['limit', '10']
      ]);
      expect(params(service.lookupRequest({ ...byKey, keyFilterable: false }, '12').toRequest())).toEqual([
        ['select', 'id'],
        ['limit', '10']
      ]);
    });

    it('reads the relations of the schema once, and none when they cannot be read', async () => {
      const targets = firstValueFrom(service.foreignKeys(cities));
      http.expectOne(`${base}/admin/tables`).flush({ data: [cities, countriesTable()] });
      http.expectOne('http://api.test/api/studio/schema').flush({ data: { tables: [], relations: [relation('country_id', 'countries')] }, meta: {} });

      expect(Object.keys(await targets)).toEqual(['country_id']);

      // Cached: no second request.
      expect(Object.keys(await firstValueFrom(service.foreignKeys(cities)))).toEqual(['country_id']);

      const failed = firstValueFrom(service.relations(true));
      http.expectOne('http://api.test/api/studio/schema').flush({ message: 'Forbidden' }, { status: 403, statusText: 'Forbidden' });
      expect(await failed).toEqual([]);
    });
  });
});
