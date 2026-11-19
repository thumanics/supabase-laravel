import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { AuthClient } from '../auth-client';
import { StorageClient, StorageError } from '../storage-client';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_FILES_CONFIG, OFFLINE_FILES_DEFAULTS } from './offline-files.config';
import { OfflineFilesService, isPlainObjectRef, safeObjectUrl } from './offline-files.service';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';

/** "Available offline": kept by (bucket, name) and version, refreshed on a new version, evicted least recently used. */
describe('safeObjectUrl', () => {
  it('never lets an active type be shown on the application origin', async () => {
    for (const type of ['text/html', 'image/svg+xml', 'application/xhtml+xml', 'text/xml', 'application/javascript', '']) {
      const made = safeObjectUrl(new Blob(['<script>alert(1)</script>'], { type }));
      expect(made.inline).withContext(type).toBeFalse();
      const served = await fetch(made.url).then((r) => r.blob());
      expect(served.type).withContext(type).toBe('application/octet-stream');
      URL.revokeObjectURL(made.url);
    }
  });

  it('shows inert types as they are', () => {
    for (const type of ['image/png', 'application/pdf', 'text/plain; charset=utf-8', 'video/mp4']) {
      const made = safeObjectUrl(new Blob(['x'], { type }));
      expect(made.inline).withContext(type).toBeTrue();
      URL.revokeObjectURL(made.url);
    }
  });
});

