import { ApiError, StorageError } from './errors.js';
import { Transport, attempt, base64Encode, buildQuery, joinUrl } from './http.js';

export type StorageResult<T> = { data: T; error: null } | { data: null; error: StorageError };

export interface Bucket {
  id: string;
  name: string;
  owner: string | null;
  public: boolean;
  allow_member_uploads?: boolean;
  file_size_limit: number | null;
  allowed_mime_types: string[] | null;
  created_at: string;
  updated_at: string;
}

export interface BucketOptions {
  public?: boolean;
  allowMemberUploads?: boolean;
  fileSizeLimit?: number | string | null;
  allowedMimeTypes?: string[] | null;
}

export interface FileObjectMetadata {
  eTag: string;
  size: number;
  mimetype: string;
  cacheControl: string;
  lastModified: string;
  contentLength: number;
  httpStatusCode: number;
}

export interface FileObject {
  name: string;
  id: string | null;
  owner?: string | null;
  updated_at: string | null;
  created_at: string | null;
  last_accessed_at: string | null;
  metadata: FileObjectMetadata | null;
}

export interface FileObjectInfo {
  id: string;
  name: string;
  bucket_id: string;
  owner: string | null;
  version: string;
  metadata: FileObjectMetadata | null;
  user_metadata: Record<string, unknown> | null;
  created_at: string;
  updated_at: string;
  last_accessed_at: string | null;
}

export interface FileOptions {
  /** Seconds, default `3600`. */
  cacheControl?: string;
  contentType?: string;
  /** Overwrite an existing object you own. */
  upsert?: boolean;
  metadata?: Record<string, unknown>;
  signal?: AbortSignal;
}

export interface TransformOptions {
  width?: number;
  height?: number;
  resize?: 'cover' | 'contain' | 'fill';
  quality?: number;
}

export interface SearchOptions {
  limit?: number;
  offset?: number;
  sortBy?: { column?: 'name' | 'created_at' | 'updated_at' | 'last_accessed_at'; order?: 'asc' | 'desc' };
  search?: string;
}

export interface DestinationOptions {
  destinationBucket?: string;
}

export interface UploadResult {
  id: string;
  path: string;
  fullPath: string;
}

export interface SignedUrl {
  error: string | null;
  path: string | null;
  signedUrl: string | null;
}

export interface ResumableUploadOptions extends FileOptions {
  /** Bytes per PATCH request (default 6 MiB). */
  chunkSize?: number;
  onProgress?: (uploaded: number, total: number) => void;
  /** Upload URL of an earlier attempt: the upload resumes where the server stopped. */
  uploadUrl?: string;
  /** Called with the upload URL as soon as the server created the upload; keep it to resume later. */
  onUploadUrl?: (uploadUrl: string) => void;
}

export type FileBody = Blob | ArrayBuffer | ArrayBufferView | string | FormData;

export const DEFAULT_CHUNK_SIZE = 6 * 1024 * 1024;

const TUS = { 'Tus-Resumable': '1.0.0' };

const DEFAULT_SEARCH: Required<Pick<SearchOptions, 'limit' | 'offset'>> & { sortBy: { column: string; order: string } } = {
  limit: 100,
  offset: 0,
  sortBy: { column: 'name', order: 'asc' }
};

/** `supabase.storage`: buckets, and `from(bucket)` for the objects. */
export class StorageClient {
  private readonly url: string;

  constructor(
    url: string,
    private readonly transport: Transport<StorageError>
  ) {
    this.url = url.replace(/\/+$/, '');
  }

  from(bucketId: string): StorageFileApi {
    return new StorageFileApi(this.url, bucketId, this.transport);
  }

  listBuckets(): Promise<StorageResult<Bucket[]>> {
    return attempt(StorageError, () => this.transport.json<Bucket[]>(joinUrl(this.url, 'bucket')));
  }

  getBucket(id: string): Promise<StorageResult<Bucket>> {
    return attempt(StorageError, () => this.transport.json<Bucket>(joinUrl(this.url, `bucket/${encodeURIComponent(id)}`)));
  }

  /** Administrators only. */
  createBucket(id: string, options: BucketOptions = { public: false }): Promise<StorageResult<{ name: string }>> {
    return attempt(StorageError, () => this.transport.json<{ name: string }>(joinUrl(this.url, 'bucket'), { method: 'POST', json: { id, name: id, ...bucketBody(options) } }));
  }

