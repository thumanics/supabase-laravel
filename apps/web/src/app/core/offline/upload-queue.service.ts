import { Injectable, Injector, computed, effect, inject, signal, untracked } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { AuthClient } from '../auth-client';
import { OFFLINE_UPLOAD_CODE, StorageClient, StorageError } from '../storage-client';
import { ConnectivityService } from './connectivity.service';
import { CopyOwner, OfflineCache } from './offline-cache.service';
import { OFFLINE_FILES_CONFIG } from './offline-files.config';
import { OfflineStore } from './offline-store';
import { OutboxError } from './outbox-model';
import { StorageBudgetService, isQuotaError } from './storage-budget.service';
import { formatBytes, freeQuotaBytes } from './storage-quota';
import { QueuedUpload, UPLOAD_CANCELLED_CODE, describeUploadError, isFinalUploadStatus } from './upload-model';

/** Why a file could not be kept on the device. */
export type EnqueueFailure = 'too_large' | 'queue_full' | 'no_room' | 'no_session' | 'write';

export type EnqueueResult = { ok: true; upload: QueuedUpload } | { ok: false; code: EnqueueFailure; message: string };

/** What `upload()` did with a file: sent it, kept it for later, or failed with a reason. */
export interface UploadOutcome {
  queued: boolean;
  error: StorageError | null;
}

export interface UploadOptions {
  cacheControl?: string;
  signal?: AbortSignal;
  onProgress?: (uploaded: number, total: number) => void;
  /** Use the resumable (TUS) upload online as well. */
  resumable?: boolean;
}

const FALLBACKS: Record<string, string> = {
  'files.error.too_large': 'This file ({{size}}) is larger than the {{max}} that can wait for the network. It was not kept.',
  'files.error.queue_full': 'Too many files are waiting for the network ({{queued}} of {{max}}). Reconnect so that they can be sent. This file was not kept.',
  'files.error.no_room': 'This device has no room left to keep the file. It was not kept.',
  'files.error.no_session': 'Sign in to keep a file for later. It was not kept.',
  'files.error.write': 'The file could not be written on this device. It was not kept.',
  'files.cancelled': 'The file was abandoned and was not sent.'
};

/**
 * The files chosen without a network (design, section 8.1, option B).
 *
 * `upload()` is what a form calls instead of `StorageFileApi.upload`: online it uploads as before; without a
 * network (or when the upload fails because the server cannot be reached) the bytes are written in IndexedDB
 * (`uploads`, with a size cap per file and in total, and a check of the room the browser has left) and the
 * form goes on with the object name it chose. `flush()` is run by `PushService` before it sends the outbox:
 * every file goes through the resumable (TUS) upload, oldest first, resuming where the server stopped; a change
 * that refers to a file waits for it (`OutboxEntry.dependsOn`, see `OfflineStore.takeBatch`).
 *
 * What the server says decides: a file it refuses (size, type, policy) is `failed` with the server's reason and
 * the changes that referred to it are refused with that reason; a network failure, a busy server or an expired
 * session leave the file queued. The server stays the judge of every upload (bucket limits, mime rules, RLS).
 * Everything is bound to the signed-in user, captured before anything is written or sent. Nothing logs a file.
 */
@Injectable({ providedIn: 'root' })
export class UploadQueueService {
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly connectivity = inject(ConnectivityService);
  private readonly budget = inject(StorageBudgetService);
  private readonly storage = inject(StorageClient);
  private readonly auth = inject(AuthClient);
  private readonly config = inject(OFFLINE_FILES_CONFIG);
  private readonly injector = inject(Injector);

  /** The files of the signed-in user, in order of choice. */
  readonly uploads = signal<QueuedUpload[]>([]);
  /** Bytes confirmed by the server while an upload runs (live, between two writes of the store). */
  readonly progress = signal<Record<string, number>>({});
  /** Waiting for the network (`pending` or `sending`). */
  readonly pending = computed(() => this.uploads().filter((upload) => upload.state !== 'failed'));
  /** Refused by the server: kept as a message. */
  readonly failed = computed(() => this.uploads().filter((upload) => upload.state === 'failed'));
  readonly bytes = computed(() => this.pending().reduce((sum, upload) => sum + upload.size, 0));

  private readonly running = new Map<string, AbortController>();

  constructor() {
    effect(() => {
      this.auth.user();
      this.cache.revision();
      untracked(() => void this.refresh());
    });
  }

  async refresh(): Promise<void> {
    const userId = this.cache.currentUserId();
    this.uploads.set(userId === null ? [] : await this.store.listUploads(userId).catch(() => []));
  }

  /** The file queued under this object, if any (a form shows it as already chosen). */
  find(bucket: string, path: string): QueuedUpload | undefined {
    return this.uploads().find((upload) => upload.bucket === bucket && upload.path === path && upload.state !== 'failed');
  }

