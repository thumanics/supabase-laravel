import { Injectable, Injector, computed, effect, inject, signal, untracked } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { AuthClient } from '../auth-client';
import { StorageClient, StorageError } from '../storage-client';
import { ConnectivityService } from './connectivity.service';
import { CopyOwner, OfflineCache } from './offline-cache.service';
import { OFFLINE_FILES_CONFIG } from './offline-files.config';
import { CachedFile, OfflineStore } from './offline-store';
import { isQuotaError, StorageBudgetService } from './storage-budget.service';
import { formatBytes, freeQuotaBytes } from './storage-quota';

/**
 * `inline`: the bytes may be shown in a tab. Only inert types are: an object
 * URL has the origin of the application, so an HTML, SVG or XML file opened
 * in a tab would run its scripts with the session of the user.
 */
export type FileOpenResult = { ok: true; url: string; fromCache: boolean; name: string; inline: boolean } | { ok: false; message: string };

/** Types a browser shows without running anything (no HTML, SVG, XML). */
const INLINE_TYPES = new Set([
  'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif', 'image/bmp',
  'application/pdf', 'text/plain', 'text/csv',
  'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/webm', 'video/mp4', 'video/webm', 'video/ogg',
]);

/**
 * An object URL that can never run script on the application origin: any
 * type outside INLINE_TYPES is re-typed as a download (octet-stream).
 */
export function safeObjectUrl(blob: Blob): { url: string; inline: boolean } {
  const type = (blob.type || '').split(';')[0].trim().toLowerCase();
  const inline = INLINE_TYPES.has(type);
  const safe = inline ? blob : new Blob([blob], { type: 'application/octet-stream' });
  return { url: URL.createObjectURL(safe), inline };
}
export type FileKeepResult = { ok: true } | { ok: false; message: string };

const FALLBACKS: Record<string, string> = {
  'files.error.not_plain': 'Only a file of the storage can be kept offline.',
  'files.error.offline_needed': 'Reconnect to keep this file available offline.',
  'files.error.not_available': 'This file is not available offline and the server cannot be reached.',
  'files.error.cache_too_large': 'This file ({{size}}) is larger than the {{max}} kept offline.',
  'files.error.no_room': 'This device has no room left to keep the file. It was not kept.',
  'files.error.no_session': 'Sign in to keep a file available offline.'
};

/**
 * A reference to an object of the storage is its bucket and its name. A signed URL (`?token=…`, an
 * absolute URL, a fragment, a route of the API) is NEVER one: it expires and carries a secret, so nothing is
 * keyed, stored or served by it.
 */
