import { provideHttpClient, withXhr } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { TranslateService } from '@ngx-translate/core';
import { AuthClient } from '../auth-client';
import { OFFLINE_UPLOAD_CODE, StorageClient, StorageError, StorageResult } from '../storage-client';
import { OfflineCache } from './offline-cache.service';
import { OFFLINE_FILES_CONFIG, OFFLINE_FILES_DEFAULTS } from './offline-files.config';
import { OFFLINE_DB_NAME, OfflineStore } from './offline-store';
import { UploadQueueService } from './upload-queue.service';

const READY = JSON.stringify({ epoch: 'e1', cursor: 'c', ready: true, primaryKey: 'id', lastPullAt: 1, sweepPending: false });

interface Call {
  path: string;
  uploadUrl: string | undefined;
}

/** The queue of the files chosen without a network: caps, order against the changes, refusals, resuming. */
describe('UploadQueueService', () => {
  let store: OfflineStore;
  let cache: OfflineCache;
  let queue: UploadQueueService;
  let calls: Call[];
  let behaviour: (path: string, options: { onUploadUrl?: (url: string) => void; onProgress?: (sent: number, total: number) => void }) => Promise<StorageResult<unknown>>;
  let info: () => Promise<StorageResult<unknown>>;
  let direct: Call[];
  let directResult: () => Promise<StorageResult<unknown>>;
  const quota = (usage: number, total: number) =>
    spyOn(navigator.storage, 'estimate').and.returnValue(Promise.resolve({ usage, quota: total }));

  const file = (size: number, name = 'a.txt') => new File([new Uint8Array(size)], name, { type: 'text/plain' });
  const failure = (status: number, code = 'http_error') => Promise.resolve({ data: null, error: new StorageError(`HTTP ${status}`, status, code) });
  const ok = () => Promise.resolve({ data: { path: 'x', uploadUrl: 'u' }, error: null });

  const seed = async () => {
    await cache.bindUser('user-a');
    await cache.commit(cache.captureOwner(), () =>
      store.applyPage('categories', {
        upserts: [{ table: 'categories', key: '1', row: { id: 1, name: 'A', icon: 'x', order: 1 } }],
        remove: [],
        state: READY
      })
    );
  };

  /** An edit of the category that names the file, waiting on it. */
  const editNaming = async (upload: { bucket: string; path: string }) => {
    const ids = await store.uploadIdsFor('user-a', [`${upload.bucket}/${upload.path}`]);
    await store.stageUpdate({ userId: 'user-a', table: 'categories', key: '1', changes: { icon: `${upload.bucket}/${upload.path}` }, dependsOn: ids, newId: 'm1', now: 5 });
    return ids;
  };

  const flush = () => queue.flush(cache.captureOwner()!);

  beforeEach(() => {
    calls = [];
    direct = [];
    behaviour = () => ok();
    info = () => Promise.resolve({ data: { metadata: { size: 0 } }, error: null });
    directResult = () => ok();
    const api = {
      uploadResumable: (path: string, _blob: Blob, options: { uploadUrl?: string; onUploadUrl?: (url: string) => void; onProgress?: (sent: number, total: number) => void }) => {
        calls.push({ path, uploadUrl: options.uploadUrl });
        return behaviour(path, options);
      },
      upload: (path: string) => {
        direct.push({ path, uploadUrl: undefined });
        return directResult();
      },
      info: () => info()
    };
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withXhr()),
        provideHttpClientTesting(),
        { provide: AuthClient, useValue: { user: signal({ id: 'user-a' }) } },
        { provide: TranslateService, useValue: { instant: (key: string) => key } },
        { provide: StorageClient, useValue: { from: () => api } },
        { provide: OFFLINE_FILES_CONFIG, useValue: { ...OFFLINE_FILES_DEFAULTS, maxFileBytes: 1000, maxQueueBytes: 2500, minFreeBytes: 0 } },
        { provide: OFFLINE_DB_NAME, useValue: `uploads-spec-${Math.random().toString(36).slice(2)}` }
      ]
    });
    store = TestBed.inject(OfflineStore);
    cache = TestBed.inject(OfflineCache);
    queue = TestBed.inject(UploadQueueService);
  });

  afterEach(async () => {
    await cache.idle();
    window.dispatchEvent(new Event('online'));
    await store.destroy();
  });

  describe('caps', () => {
    beforeEach(seed);

    it('refuses a file over the per-file cap with a message and keeps nothing', async () => {
      const result = await queue.enqueue({ bucket: 'b', path: 'f/big.txt', file: file(1001) });

      expect(result.ok).toBeFalse();
      expect(result.ok === false && result.code).toBe('too_large');
      expect(await store.listUploads('user-a')).toEqual([]);
    });

    it('refuses a file that would take the queue over its total', async () => {
      expect((await queue.enqueue({ bucket: 'b', path: 'f/1', file: file(1000) })).ok).toBeTrue();
      expect((await queue.enqueue({ bucket: 'b', path: 'f/2', file: file(1000) })).ok).toBeTrue();

      const third = await queue.enqueue({ bucket: 'b', path: 'f/3', file: file(600) });

      expect(third.ok === false && third.code).toBe('queue_full');
      expect((await store.listUploads('user-a')).length).toBe(2);
    });

    it('refuses when the browser quota is too low (navigator.storage.estimate)', async () => {
      quota(990, 1000);

      const result = await queue.enqueue({ bucket: 'b', path: 'f/q', file: file(100) });

      expect(result.ok === false && result.code).toBe('no_room');
      expect(await store.listUploads('user-a')).toEqual([]);
    });

    it('keeps a file within the caps, bound to the signed-in user', async () => {
      const result = await queue.enqueue({ bucket: 'b', path: 'f/ok.txt', file: file(500, 'ok.txt') });

      expect(result.ok).toBeTrue();
      const [stored] = await store.listUploads('user-a');
      expect(stored.userId).toBe('user-a');
      expect(stored.size).toBe(500);
      expect(stored.state).toBe('pending');
      expect(await store.listUploads('somebody-else')).toEqual([]);
    });
  });

  describe('upload()', () => {
    beforeEach(seed);

    it('sends at once while online', async () => {
      const outcome = await queue.upload('b', 'f/now.txt', file(10));

      expect(outcome).toEqual({ queued: false, error: null });
      expect(direct.length).toBe(1);
    });

    it('keeps the file instead of sending it while offline', async () => {
      window.dispatchEvent(new Event('offline'));

      const outcome = await queue.upload('b', 'f/later.txt', file(10));

      expect(outcome.queued).toBeTrue();
      expect(direct).toEqual([]);
      expect((await store.listUploads('user-a')).map((upload) => upload.path)).toEqual(['f/later.txt']);
    });

    it('keeps the file when the server cannot be reached', async () => {
      directResult = () => Promise.resolve({ data: null, error: new StorageError('offline', 0, OFFLINE_UPLOAD_CODE) });

      const outcome = await queue.upload('b', 'f/lost.txt', file(10));

      expect(outcome.queued).toBeTrue();
      expect((await store.listUploads('user-a')).length).toBe(1);
    });

    it('does not keep a file the server refused: that answer is final', async () => {
      directResult = () => failure(415, 'invalid_mime_type');

      const outcome = await queue.upload('b', 'f/bad.txt', file(10));

      expect(outcome.queued).toBeFalse();
      expect(outcome.error?.statusCode).toBe(415);
      expect(await store.listUploads('user-a')).toEqual([]);
    });

    it('says why a file kept for later was refused', async () => {
      window.dispatchEvent(new Event('offline'));

      const outcome = await queue.upload('b', 'f/huge.txt', file(5000));

      expect(outcome.queued).toBeFalse();
      expect(outcome.error?.error).toBe('offline_upload_too_large');
    });
  });

  describe('order against the changes that name a file', () => {
    beforeEach(seed);

    it('releases a change only after its file was uploaded', async () => {
      const kept = await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });
      const upload = kept.ok ? kept.upload : null!;
      const ids = await editNaming(upload);
      expect(ids).toEqual([upload.id]);

      // Nothing leaves while the file is still on the device.
      expect(await store.takeBatch('user-a', 10, 6)).toEqual([]);

      expect(await flush()).toBeTrue();

      expect(calls.map((call) => call.path)).toEqual(['f/doc.txt']);
      expect(await store.listUploads('user-a')).toEqual([]);
      const released = await store.takeBatch('user-a', 10, 6);
      expect(released.map((entry) => entry.id)).toEqual(['m1']);
    });

    it('sends the files oldest first', async () => {
      await queue.enqueue({ bucket: 'b', path: 'f/one', file: file(10) });
      await new Promise<void>((resolve) => setTimeout(resolve, 5));
      await queue.enqueue({ bucket: 'b', path: 'f/two', file: file(10) });

      await flush();

      expect(calls.map((call) => call.path)).toEqual(['f/one', 'f/two']);
    });

    it('keeps the change waiting when the network fails, and the file queued with its error', async () => {
      behaviour = () => Promise.resolve({ data: null, error: new StorageError('offline', 0, OFFLINE_UPLOAD_CODE) });
      const kept = await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });
      await editNaming(kept.ok ? kept.upload : null!);

      expect(await flush()).toBeFalse();

      const [stored] = await store.listUploads('user-a');
      expect(stored.state).toBe('pending');
      expect(stored.lastError?.code).toBe('network');
      expect(await store.takeBatch('user-a', 10, 6)).toEqual([]);
    });
  });

  describe('a file the server refuses', () => {
    beforeEach(seed);

    it('goes failed with the reason and refuses the changes that named it (rolled back)', async () => {
      behaviour = () => failure(413, 'payload_too_large');
      const kept = await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });
      await editNaming(kept.ok ? kept.upload : null!);

      await flush();

      const [stored] = await store.listUploads('user-a');
      expect(stored.state).toBe('failed');
      expect(stored.lastError?.code).toBe('HTTP 413');
      expect(stored.blob.size).toBe(0);
      const [entry] = await store.listOutbox('user-a');
      expect(entry.state).toBe('rejected');
      expect(entry.lastError?.code).toBe('upload_failed');
      expect(entry.lastError?.message).toBe('HTTP 413');
      // The optimistic edit is gone from the copy.
      expect((await store.listRows('categories'))[0].row['icon']).toBe('x');
      expect(await store.takeBatch('user-a', 10, 6)).toEqual([]);
    });

    it('does not stop the other files', async () => {
      behaviour = (path) => (path === 'f/bad' ? failure(415, 'invalid_mime_type') : ok());
      await queue.enqueue({ bucket: 'b', path: 'f/bad', file: file(10) });
      await new Promise<void>((resolve) => setTimeout(resolve, 5));
      await queue.enqueue({ bucket: 'b', path: 'f/good', file: file(10) });

      await flush();

      expect((await store.listUploads('user-a')).map((upload) => `${upload.path}:${upload.state}`)).toEqual(['f/bad:failed']);
    });

    it('can be dismissed once read', async () => {
      behaviour = () => failure(403, 'unauthorized');
      const kept = await queue.enqueue({ bucket: 'b', path: 'f/x', file: file(10) });
      await flush();

      expect(await queue.dismiss(kept.ok ? kept.upload.id : '')).toBeTrue();
      expect(await store.listUploads('user-a')).toEqual([]);
    });
  });

  describe('abandoning a file', () => {
    beforeEach(seed);

    it('drops it and refuses the changes that named it', async () => {
      const kept = await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });
      const upload = kept.ok ? kept.upload : null!;
      await editNaming(upload);

      expect(await queue.cancel(upload.id)).toBeTrue();

      expect(await store.listUploads('user-a')).toEqual([]);
      const [entry] = await store.listOutbox('user-a');
      expect(entry.state).toBe('rejected');
      expect(entry.lastError?.code).toBe('upload_cancelled');
    });
  });

  describe('resuming', () => {
    beforeEach(seed);

    it('keeps the TUS location and resumes from it after an interruption', async () => {
      behaviour = (_path, options) => {
        options.onUploadUrl?.('http://api.test/storage/v1/upload/resumable/abc');
        options.onProgress?.(4, 10);
        return Promise.resolve({ data: null, error: new StorageError('offline', 0, OFFLINE_UPLOAD_CODE) });
      };
      await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });

      expect(await flush()).toBeFalse();
      const [stored] = await store.listUploads('user-a');
      expect(stored.uploadUrl).toBe('http://api.test/storage/v1/upload/resumable/abc');
      expect(stored.sent).toBe(4);

      behaviour = () => ok();
      expect(await flush()).toBeTrue();

      expect(calls.map((call) => call.uploadUrl)).toEqual([undefined, 'http://api.test/storage/v1/upload/resumable/abc']);
      expect(await store.listUploads('user-a')).toEqual([]);
    });

    it('puts back to pending what a closed tab left sending', async () => {
      const kept = await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });
      await store.patchUpload('user-a', kept.ok ? kept.upload.id : '', { state: 'sending' });

      await flush();

      expect(calls.length).toBe(1);
      expect(await store.listUploads('user-a')).toEqual([]);
    });

    it('takes an object that an earlier attempt already finished (the answer was lost) for done', async () => {
      await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });
      behaviour = () => failure(500);
      await flush();
      behaviour = () => failure(409, 'duplicate');
      info = () => Promise.resolve({ data: { metadata: { size: 10 } }, error: null });

      expect(await flush()).toBeTrue();
      expect(await store.listUploads('user-a')).toEqual([]);
    });

    it('does not take a duplicate for done when the size differs', async () => {
      await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });
      behaviour = () => failure(500);
      await flush();
      behaviour = () => failure(409, 'duplicate');
      info = () => Promise.resolve({ data: { metadata: { size: 99 } }, error: null });

      await flush();

      expect((await store.listUploads('user-a'))[0].state).toBe('pending');
    });
  });

  describe('sign-out and account switch', () => {
    beforeEach(seed);

    it('keeps the queue through an involuntary sign-out, bound to its user, and clears it with the outbox', async () => {
      await queue.enqueue({ bucket: 'b', path: 'f/doc.txt', file: file(10) });

      await cache.onSignedOut();
      expect((await store.listUploads('user-a')).length).toBe(1);
      expect(await store.listUploads('user-b')).toEqual([]);

      await store.clearOutbox('user-a');
      expect(await store.listUploads('user-a')).toEqual([]);
    });

    it('forgets the files of other users that never came back', async () => {
      await store.addUpload({ id: 'old', userId: 'user-z', bucket: 'b', path: 'p', name: 'p', size: 1, type: '', blob: new Blob(['a']), createdAt: 1, state: 'pending', sent: 0, uploadUrl: null, attempts: 0, lastError: null });

      await store.purgeForeignOutbox('user-a', 10);

      expect(await store.listUploads('user-z')).toEqual([]);
    });
  });
});