  /** Bytes sent so far, for a progress bar. */
  sentOf(upload: QueuedUpload): number {
    return Math.min(upload.size, this.progress()[upload.id] ?? upload.sent);
  }

  // ---------------------------------------------------------------------
  // Choosing a file
  // ---------------------------------------------------------------------

  /** Uploads the file, or keeps it for later when the server cannot be reached. */
  async upload(bucket: string, path: string, file: File | Blob, options: UploadOptions = {}): Promise<UploadOutcome> {
    const api = this.storage.from(bucket);
    if (!this.connectivity.offline()) {
      const run = options.resumable
        ? await api.uploadResumable(path, file, { cacheControl: options.cacheControl, signal: options.signal, onProgress: options.onProgress })
        : await api.upload(path, file, { cacheControl: options.cacheControl, signal: options.signal });
      // Anything but "the server could not be reached" is the server's own answer: it is final.
      if (run.error === null || run.error.error !== OFFLINE_UPLOAD_CODE) {
        return { queued: false, error: run.error };
      }
    }
    if (options.signal?.aborted) {
      return { queued: false, error: new StorageError('The upload was aborted', 0, 'aborted') };
    }
    const kept = await this.enqueue({ bucket, path, file, cacheControl: options.cacheControl });
    return kept.ok ? { queued: true, error: null } : { queued: false, error: new StorageError(kept.message, 0, `offline_upload_${kept.code}`) };
  }