  /** Administrators only. */
  updateBucket(id: string, options: BucketOptions): Promise<StorageResult<{ message: string }>> {
    return attempt(StorageError, () => this.transport.json<{ message: string }>(joinUrl(this.url, `bucket/${encodeURIComponent(id)}`), { method: 'PUT', json: bucketBody(options) }));
  }

  /** Administrators only: deletes every object of the bucket. */
  emptyBucket(id: string): Promise<StorageResult<{ message: string }>> {
    return attempt(StorageError, () => this.transport.json<{ message: string }>(joinUrl(this.url, `bucket/${encodeURIComponent(id)}/empty`), { method: 'POST', json: {} }));
  }

  /** Administrators only: the bucket must be empty. */
  deleteBucket(id: string): Promise<StorageResult<{ message: string }>> {
    return attempt(StorageError, () => this.transport.json<{ message: string }>(joinUrl(this.url, `bucket/${encodeURIComponent(id)}`), { method: 'DELETE' }));
  }
}

function bucketBody(options: BucketOptions): Record<string, unknown> {
  const body: Record<string, unknown> = {};
  if (options.public !== undefined) body['public'] = options.public;
  if (options.fileSizeLimit !== undefined) body['file_size_limit'] = options.fileSizeLimit;
  if (options.allowMemberUploads !== undefined) body['allow_member_uploads'] = options.allowMemberUploads;
  if (options.allowedMimeTypes !== undefined) body['allowed_mime_types'] = options.allowedMimeTypes;
  return body;
}

/** The objects of one bucket (`storage.from(bucket)`). */
export class StorageFileApi {
  constructor(
    private readonly url: string,
    private readonly bucketId: string,
    private readonly transport: Transport<StorageError>
  ) {}

  /** Creates an object (POST). `upsert: true` overwrites one you own. */
  upload(path: string, body: FileBody, options: FileOptions = {}): Promise<StorageResult<UploadResult>> {
    return this.write('POST', path, body, options);
  }

  /** Replaces an existing object (PUT). */
  update(path: string, body: FileBody, options: FileOptions = {}): Promise<StorageResult<UploadResult>> {
    return this.write('PUT', path, body, { ...options, upsert: true });
  }

  /**
   * Resumable upload over TUS 1.0.0: POST `/upload/resumable` creates it, one
   * PATCH per chunk sends it. Pass `uploadUrl` of an earlier attempt to resume,
   * `signal` to cancel (the upload is then terminated on the server).
   */
  async uploadResumable(path: string, file: Blob | ArrayBuffer | ArrayBufferView, options: ResumableUploadOptions = {}): Promise<StorageResult<{ path: string; uploadUrl: string }>> {
    const blob = toBlob(file);
    const chunkSize = Math.max(1, options.chunkSize ?? DEFAULT_CHUNK_SIZE);
    const endpoint = joinUrl(this.url, 'upload/resumable');
    const signal = options.signal;
    let location = options.uploadUrl ? new URL(options.uploadUrl, endpoint).toString() : undefined;

    return attempt(StorageError, async () => {
      try {
        let offset = 0;

        if (location) {
          try {
            const head = await this.transport.raw(location, { method: 'HEAD', headers: TUS, signal });
            offset = Number(head.headers.get('Upload-Offset') ?? 0);
            if (offset > 0) {
              options.onProgress?.(offset, blob.size);
            }
          } catch (error) {
            // Gone on the server (expired, finished, terminated): start again from the first byte.
            if (error instanceof ApiError && (error.status === 404 || error.status === 410)) {
              location = undefined;
            } else {
              throw error;
            }
          }
        }

        if (!location) {
          const metadata = [
            ['bucketName', this.bucketId],
            ['objectName', path],
            ['contentType', options.contentType ?? (blob.type || 'application/octet-stream')],
            ['cacheControl', options.cacheControl ?? '3600']
          ]
            .map(([key, value]) => `${key} ${base64Encode(value as string)}`)
            .join(',');
          const created = await this.transport.raw(endpoint, {
            method: 'POST',
            headers: { ...TUS, 'Upload-Length': String(blob.size), 'Upload-Metadata': metadata, ...(options.upsert ? { 'x-upsert': 'true' } : {}) },
            signal
          });
          const header = created.headers.get('Location');
          if (!header) {
            throw new StorageError('The server did not return an upload URL.', created.status, 'invalid_response');
          }
          location = new URL(header, endpoint).toString();
          options.onUploadUrl?.(location);
        }

        while (offset < blob.size) {
          if (signal?.aborted) {
            throw new StorageError('The upload was aborted.', 0, 'aborted');
          }
          const chunk = blob.slice(offset, offset + chunkSize);
          const response = await this.transport.raw(location, {
            method: 'PATCH',
            headers: { ...TUS, 'Upload-Offset': String(offset), 'Content-Type': 'application/offset+octet-stream' },
            body: chunk,
            signal
          });
          const next = Number(response.headers.get('Upload-Offset') ?? offset + chunk.size);
          if (!Number.isFinite(next) || next <= offset) {
            throw new StorageError('The server did not advance the upload.', response.status, 'invalid_response');
          }
          offset = next;
          options.onProgress?.(offset, blob.size);
        }
        return { path, uploadUrl: location };
      } catch (error) {
        if (signal?.aborted && location) {
          // Termination extension: drop the parts already sent, best effort.
          await this.transport.raw(location, { method: 'DELETE', headers: TUS }).catch(() => undefined);
        }
        throw error;
      }
    });
  }

