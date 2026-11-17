import { provideHttpClient, withXhr } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthClient } from '../auth-client';
import { OfflineCache } from '../offline/offline-cache.service';
import { OFFLINE_DB_NAME, OfflineStore } from '../offline/offline-store';
import { DATA_API_URL, DataClient } from './data-client.service';

// The DataClient with the offline layer on, signed in: what the pages see.
describe('DataClient offline', () => {
  const base = 'http://api.test/rest/v1';
  let db: DataClient;
  let http: HttpTestingController;
  let cache: OfflineCache;
  let store: OfflineStore;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: DATA_API_URL, useValue: base },
        { provide: AuthClient, useValue: { user: signal({ id: 'user-a' }) } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: OFFLINE_DB_NAME, useValue: `data-client-offline-${Math.random().toString(36).slice(2)}` }
      ]
    });
    db = TestBed.inject(DataClient);
    http = TestBed.inject(HttpTestingController);
    cache = TestBed.inject(OfflineCache);
    store = TestBed.inject(OfflineStore);
  });

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    http.verify();
    await store.destroy();
  });

  it('serves a list of the pilot table from the local copy when the request fails on the network', async () => {
    const online = firstValueFrom(db.from('categories').select('*').order('name'));
    http.expectOne((r) => r.url.startsWith(`${base}/categories?`)).flush([{ id: 1, name: 'A' }]);
    expect((await online).error).toBeNull();
    await cache.idle();

    const offline = firstValueFrom(db.from('categories').select('*').order('name'));
    http
      .expectOne((r) => r.url.startsWith(`${base}/categories?`))
      .error(new ProgressEvent('error'), { status: 0 });
    const { data, error, fromCache } = await offline;

    expect(error).toBeNull();
    expect(data).toEqual([{ id: 1, name: 'A' } as never]);
    expect(fromCache).toBeDefined();
  });

  it('does not even send the request when the browser is offline', async () => {
    const online = firstValueFrom(db.from('countries').select('*'));
    http.expectOne((r) => r.url.startsWith(`${base}/countries?`)).flush([{ id: 1 }]);
    await online;
    await cache.idle();

    window.dispatchEvent(new Event('offline'));
    const { data } = await firstValueFrom(db.from('countries').select('*'));
    http.expectNone((r) => r.url.startsWith(`${base}/countries`));
    expect(data).toEqual([{ id: 1 } as never]);
  });

  it('fails a write at once offline with a message, not a raw error', async () => {
    window.dispatchEvent(new Event('offline'));
    const { data, error, status } = await firstValueFrom(db.from('categories').insert({ name: 'x' } as never));

    http.expectNone(`${base}/categories`);
    expect(data).toBeNull();
    expect(status).toBe(0);
    expect(error?.message).toBe('offline.online_only');
  });
});
