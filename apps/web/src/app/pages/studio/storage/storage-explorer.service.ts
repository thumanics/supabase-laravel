import { Injectable, inject } from '@angular/core';
import {
  Bucket,
  BucketOptions,
  FileObject,
  SearchOptions,
  StorageClient,
  StorageError,
  StoragePolicy,
  StoragePolicyCatalog,
  StorageResult,
  TransformOptions
} from 'src/app/core/storage-client';

/**
 * Object name Supabase Studio uploads to materialise an empty folder
 * (storage objects are flat, a "folder" is only a prefix):
 * https://github.com/supabase/supabase/blob/master/apps/studio/components/to-be-cleaned/Storage/Storage.constants.ts
 */
export const EMPTY_FOLDER_PLACEHOLDER = '.emptyFolderPlaceholder';

/** Size from which the TUS resumable upload replaces the multipart one. */
export const RESUMABLE_FROM = 6 * 1024 * 1024;

/** Names per `DELETE /object/{bucket}` call (DeleteObjectsRequest: max 1000). */
export const REMOVE_BATCH = 1000;

/** `bucket_id = 'x'`, `bucket_id = ANY (ARRAY['x', …])`, `'x' = bucket_id`. */
const OBJECT_BUCKET_LITERAL =
  /\bbucket_id\b\s*(?:=|<>|!=|!?~~\*?|in\b|=\s*any\b)\s*\(*\s*(?:array\s*\[\s*)?'|'\s*(?:::\w+\s*)?(?:=|<>|!=)\s*(?:\w+\.)?bucket_id\b/i;

/** Same on `storage_buckets`, where the bucket is the row (`id` / `name`). */
const BUCKET_ROW_LITERAL =
  /\b(?:id|name)\b\s*(?:=|<>|!=|!?~~\*?|in\b|=\s*any\b)\s*\(*\s*(?:array\s*\[\s*)?'|'\s*(?:::\w+\s*)?(?:=|<>|!=)\s*(?:\w+\.)?(?:id|name)\b/i;

/** Entries per `list()` page (server maximum: 1000). */
export const PAGE_SIZE = 200;

export type ExplorerSortColumn = 'name' | 'created_at' | 'updated_at';

export interface ExplorerListOptions {
  search?: string;
  sortBy?: { column: ExplorerSortColumn; order: 'asc' | 'desc' };
  limit?: number;
  offset?: number;
}

/** One row of the explorer: a sub-folder (prefix) or an object. */
export interface ExplorerEntry {
  /** Base name, relative to the current prefix. */
  name: string;
  /** Full object name (prefix + name), or the folder prefix. */
  path: string;
  isFolder: boolean;
  size: number | null;
  mimeType: string | null;
  updatedAt: string | null;
  createdAt: string | null;
  owner: string | null;
  isImage: boolean;
}

export interface ExplorerCrumb {
  label: string;
  prefix: string;
}

export interface UploadOptions {
  upsert?: boolean;
  onProgress?: (uploaded: number, total: number) => void;
  signal?: AbortSignal;
}

/**
 * Navigation and object operations of the Studio file explorer, entirely on
 * top of `StorageClient` (`/storage/v1`): prefixes as folders, breadcrumbs,
 * signed URLs for previews and downloads, uploads, folder creation, moves,
 * copies and deletions. Mirrors the Storage explorer of the Supabase Studio
 * (https://supabase.com/docs/guides/storage).
 */
@Injectable({ providedIn: 'root' })
export class StorageExplorerService {
  private readonly storage = inject(StorageClient);

  // ------------------------------------------------------------------ paths

  /**
   * `/a//b/` → `a/b`; the root is the empty string. Segments are kept as
   * they are: a leading or trailing space is part of an object name (user
   * input is trimmed by the name dialog, not here).
   */
  normalizePrefix(prefix: string | null | undefined): string {
    return (prefix ?? '')
      .split('/')
      .filter((segment) => segment !== '')
      .join('/');
  }

  joinPath(prefix: string, name: string): string {
    const base = this.normalizePrefix(prefix);
    const leaf = this.normalizePrefix(name);

    return base === '' ? leaf : leaf === '' ? base : `${base}/${leaf}`;
  }

  parentPrefix(prefix: string): string {
    const segments = this.normalizePrefix(prefix).split('/').filter(Boolean);
    segments.pop();

    return segments.join('/');
  }

  baseName(path: string): string {
    const segments = this.normalizePrefix(path).split('/').filter(Boolean);

    return segments[segments.length - 1] ?? '';
  }

  /** Root crumb (empty prefix) followed by one crumb per segment. */
  breadcrumbs(prefix: string): ExplorerCrumb[] {
    const crumbs: ExplorerCrumb[] = [{ label: '', prefix: '' }];
    let current = '';

    for (const segment of this.normalizePrefix(prefix).split('/').filter(Boolean)) {
      current = current === '' ? segment : `${current}/${segment}`;
      crumbs.push({ label: segment, prefix: current });
    }

    return crumbs;
  }

  /** A name usable as a folder or object segment (no slash, no `..`). */
  isValidSegment(name: string): boolean {
    const trimmed = name.trim();

    return (
      trimmed !== '' &&
      trimmed !== '.' &&
      trimmed !== '..' &&
      !trimmed.includes('/') &&
      !trimmed.includes('\\') &&
      !Array.from(trimmed).some((char) => char.charCodeAt(0) < 0x20)
    );
  }

  // ---------------------------------------------------------------- buckets

  listBuckets(): Promise<StorageResult<Bucket[]>> {
    return this.storage.listBuckets();
  }

  createBucket(id: string, options: BucketOptions): Promise<StorageResult<{ name: string }>> {
    return this.storage.createBucket(id, options);
  }

  updateBucket(id: string, options: BucketOptions): Promise<StorageResult<{ message: string }>> {
    return this.storage.updateBucket(id, options);
  }

  emptyBucket(id: string): Promise<StorageResult<{ message: string }>> {
    return this.storage.emptyBucket(id);
  }

  deleteBucket(id: string): Promise<StorageResult<{ message: string }>> {
    return this.storage.deleteBucket(id);
  }

  // ---------------------------------------------------------------- objects

  /** One folder level, placeholders hidden, folders first. */
  async list(bucket: string, prefix: string, options: ExplorerListOptions = {}): Promise<StorageResult<ExplorerEntry[]>> {
    const base = this.normalizePrefix(prefix);
    const search: SearchOptions = {
      limit: options.limit ?? PAGE_SIZE,
      offset: options.offset ?? 0,
      sortBy: options.sortBy ?? { column: 'name', order: 'asc' },
      search: options.search?.trim() || undefined
    };
    const { data, error } = await this.storage.from(bucket).list(base, search);

    if (error || !data) {
      return { data: null, error };
    }

    return {
      data: data
        .filter((row) => row.name !== EMPTY_FOLDER_PLACEHOLDER)
        .map((row) => this.toEntry(row, base)),
      error: null
    };
  }

  /** Every object name under `prefix`, placeholders included (deep). */
  async listRecursive(bucket: string, prefix: string): Promise<StorageResult<string[]>> {
    const names: string[] = [];
    const pending = [this.normalizePrefix(prefix)];

    while (pending.length > 0) {
      const current = pending.shift() as string;
      let offset = 0;

      for (;;) {
        const { data, error } = await this.storage.from(bucket).list(current, { limit: 1000, offset, sortBy: { column: 'name', order: 'asc' } });

        if (error || !data) {
          return { data: null, error };
        }

        for (const row of data) {
          const path = this.joinPath(current, row.name);

          if (row.id === null) {
            pending.push(path);
          } else {
            names.push(path);
          }
        }

        if (data.length < 1000) {
          break;
        }

        offset += 1000;
      }
    }

    return { data: names, error: null };
  }

  /** Multipart below RESUMABLE_FROM, TUS resumable upload above. */
  upload(bucket: string, path: string, file: File, options: UploadOptions = {}): Promise<StorageResult<{ path: string }>> {
    const api = this.storage.from(bucket);
    const name = this.normalizePrefix(path);

    if (file.size >= RESUMABLE_FROM) {
      return api.uploadResumable(name, file, {
        upsert: options.upsert,
        onProgress: options.onProgress,
        signal: options.signal
      });
    }

    return api.upload(name, file, { upsert: options.upsert, signal: options.signal });
  }

  /** Materialises an empty folder with the Studio placeholder object. */
  createFolder(bucket: string, prefix: string, name: string): Promise<StorageResult<{ path: string }>> {
    const path = this.joinPath(this.joinPath(prefix, name), EMPTY_FOLDER_PLACEHOLDER);

    return this.storage.from(bucket).upload(path, new Blob([], { type: 'application/octet-stream' }), { contentType: 'application/octet-stream' });
  }

  move(bucket: string, from: string, to: string, destinationBucket?: string): Promise<StorageResult<{ message: string }>> {
    return this.storage.from(bucket).move(this.normalizePrefix(from), this.normalizePrefix(to), { destinationBucket });
  }

  copy(bucket: string, from: string, to: string, destinationBucket?: string): Promise<StorageResult<{ path: string }>> {
    return this.storage.from(bucket).copy(this.normalizePrefix(from), this.normalizePrefix(to), { destinationBucket });
  }

  /** Moves every object of a folder under a new prefix (one call each). */
  async moveFolder(bucket: string, from: string, to: string, destinationBucket?: string): Promise<StorageResult<{ moved: number }>> {
    const source = this.normalizePrefix(from);
    const target = this.normalizePrefix(to);
    const sameBucket = destinationBucket === undefined || destinationBucket === bucket;

    if (sameBucket && (target === source || target.startsWith(`${source}/`))) {
      return {
        data: null,
        error: new StorageError('A folder cannot be moved onto or into itself', 400, 'invalid_destination')
      };
    }

    const { data: names, error } = await this.listRecursive(bucket, source);

    if (error || !names) {
      return { data: null, error };
    }

    let moved = 0;

    for (const name of names) {
      const relative = name.slice(source.length + 1);
      const result = await this.move(bucket, name, this.joinPath(target, relative), destinationBucket);

      if (result.error) {
        // Not transactional: say how far the move went before it failed.
        return {
          data: null,
          error: new StorageError(
            `${result.error.message} — ${moved}/${names.length} objects moved`,
            result.error.statusCode,
            result.error.error
          )
        };
      }

      moved++;
    }

    return { data: { moved }, error: null };
  }

  /** Deletes objects and, for folders, everything under them. */
  async remove(bucket: string, entries: ExplorerEntry[]): Promise<StorageResult<{ deleted: number }>> {
    const names: string[] = [];

    for (const entry of entries) {
      if (!entry.isFolder) {
        names.push(entry.path);
        continue;
      }

      const { data, error } = await this.listRecursive(bucket, entry.path);

      if (error || !data) {
        return { data: null, error };
      }

      names.push(...data);
    }

    if (names.length === 0) {
      return { data: { deleted: 0 }, error: null };
    }

    let deleted = 0;

    for (let start = 0; start < names.length; start += REMOVE_BATCH) {
      const { data, error } = await this.storage.from(bucket).remove(names.slice(start, start + REMOVE_BATCH));

      if (error) {
        return { data: null, error };
      }

      deleted += data?.length ?? 0;
    }

    return { data: { deleted }, error: null };
  }

  // ------------------------------------------------------------------- urls

  /** Time-limited download URL (signed, `Content-Disposition: attachment`). */
  async downloadUrl(bucket: string, path: string, expiresIn = 300): Promise<StorageResult<string>> {
    const { data, error } = await this.storage.from(bucket).createSignedUrl(this.normalizePrefix(path), expiresIn, { download: true });

    return error || !data ? { data: null, error } : { data: data.signedUrl, error: null };
  }

  /** Signed `render/image` URL for an inline preview. */
  async previewUrl(bucket: string, path: string, transform: TransformOptions = { width: 800, resize: 'contain' }, expiresIn = 300): Promise<StorageResult<string>> {
    const { data, error } = await this.storage.from(bucket).createSignedUrl(this.normalizePrefix(path), expiresIn, { transform });

    return error || !data ? { data: null, error } : { data: data.signedUrl, error: null };
  }

  // --------------------------------------------------------------- policies

  listPolicies(): Promise<StorageResult<StoragePolicyCatalog>> {
    return this.storage.listPolicies();
  }

  /**
   * Policies whose expressions name the bucket (`bucket_id = 'avatars'`),
   * the way Supabase Studio filters the storage policies per bucket.
   */
  policiesMentioning(policies: StoragePolicy[], bucketId: string): StoragePolicy[] {
    const needle = `'${bucketId}'`;

    return policies.filter((policy) => (policy.using ?? '').includes(needle) || (policy.with_check ?? '').includes(needle));
  }

  /**
   * A policy whose expressions compare the bucket with no literal: it is
   * generic and governs every bucket (the project's own storage policies
   * are all of that kind).
   */
  appliesToAllBuckets(policy: StoragePolicy): boolean {
    const literal = policy.table === 'storage_buckets' ? BUCKET_ROW_LITERAL : OBJECT_BUCKET_LITERAL;

    return !literal.test(policy.using ?? '') && !literal.test(policy.with_check ?? '');
  }

  /** What governs a bucket: the policies naming it and the generic ones. */
  policiesFor(policies: StoragePolicy[], bucketId: string): StoragePolicy[] {
    const naming = new Set(this.policiesMentioning(policies, bucketId));

    return policies.filter((policy) => naming.has(policy) || this.appliesToAllBuckets(policy));
  }

  // ---------------------------------------------------------------- helpers

  describeError(error: StorageError | null): string {
    return error ? `${error.message} (${error.error})` : '';
  }

  private toEntry(row: FileObject, prefix: string): ExplorerEntry {
    const isFolder = row.id === null;
    const mimeType = row.metadata?.mimetype ?? null;

    return {
      name: row.name,
      path: this.joinPath(prefix, row.name),
      isFolder,
      size: row.metadata?.size ?? null,
      mimeType,
      updatedAt: row.updated_at,
      createdAt: row.created_at,
      owner: row.owner ?? null,
      isImage: !isFolder && /^image\/(?!svg)/.test(mimeType ?? '')
    };
  }
}