  /** URL + token another client can PUT to without being signed in. */
  createSignedUploadUrl(path: string, options: { upsert?: boolean } = {}): Promise<StorageResult<{ signedUrl: string; token: string; path: string }>> {
    return attempt(StorageError, async () => {
      const res = await this.transport.json<{ url: string; token: string }>(this.objectUrl('object/upload/sign', path), {
        method: 'POST',
        json: {},
        headers: options.upsert ? { 'x-upsert': 'true' } : undefined
      });
      return { signedUrl: this.url + res.url, token: res.token, path };
    });
  }

  uploadToSignedUrl(path: string, token: string, body: FileBody, options: FileOptions = {}): Promise<StorageResult<UploadResult>> {
    return attempt(StorageError, async () => {
      const { payload, headers } = payloadOf(body, options);
      const res = await this.transport.json<{ Id: string; Key: string }>(this.objectUrl('object/upload/sign', path), {
        method: 'PUT',
        query: { token },
        body: payload,
        headers,
        anonymous: true,
        signal: options.signal
      });
      return { id: res.Id, path, fullPath: res.Key };
    });
  }

  /** Downloads as a Blob (authenticated), optionally transformed. */
  download(path: string, options: { transform?: TransformOptions; signal?: AbortSignal } = {}): Promise<StorageResult<Blob>> {
    return attempt(StorageError, async () => {
      const route = options.transform ? 'render/image/authenticated' : 'object';
      const response = await this.transport.raw(this.objectUrl(route, path), { query: transformQuery(options.transform), signal: options.signal });
      return response.blob();
    });
  }

  info(path: string): Promise<StorageResult<FileObjectInfo>> {
    return attempt(StorageError, () => this.transport.json<FileObjectInfo>(this.objectUrl('object/info', path)));
  }

  async exists(path: string): Promise<StorageResult<boolean>> {
    const { error } = await this.info(path);
    if (error && error.status === 404) {
      return { data: false, error: null };
    }
    return error ? { data: null, error } : { data: true, error: null };
  }

  /** One folder level: sub-folders come back with `id === null`. */
  list(path = '', options: SearchOptions = {}): Promise<StorageResult<FileObject[]>> {
    return attempt(StorageError, () =>
      this.transport.json<FileObject[]>(joinUrl(this.url, `object/list/${encodeURIComponent(this.bucketId)}`), { method: 'POST', json: { ...DEFAULT_SEARCH, ...options, prefix: path } })
    );
  }

  /** Deletes objects by exact name; returns the ones actually deleted. */
  remove(paths: string[]): Promise<StorageResult<FileObjectInfo[]>> {
    return attempt(StorageError, () =>
      this.transport.json<FileObjectInfo[]>(joinUrl(this.url, `object/${encodeURIComponent(this.bucketId)}`), { method: 'DELETE', json: { prefixes: paths } })
    );
  }

  move(fromPath: string, toPath: string, options: DestinationOptions = {}): Promise<StorageResult<{ message: string }>> {
    return attempt(StorageError, () =>
      this.transport.json<{ message: string }>(joinUrl(this.url, 'object/move'), {
        method: 'POST',
        json: { bucketId: this.bucketId, sourceKey: fromPath, destinationKey: toPath, destinationBucket: options.destinationBucket }
      })
    );
  }

