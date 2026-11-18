import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withXhr } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting
} from '@angular/common/http/testing';
import { STORAGE_URL } from './storage-client.config';
import { StorageClient } from './storage-client.service';
import { StorageError } from './storage-client.types';

describe('StorageClient', () => {
  const base = 'http://api.test/storage/v1';
  let storage: StorageClient;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: STORAGE_URL, useValue: base + '/' }
      ]
    });
    storage = TestBed.inject(StorageClient);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  describe('without a network (version 1: an upload is refused, never queued)', () => {
    it('refuses an upload at once, sends nothing and says nothing was kept', async () => {
      spyOnProperty(navigator, 'onLine').and.returnValue(false);

      const result = await storage.from('docs').upload('a.pdf', new Blob(['%PDF']));

      http.expectNone(() => true);
      expect(result.data).toBeNull();
      expect(result.error?.error).toBe('offline_upload');
      expect(result.error?.message).toContain('nothing was sent');
    });

    it('refuses a resumable upload the same way', async () => {
      spyOnProperty(navigator, 'onLine').and.returnValue(false);

      const result = await storage.from('docs').uploadResumable('big.bin', new Blob(['abcdef']));

      http.expectNone(() => true);
      expect(result.error?.error).toBe('offline_upload');
    });

    it('names an unreachable server as such when the request fails on the network', async () => {
      const result = storage.from('docs').upload('a.pdf', new Blob(['%PDF']));

      http.expectOne(`${base}/object/docs/a.pdf`).error(new ProgressEvent('error'), { status: 0 });

      expect((await result).error?.error).toBe('offline_upload');
    });
  });

  it('uploads a Blob as multipart with x-upsert and encoded path segments', async () => {
    const result = storage
      .from('docs')
      .upload('folder/my file.pdf', new Blob(['%PDF']), {
        upsert: true,
        cacheControl: '60'
      });

    const req = http.expectOne(`${base}/object/docs/folder/my%20file.pdf`);
    expect(req.request.method).toBe('POST');
    expect(req.request.headers.get('x-upsert')).toBe('true');
    expect(req.request.body instanceof FormData).toBeTrue();
    expect((req.request.body as FormData).get('cacheControl')).toBe('60');
    req.flush({ Id: 'uuid', Key: 'docs/folder/my file.pdf' });

    expect(await result).toEqual({
      data: {
        id: 'uuid',
        path: 'folder/my file.pdf',
        fullPath: 'docs/folder/my file.pdf'
      },
      error: null
    });
  });

  it('sends a string as a raw body', async () => {
    const result = storage
      .from('docs')
      .upload('a.csv', 'a,b', { contentType: 'text/csv' });

    const req = http.expectOne(`${base}/object/docs/a.csv`);
    expect(req.request.body).toBe('a,b');
    expect(req.request.headers.get('Content-Type')).toBe('text/csv');
    req.flush({ Id: 'id', Key: 'docs/a.csv' });

    expect((await result).error).toBeNull();
  });

  it('lists with Supabase defaults and maps errors to StorageError', async () => {
    const result = storage.from('docs').list('folder', { limit: 10 });

    const req = http.expectOne(`${base}/object/list/docs`);
    expect(req.request.body).toEqual(
      jasmine.objectContaining({ prefix: 'folder', limit: 10, offset: 0 })
    );
    req.flush(
      {
        statusCode: '404',
        error: 'bucket_not_found',
        message: 'Bucket not found'
      },
      { status: 404, statusText: 'Not Found' }
    );

    const { data, error } = await result;
    expect(data).toBeNull();
    expect(error instanceof StorageError).toBeTrue();
    expect(error?.statusCode).toBe(404);
    expect(error?.error).toBe('bucket_not_found');
  });

  it('builds absolute signed and public URLs', async () => {
    const signed = storage
      .from('docs')
      .createSignedUrl('a b.pdf', 60, { download: true });
    const req = http.expectOne(`${base}/object/sign/docs/a%20b.pdf`);
    expect(req.request.body).toEqual(
      jasmine.objectContaining({ expiresIn: 60 })
    );
    req.flush({ signedURL: '/object/sign/docs/a%20b.pdf?token=t' });

    expect((await signed).data?.signedUrl).toBe(
      `${base}/object/sign/docs/a%20b.pdf?token=t&download=`
    );

    expect(storage.from('avatars').getPublicUrl('me.png').data.publicUrl).toBe(
      `${base}/object/public/avatars/me.png`
    );
    expect(
      storage
        .from('avatars')
        .getPublicUrl('me.png', { transform: { width: 64 } }).data.publicUrl
    ).toBe(`${base}/render/image/public/avatars/me.png?width=64`);
  });

  it('removes objects with a prefixes body', async () => {
    const result = storage.from('docs').remove(['a.txt', 'b.txt']);

    const req = http.expectOne(`${base}/object/docs`);
    expect(req.request.method).toBe('DELETE');
    expect(req.request.body).toEqual({ prefixes: ['a.txt', 'b.txt'] });
    req.flush([]);

    expect((await result).data).toEqual([]);
  });

  it('uploads resumably in TUS chunks', async () => {
    const result = storage
      .from('docs')
      .uploadResumable('big.bin', new Blob(['abcdef']), { chunkSize: 4 });

    const create = http.expectOne(`${base}/upload/resumable`);
    expect(create.request.headers.get('Upload-Length')).toBe('6');
    create.flush(null, {
      status: 201,
      statusText: 'Created',
      headers: { Location: `${base}/upload/resumable/u1` }
    });
    await Promise.resolve();
    await new Promise((resolve) => setTimeout(resolve));

    const first = http.expectOne(`${base}/upload/resumable/u1`);
    expect(first.request.headers.get('Upload-Offset')).toBe('0');
    first.flush(null, {
      status: 204,
      statusText: 'No Content',
      headers: { 'Upload-Offset': '4' }
    });
    await new Promise((resolve) => setTimeout(resolve));

    const second = http.expectOne(`${base}/upload/resumable/u1`);
    expect(second.request.headers.get('Upload-Offset')).toBe('4');
    second.flush(null, {
      status: 204,
      statusText: 'No Content',
      headers: { 'Upload-Offset': '6' }
    });

    expect(await result).toEqual({
      data: { path: 'big.bin', uploadUrl: `${base}/upload/resumable/u1` },
      error: null
    });
  });

  it('cancels an upload through its AbortSignal', async () => {
    const controller = new AbortController();
    const result = storage
      .from('docs')
      .upload('a.pdf', new Blob(['%PDF']), { signal: controller.signal });

    const req = http.expectOne(`${base}/object/docs/a.pdf`);
    controller.abort();

    expect(req.cancelled).toBeTrue();
    const { data, error } = await result;
    expect(data).toBeNull();
    expect(error?.error).toBe('aborted');
  });

  it('stops and terminates a resumable upload aborted between chunks', async () => {
    const controller = new AbortController();
    const result = storage
      .from('docs')
      .uploadResumable('big.bin', new Blob(['abcdef']), {
        chunkSize: 4,
        signal: controller.signal
      });

    http
      .expectOne(`${base}/upload/resumable`)
      .flush(null, {
        status: 201,
        statusText: 'Created',
        headers: { Location: `${base}/upload/resumable/u1` }
      });
    await new Promise((resolve) => setTimeout(resolve));

    const first = http.expectOne((req) => req.method === 'PATCH');
    controller.abort();
    expect(first.cancelled).toBeTrue();
    await new Promise((resolve) => setTimeout(resolve));

    const termination = http.expectOne(`${base}/upload/resumable/u1`);
    expect(termination.request.method).toBe('DELETE');
    termination.flush(null, { status: 204, statusText: 'No Content' });

    expect((await result).error?.error).toBe('aborted');
  });
});