export function isPlainObjectRef(bucket: string, path: string): boolean {
  const plain = (value: string): boolean => value !== '' && !/[?#\\]|:\/\/|token=|^\/|\.\.\/|\/\.\.|%3f|%23/i.test(value);
  return plain(bucket) && !bucket.includes('/') && plain(path);
}

/**
 * The files the person asked to keep "available offline" (design, section 8.1, option C): the bytes of an object
 * the person opened, kept in IndexedDB (`files`) under (bucket, name) with the `version` the server gave it,
 * served from there when the network is not there, read again when the version changes, and given up least
 * recently used first once they take more than the cap (`OfflineFilesConfig.cacheBytes`, 200 MB by default).
 *
 * The bytes always come through the authenticated route of the API and the version from `object/info`: a file the
 * account can no longer read (403 / 404) leaves the device. The files are the copy's: cleared with it at sign-out
 * and when another account takes the device over, and never served to somebody else.
 */
@Injectable({ providedIn: 'root' })
export class OfflineFilesService {
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly connectivity = inject(ConnectivityService);
  private readonly storage = inject(StorageClient);
  private readonly budget = inject(StorageBudgetService);
  private readonly auth = inject(AuthClient);
  private readonly config = inject(OFFLINE_FILES_CONFIG);
  private readonly injector = inject(Injector);

  /** The files of the signed-in user kept for reading offline, the least recently used first. */
  readonly files = signal<CachedFile[]>([]);
  readonly bytes = computed(() => this.files().reduce((sum, file) => sum + file.size, 0));
  private readonly keys = computed(() => new Set(this.files().map((file) => keyOf(file.bucket, file.path))));
  private wasOnline = true;
  private readonly busy = new Map<string, Promise<unknown>>();

  constructor() {
    effect(() => {
      this.auth.user();
      this.cache.revision();
      untracked(() => void this.refresh());
    });
    // The server came back: what changed meanwhile is read again, what the account lost leaves the device.
    effect(() => {
      const online = this.connectivity.online();
      untracked(() => {
        if (online && !this.wasOnline) {
          void this.refreshAll();
        }
        this.wasOnline = online;
      });
    });
  }

  async refresh(): Promise<void> {
    const userId = this.cache.currentUserId();
    this.files.set(userId === null ? [] : await this.store.listFiles(userId).catch(() => []));
  }

  /** Whether the object is kept for offline reading (the toggle of a form). */
  isAvailable(bucket: string, path: string): boolean {
    return this.keys().has(keyOf(bucket, path));
  }

  // ---------------------------------------------------------------------
  // Keeping, opening, removing
  // ---------------------------------------------------------------------

  /** Reads the object (authenticated) and keeps it. Refused: not a plain object, offline, too large, no room. */
  async keep(bucket: string, path: string, name?: string): Promise<FileKeepResult> {
    if (!isPlainObjectRef(bucket, path)) {
      return this.no('files.error.not_plain');
    }
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return this.no('files.error.no_session');
    }
    if (this.connectivity.offline()) {
      return this.no('files.error.offline_needed');
    }
    return this.once(keyOf(bucket, path), async () => {
      const fetched = await this.fetch(bucket, path);
      if (!fetched.ok) {
        return fetched;
      }
      if (fetched.size > this.config.cacheBytes) {
        return this.no('files.error.cache_too_large', { size: formatBytes(fetched.size), max: formatBytes(this.config.cacheBytes) });
      }
      const free = await freeQuotaBytes();
      if (this.budget.full() || (free !== null && free - fetched.size < this.config.minFreeBytes)) {
        return this.no('files.error.no_room');
      }
      return this.write(owner, { bucket, path, name: name ?? fetched.name, version: fetched.version, blob: fetched.blob, size: fetched.size, type: fetched.type });
    });
  }

  /** The object as an object URL (to open or show): from the device when offline or when it is current. */
  async open(bucket: string, path: string): Promise<FileOpenResult> {
    if (!isPlainObjectRef(bucket, path)) {
      return this.no('files.error.not_plain');
    }
    const userId = this.cache.currentUserId();
    const kept = userId === null ? undefined : await this.mine(userId, bucket, path);
    if (this.connectivity.offline()) {
      return kept === undefined ? this.no('files.error.not_available') : this.serve(kept, true);
    }
    const owner = this.cache.captureOwner();
    if (kept === undefined || owner === null) {
      // Not kept: read through the authenticated route, shown, not stored.
      const { data, error } = await this.storage.from(bucket).download(path);
      return error !== null || data === null ? { ok: false, message: error?.message ?? this.text('files.error.not_available') } : { ok: true, ...safeObjectUrl(data), fromCache: false, name: path.split('/').pop() ?? path };
    }
    // Kept: current when the server still says the same version. A network failure serves what is here.
    const checked = await this.once(keyOf(bucket, path), () => this.revalidate(owner, kept));
    if (checked === 'gone') {
      return this.no('files.error.not_available');
    }
    const fresh = (await this.mine(owner.userId, bucket, path)) ?? kept;
    await this.cache.commit(owner, async () => {
      await this.store.touchFile(bucket, path, this.cache.timestamp());
    });
    await this.refresh();
    return this.serve(fresh, checked === 'offline');
  }

  /** Releases an object URL given by `open`. */
  release(url: string): void {
    URL.revokeObjectURL(url);
  }

  /** The person removes the file from the device (the object itself is not touched). */
  async remove(bucket: string, path: string): Promise<void> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return;
    }
    await this.cache.commit(owner, async () => {
      await this.store.removeFile(bucket, path);
    });
    await this.refresh();
  }

  /** Every file kept is checked against the server's version (after a reconnection, or on demand). */
  async refreshAll(): Promise<void> {
    const owner = this.cache.captureOwner();
    if (owner === null || this.connectivity.offline()) {
      return;
    }
    for (const file of await this.store.listFiles(owner.userId).catch(() => [])) {
      if (this.connectivity.offline() || this.cache.captureOwner()?.userId !== owner.userId) {
        break;
      }
      await this.once(keyOf(file.bucket, file.path), () => this.revalidate(owner, file));
    }
    await this.refresh();
  }

  // ---------------------------------------------------------------------

  /**
   * Compares the version kept with the server's: the same, it is current; another, the bytes are read again;
   * the object is gone or forbidden, it leaves the device; the server cannot be reached, what is here stays.
   */
  private async revalidate(owner: CopyOwner, kept: CachedFile): Promise<'current' | 'updated' | 'gone' | 'offline'> {
    const info = await this.storage.from(kept.bucket).info(kept.path);
    if (info.error !== null) {
      if (info.error.statusCode === 403 || info.error.statusCode === 404) {
        await this.cache.commit(owner, async () => {
          await this.store.removeFile(kept.bucket, kept.path);
        });
        await this.refresh();
        return 'gone';
      }
      return 'offline';
    }
    if (info.data?.version === kept.version) {
      return 'current';
    }
    const fetched = await this.fetch(kept.bucket, kept.path);
    if (!fetched.ok) {
      return 'offline';
    }
    await this.write(owner, { bucket: kept.bucket, path: kept.path, name: kept.name, version: fetched.version, blob: fetched.blob, size: fetched.size, type: fetched.type });
    return 'updated';
  }

  /** The version first, then the bytes: a change in between only makes the next check read the file once more. */
  private async fetch(bucket: string, path: string): Promise<{ ok: true; version: string; blob: Blob; size: number; type: string; name: string } | { ok: false; message: string }> {
    const api = this.storage.from(bucket);
    const info = await api.info(path);
    if (info.error !== null || info.data === null) {
      return { ok: false, message: info.error?.message ?? this.text('files.error.not_available') };
    }
    const { data, error } = await api.download(path);
    if (error !== null || data === null) {
      return { ok: false, message: (error as StorageError | null)?.message ?? this.text('files.error.not_available') };
    }
    return {
      ok: true,
      version: info.data.version,
      blob: data,
      size: data.size,
      type: info.data.metadata?.mimetype ?? data.type,
      name: path.split('/').pop() ?? path
    };
  }

  private async write(
    owner: CopyOwner,
    file: { bucket: string; path: string; name: string; version: string; blob: Blob; size: number; type: string }
  ): Promise<FileKeepResult> {
    const now = this.cache.timestamp();
    let kept = false;
    try {
      kept = await this.cache.commit(owner, async () => {
        await this.store.putFile({ ...file, userId: owner.userId, savedAt: now, usedAt: now });
        await this.evict(owner.userId, keyOf(file.bucket, file.path));
      });
    } catch (error) {
      if (isQuotaError(error)) {
        void this.budget.onQuotaExceeded();
        return this.no('files.error.no_room');
      }
    }
    await this.refresh();
    return kept ? { ok: true } : this.no('files.error.no_room');
  }

  /** Over the cap, the least recently used goes first (never the file just written). */
  private async evict(userId: string, keep: string): Promise<void> {
    const files = await this.store.listFiles(userId);
    let total = files.reduce((sum, file) => sum + file.size, 0);
    for (const file of files) {
      if (total <= this.config.cacheBytes) {
        break;
      }
      if (keyOf(file.bucket, file.path) !== keep) {
        await this.store.removeFile(file.bucket, file.path);
        total -= file.size;
      }
    }
  }

  private async mine(userId: string, bucket: string, path: string): Promise<CachedFile | undefined> {
    const file = await this.store.getFile(bucket, path).catch(() => undefined);
    return file !== undefined && file.userId === userId ? file : undefined;
  }

  private serve(file: CachedFile, fromCache: boolean): FileOpenResult {
    return { ok: true, ...safeObjectUrl(file.blob), fromCache, name: file.name };
  }

  /** One job at a time for an object: a double click does not read the file twice. */
  private once<T>(key: string, job: () => Promise<T>): Promise<T> {
    const running = this.busy.get(key) as Promise<T> | undefined;
    if (running !== undefined) {
      return running;
    }
    const next = job().finally(() => this.busy.delete(key));
    this.busy.set(key, next);
    return next;
  }

  private no(key: string, params?: Record<string, unknown>): { ok: false; message: string } {
    return { ok: false, message: this.text(key, params) };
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

function keyOf(bucket: string, path: string): string {
  return `${bucket}\u0000${path}`;
}
