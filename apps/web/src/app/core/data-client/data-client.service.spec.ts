import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withXhr } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthClient } from '../auth-client';
import { OFFLINE_DB_NAME } from '../offline/offline-store';
import { DATA_API_URL, DataClient } from './data-client.service';
import { Tables, TablesInsert } from './database.types';

/** Compile-time equality of two types (checked by `tsc -p tsconfig.spec.json`). */
type Equals<A, B> =
  (<X>() => X extends A ? 1 : 2) extends <X>() => X extends B ? 1 : 2
    ? true
    : false;
function assertType<T extends true>(): T | void {
  return;
}

interface LegacyCountry {
  id: number;
  label: string;
}

describe('DataClient', () => {
  const base = 'http://api.test/rest/v1';
  let db: DataClient;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: DATA_API_URL, useValue: base },
        // No session: the offline layer stays out of the way of these tests.
        { provide: AuthClient, useValue: { user: signal(null) } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: OFFLINE_DB_NAME, useValue: 'data-client-spec' }
      ]
    });
    db = TestBed.inject(DataClient);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('types a generated table without a type argument', async () => {
    const response = firstValueFrom(
      db.from('countries').select('id,country_code').eq('id', 1)
    );

    const req = http.expectOne((request) =>
      request.url.startsWith(`${base}/countries?`)
    );
    expect(req.request.method).toBe('GET');
    req.flush([{ id: 1, country_code: 'CI' }]);

    const { data } = await response;
    assertType<Equals<typeof data, Tables<'countries'>[] | null>>();
    expect(data).toEqual([
      { id: 1, country_code: 'CI' } as Tables<'countries'>
    ]);
  });

  it('types inserts and updates with the generated Insert/Update', () => {
    const row: TablesInsert<'countries'> = {
      country_code: 'SN',
      country_name: 'Senegal',
      dial_code: '+221',
      image_url: 'sn.png'
    };
    expect(db.from('countries').insert(row).toRequest().body).toEqual(row);
    expect(
      db
        .from('countries')
        .update({ country_name: 'Sénégal' })
        .eq('id', 2)
        .toRequest().method
    ).toBe('PATCH');

    // @ts-expect-error country_code, country_name, dial_code and image_url are required
    db.from('countries').insert({ calling_code: '221' });
    // @ts-expect-error id is a number
    db.from('countries').update({ id: 'two' });
    // @ts-expect-error hidden columns (users.password) are not part of a row
    assertType<Equals<Tables<'users'>['password'], string>>();
  });

  it('keeps explicit row types and unknown tables working', () => {
    const legacy = db.from<LegacyCountry>('countries');
    legacy.insert({ label: 'x' });
    assertType<
      Equals<Parameters<typeof legacy.update>[0], Partial<LegacyCountry>>
    >();

    const untyped = db.from('not_generated');
    untyped.insert({ anything: 1 });
    assertType<
      Equals<
        Parameters<typeof untyped.update>[0],
        Partial<Record<string, unknown>>
      >
    >();

    expect(legacy.select().toRequest().table).toBe('countries');
  });
});