  /**
   * Keeps a file on the device until it can be sent. Refused, with a message that says nothing was kept, when it is
   * larger than the cap of one file, when the queue would go over its total, or when the browser has no room left.
   */
  async enqueue(args: { bucket: string; path: string; file: File | Blob; name?: string; cacheControl?: string }): Promise<EnqueueResult> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return this.refuse('no_session');
    }
    const size = args.file.size;
    if (size > this.config.maxFileBytes) {
      return this.refuse('too_large', { size: formatBytes(size), max: formatBytes(this.config.maxFileBytes) });
    }
    const stats = await this.store.uploadStats(owner.userId).catch(() => ({ count: 0, bytes: 0 }));
    if (stats.bytes + size > this.config.maxQueueBytes) {
      return this.refuse('queue_full', { queued: formatBytes(stats.bytes), max: formatBytes(this.config.maxQueueBytes) });
    }
    const free = await freeQuotaBytes();
    if (this.budget.full() || (free !== null && free - size < this.config.minFreeBytes)) {
      return this.refuse('no_room');
    }
    const name = args.name ?? ('name' in args.file && typeof args.file.name === 'string' ? args.file.name : args.path.split('/').pop() ?? 'file');
    const upload: QueuedUpload = {
      id: crypto.randomUUID(),
      userId: owner.userId,
      bucket: args.bucket,
      path: args.path,
      name: name.slice(0, 255),
      size,
      type: args.file.type,
      blob: args.file,
      createdAt: this.cache.timestamp(),
      state: 'pending',
      sent: 0,
      uploadUrl: null,
      attempts: 0,
      ...(args.cacheControl === undefined ? {} : { cacheControl: args.cacheControl }),
      lastError: null
    };
    let kept = false;
    try {
      kept = await this.cache.commit(owner, async () => {
        await this.store.addUpload(upload);
      });
    } catch (error) {
      if (isQuotaError(error)) {
        void this.budget.onQuotaExceeded();
        return this.refuse('no_room');
      }
    }
    await this.refresh();
    return kept ? { ok: true, upload } : this.refuse('write');
  }

  private refuse(code: EnqueueFailure, params?: Record<string, unknown>): EnqueueResult {
    return { ok: false, code, message: this.text(`files.error.${code}`, params) };
  }

  // ---------------------------------------------------------------------
  // What the person does with a queued file
  // ---------------------------------------------------------------------

  /** Abandons a file that was not sent: the changes that referred to it are refused (and rolled back). */
  async cancel(id: string): Promise<boolean> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return false;
    }
    this.running.get(id)?.abort();
    let done = false;
    const kept = await this.cache.commit(owner, async () => {
      done = await this.store.refuseUpload(owner.userId, id, this.error(UPLOAD_CANCELLED_CODE, this.text('files.cancelled')), 'remove', this.cache.timestamp());
    });
    await this.refresh();
    return kept && done;
  }

  /** Forgets a refused file once its message was read. */
  async dismiss(id: string): Promise<boolean> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return false;
    }
    let done = false;
    const kept = await this.cache.commit(owner, async () => {
      done = await this.store.dismissUpload(owner.userId, id);
    });
    await this.refresh();
    return kept && done;
  }

  /** The bytes of a queued file, to show it before it is sent. */
  async blobOf(bucket: string, path: string): Promise<Blob | null> {
    const userId = this.cache.currentUserId();
    if (userId === null) {
      return null;
    }
    const upload = (await this.store.listUploads(userId).catch(() => [])).find((candidate) => candidate.bucket === bucket && candidate.path === path && candidate.state !== 'failed');
    return upload?.blob ?? null;
  }

  // ---------------------------------------------------------------------
  // Sending (run by PushService, under its lock)
  // ---------------------------------------------------------------------

  /**
   * Sends the queued files of the owner, oldest first, through the resumable upload. Resolves true when none
   * is left waiting (the changes that referred to them are released), false when a network failure stopped it.
   * An upload the server refuses is `failed` and does not stop the others.
   */
  async flush(owner: CopyOwner, canGo: () => boolean = () => true): Promise<boolean> {
    const { userId } = owner;
    // We hold the lock: whatever is `sending` belongs to a request nobody waits for.
    await this.store.resetUploading(userId).catch(() => undefined);
    let clear = true;
    for (const queued of await this.store.listUploads(userId).catch(() => [])) {
      if (queued.state !== 'pending') {
        continue;
      }
      if (!canGo() || this.cache.captureOwner()?.userId !== userId) {
        return false;
      }
      if (!(await this.send(owner, queued))) {
        clear = false;
        break;
      }
    }
    await this.refresh();
    return clear;
  }

  /** One file. False when the network (or a busy server) stopped it and it is still queued. */
  private async send(owner: CopyOwner, queued: QueuedUpload): Promise<boolean> {
    const { userId } = owner;
    const controller = new AbortController();
    this.running.set(queued.id, controller);
    await this.write(owner, queued.id, { state: 'sending', attempts: queued.attempts + 1 });
    await this.refresh();
    try {
      const { error } = await this.storage.from(queued.bucket).uploadResumable(queued.path, queued.blob, {
        contentType: queued.type || undefined,
        cacheControl: queued.cacheControl,
        uploadUrl: queued.uploadUrl ?? undefined,
        signal: controller.signal,
        onUploadUrl: (uploadUrl) => void this.write(owner, queued.id, { uploadUrl }),
        onProgress: (sent) => {
          this.progress.update((all) => ({ ...all, [queued.id]: sent }));
          void this.write(owner, queued.id, { sent });
        }
      });
      if (error === null || (await this.alreadyThere(queued, error))) {
        await this.cache.commit(owner, async () => {
          await this.store.finishUpload(userId, queued.id);
        });
        return true;
      }
      if (error.error === 'aborted') {
        // The person abandoned it while it was going: it is already gone from the store.
        return true;
      }
      if (isFinalUploadStatus(error.statusCode)) {
        // The server will never take this file: it says why, and the changes that referred to it are refused.
        await this.cache.commit(owner, async () => {
          await this.store.refuseUpload(userId, queued.id, describeUploadError(error.statusCode, error.message), 'failed', this.cache.timestamp());
        });
        return true;
      }
      // The network, a busy server, an expired session: still queued, tried again later.
      await this.write(owner, queued.id, { state: 'pending', lastError: describeUploadError(error.statusCode, error.message) });
      return false;
    } finally {
      this.running.delete(queued.id);
      this.progress.update(({ [queued.id]: _done, ...rest }) => rest);
      await this.refresh();
    }
  }

  /**
   * A new upload of an object that an earlier attempt already finished (its last answer was lost): the server says
   * "already exists". When it is there with the size of the file, it is this file: done.
   */
  private async alreadyThere(queued: QueuedUpload, error: StorageError): Promise<boolean> {
    if (error.statusCode !== 409 || error.error !== 'duplicate' || (queued.attempts < 1 && queued.uploadUrl === null)) {
      return false;
    }
    const info = await this.storage.from(queued.bucket).info(queued.path);
    return info.error === null && info.data?.metadata?.size === queued.size;
  }

  private async write(owner: CopyOwner, id: string, patch: Parameters<OfflineStore['patchUpload']>[2]): Promise<void> {
    await this.cache.commit(owner, async () => {
      await this.store.patchUpload(owner.userId, id, patch);
    });
  }

  private error(code: string, message: string): OutboxError {
    return { code, message, details: null };
  }

  private text(key: string, params?: Record<string, unknown>): string {
    try {
      const translated = this.injector.get(TranslateService).instant(key, params);
      if (translated !== key) {
        return translated;
      }
    } catch {
      // No translation service (a spec): the fallback below.
    }
    return (FALLBACKS[key] ?? key).replace(/\{\{(\w+)\}\}/g, (_, name: string) => String(params?.[name] ?? ''));
  }
}