describe('OfflineFilesService', () => {
  let store: OfflineStore;
  let cache: OfflineCache;
  let files: OfflineFilesService;
  let versions: Record<string, string>;
  let downloads: string[];
  let infoError: StorageError | null;
  let downloadError: StorageError | null;

  const bytes = (size: number, fill = 1) => new Blob([new Uint8Array(size).fill(fill)], { type: 'text/plain' });

  beforeEach(async () => {
    versions = { 'a.txt': 'v1', 'b.txt': 'v1', 'c.txt': 'v1' };
    downloads = [];
    infoError = null;
    downloadError = null;
    const api = {
      info: (path: string) =>
        Promise.resolve(infoError === null ? { data: { version: versions[path], metadata: { mimetype: 'text/plain', size: 100 } }, error: null } : { data: null, error: infoError }),
      download: (path: string) => {
        downloads.push(path);
        return Promise.resolve(downloadError === null ? { data: bytes(100, Number(versions[path].slice(1))), error: null } : { data: null, error: downloadError });
      }
    };
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AuthClient, useValue: { user: signal({ id: 'user-a' }) } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: StorageClient, useValue: { from: () => api } },
        { provide: OFFLINE_FILES_CONFIG, useValue: { ...OFFLINE_FILES_DEFAULTS, cacheBytes: 250, minFreeBytes: 0 } },
        { provide: OFFLINE_DB_NAME, useValue: `files-spec-${Math.random().toString(36).slice(2)}` }
      ]
    });
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
    files = TestBed.inject(OfflineFilesService);
    await cache.bindUser('user-a');
  });

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    await store.destroy();
  });

  it('keeps the bytes under bucket, name and version, and says so', async () => {
    expect(await files.keep('docs', 'a.txt')).toEqual({ ok: true });

    const kept = await store.getFile('docs', 'a.txt');
    expect(kept?.version).toBe('v1');
    expect(kept?.userId).toBe('user-a');
    expect(kept?.size).toBe(100);
    expect(files.isAvailable('docs', 'a.txt')).toBeTrue();
    expect(files.isAvailable('docs', 'b.txt')).toBeFalse();
  });

  it('never keys or serves a signed URL', async () => {
    for (const path of ['a.txt?token=abc', 'https://api.test/object/sign/docs/a.txt?token=x', '/storage/v1/object/docs/a.txt', 'a.txt#frag', '../a.txt']) {
      expect(isPlainObjectRef('docs', path)).toBeFalse();
      expect((await files.keep('docs', path)).ok).toBeFalse();
    }
    expect(isPlainObjectRef('docs', 'folder/a.txt')).toBeTrue();
    expect(await store.listFiles('user-a')).toEqual([]);
    expect(downloads).toEqual([]);
    // Every key that was stored is a plain (bucket, name).
    await files.keep('docs', 'a.txt');
    expect((await store.listFiles('user-a')).every((file) => !/token=|:\/\//.test(file.path + file.bucket))).toBeTrue();
  });

  it('serves a kept file from the device when offline, without a request', async () => {
    await files.keep('docs', 'a.txt');
    downloads.length = 0;
    window.dispatchEvent(new Event('offline'));

    const opened = await files.open('docs', 'a.txt');

    expect(opened.ok).toBeTrue();
    expect(opened.ok && opened.fromCache).toBeTrue();
    expect(opened.ok && opened.url.startsWith('blob:')).toBeTrue();
    expect(downloads).toEqual([]);
    if (opened.ok) {
      files.release(opened.url);
    }
  });

  it('refuses to keep a file while offline, and to open one that was never kept', async () => {
    window.dispatchEvent(new Event('offline'));

    expect((await files.keep('docs', 'a.txt')).ok).toBeFalse();
    expect((await files.open('docs', 'b.txt')).ok).toBeFalse();
  });

  it('reads the file again when the server version changed', async () => {
    await files.keep('docs', 'a.txt');
    versions['a.txt'] = 'v2';
    downloads.length = 0;

    const opened = await files.open('docs', 'a.txt');

    expect(downloads).toEqual(['a.txt']);
    expect((await store.getFile('docs', 'a.txt'))?.version).toBe('v2');
    expect(opened.ok && opened.fromCache).toBeFalse();
    if (opened.ok) {
      files.release(opened.url);
    }
  });

  it('does not read it again while the version is the same', async () => {
    await files.keep('docs', 'a.txt');
    downloads.length = 0;

    const opened = await files.open('docs', 'a.txt');

    expect(downloads).toEqual([]);
    if (opened.ok) {
      files.release(opened.url);
    }
  });

  it('refreshes every kept file on demand and lets go of one the account can no longer read', async () => {
    await files.keep('docs', 'a.txt');
    await files.keep('docs', 'b.txt');
    versions['a.txt'] = 'v2';
    downloads.length = 0;

    await files.refreshAll();
    expect(downloads).toEqual(['a.txt']);

    infoError = new StorageError('Object not found', 404, 'not_found');
    await files.refreshAll();
    expect(await store.listFiles('user-a')).toEqual([]);
  });

  it('serves what is here when the server cannot be reached', async () => {
    await files.keep('docs', 'a.txt');
    infoError = new StorageError('offline', 0, 'offline_upload');

    const opened = await files.open('docs', 'a.txt');

    expect(opened.ok && opened.fromCache).toBeTrue();
    expect((await store.listFiles('user-a')).length).toBe(1);
    if (opened.ok) {
      files.release(opened.url);
    }
  });

  it('evicts the least recently used file once over the cap, never the one just kept', async () => {
    await files.keep('docs', 'a.txt');
    await new Promise<void>((resolve) => setTimeout(resolve, 5));
    await files.keep('docs', 'b.txt');
    await new Promise<void>((resolve) => setTimeout(resolve, 5));
    // a.txt is opened: b.txt is now the least recently used.
    const opened = await files.open('docs', 'a.txt');
    if (opened.ok) {
      files.release(opened.url);
    }
    await new Promise<void>((resolve) => setTimeout(resolve, 5));

    await files.keep('docs', 'c.txt');

    expect((await store.listFiles('user-a')).map((file) => file.path).sort()).toEqual(['a.txt', 'c.txt']);
    expect(files.bytes()).toBe(200);
  });

  it('refuses a file larger than the whole cap', async () => {
    const big = TestBed.inject(OFFLINE_FILES_CONFIG);
    expect(big.cacheBytes).toBe(250);
    downloadError = null;
    spyOn(window, 'fetch');
    const api = TestBed.inject(StorageClient).from('docs') as unknown as { download: (path: string) => Promise<unknown> };
    spyOn(api, 'download').and.returnValue(Promise.resolve({ data: bytes(300), error: null }));

    const result = await files.keep('docs', 'a.txt');

    expect(result.ok).toBeFalse();
    expect(await store.listFiles('user-a')).toEqual([]);
  });

  it('removes a file on request', async () => {
    await files.keep('docs', 'a.txt');

    await files.remove('docs', 'a.txt');

    expect(files.isAvailable('docs', 'a.txt')).toBeFalse();
    expect(await store.getFile('docs', 'a.txt')).toBeUndefined();
  });

  it('is cleared with the copy at sign-out and never served to another account', async () => {
    await files.keep('docs', 'a.txt');
    expect(await store.measure().then((measure) => measure.files)).toBe(100);

    await cache.onSignedOut();
    expect(await store.listFiles('user-a')).toEqual([]);

    await store.putFile({ bucket: 'docs', path: 'x.txt', userId: 'user-z', version: 'v1', name: 'x', size: 1, type: '', blob: bytes(1), savedAt: 1, usedAt: 1 });
    expect(await store.listFiles('user-a')).toEqual([]);
    await cache.bindUser('user-a');
    window.dispatchEvent(new Event('offline'));
    expect((await files.open('docs', 'x.txt')).ok).toBeFalse();
  });
});