  copy(fromPath: string, toPath: string, options: DestinationOptions = {}): Promise<StorageResult<{ path: string }>> {
    return attempt(StorageError, async () => {
      const res = await this.transport.json<{ Key: string }>(joinUrl(this.url, 'object/copy'), {
        method: 'POST',
        json: { bucketId: this.bucketId, sourceKey: fromPath, destinationKey: toPath, destinationBucket: options.destinationBucket }
      });
      return { path: res.Key };
    });
  }

  /** Time-limited URL (seconds) that works without authentication. */
  createSignedUrl(path: string, expiresIn: number, options: { download?: string | boolean; transform?: TransformOptions } = {}): Promise<StorageResult<{ signedUrl: string }>> {
    return attempt(StorageError, async () => {
      const res = await this.transport.json<{ signedURL: string }>(this.objectUrl('object/sign', path), { method: 'POST', json: { expiresIn, transform: options.transform } });
      return { signedUrl: this.url + res.signedURL + downloadQuery(options.download, '&') };
    });
  }

  createSignedUrls(paths: string[], expiresIn: number, options: { download?: string | boolean } = {}): Promise<StorageResult<SignedUrl[]>> {
    return attempt(StorageError, async () => {
      const rows = await this.transport.json<{ error: string | null; path: string; signedURL: string | null }[]>(joinUrl(this.url, `object/sign/${encodeURIComponent(this.bucketId)}`), {
        method: 'POST',
        json: { expiresIn, paths }
      });
      return rows.map((row) => ({ error: row.error, path: row.path, signedUrl: row.signedURL ? this.url + row.signedURL + downloadQuery(options.download, '&') : null }));
    });
  }

  /** URL of an object of a public bucket (no request is made). */
  getPublicUrl(path: string, options: { download?: string | boolean; transform?: TransformOptions } = {}): { data: { publicUrl: string } } {
    const route = options.transform ? 'render/image/public' : 'object/public';
    const query = buildQuery(transformQuery(options.transform));
    const download = downloadQuery(options.download, query ? '&' : '?');
    return { data: { publicUrl: `${this.objectUrl(route, path)}${query}${download}` } };
  }

  private write(method: 'POST' | 'PUT', path: string, body: FileBody, options: FileOptions): Promise<StorageResult<UploadResult>> {
    return attempt(StorageError, async () => {
      const { payload, headers } = payloadOf(body, options);
      const res = await this.transport.json<{ Id: string; Key: string }>(this.objectUrl('object', path), { method, body: payload, headers, signal: options.signal });
      return { id: res.Id, path, fullPath: res.Key };
    });
  }

  private objectUrl(route: string, path: string): string {
    const cleaned = path.replace(/^\/+|\/+$/g, '');
    return joinUrl(this.url, [route, this.bucketId, ...cleaned.split('/')].map((segment, index) => (index === 0 ? segment : encodeURIComponent(segment))).join('/'));
  }
}

function toBlob(file: Blob | ArrayBuffer | ArrayBufferView): Blob {
  return file instanceof Blob ? file : new Blob([file as BlobPart]);
}

/** Blob/File/FormData go as multipart (field `file`); anything else as a raw body. */
function payloadOf(body: FileBody, options: FileOptions): { payload: BodyInit; headers: Record<string, string> } {
  const headers: Record<string, string> = { 'cache-control': `max-age=${options.cacheControl ?? '3600'}` };
  if (options.upsert) {
    headers['x-upsert'] = 'true';
  }
  if (options.metadata) {
    headers['x-metadata'] = base64Encode(JSON.stringify(options.metadata));
  }
  if (typeof FormData !== 'undefined' && body instanceof FormData) {
    return { payload: body, headers };
  }
  if (body instanceof Blob) {
    const form = new FormData();
    form.append('cacheControl', options.cacheControl ?? '3600');
    const name = typeof File !== 'undefined' && body instanceof File ? body.name : 'blob';
    form.append('file', body, name);
    return { payload: form, headers };
  }
  headers['Content-Type'] = options.contentType ?? 'text/plain;charset=UTF-8';
  return { payload: body as BodyInit, headers };
}

function transformQuery(transform?: TransformOptions): Record<string, string> {
  const query: Record<string, string> = {};
  for (const [name, value] of Object.entries(transform ?? {})) {
    if (value !== undefined && value !== null) {
      query[name] = String(value);
    }
  }
  return query;
}

function downloadQuery(download: string | boolean | undefined, separator: string): string {
  if (download === undefined || download === false) {
    return '';
  }
  return `${separator}download=${download === true ? '' : encodeURIComponent(download)}`;
}
