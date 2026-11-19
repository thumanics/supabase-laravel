import { HttpClient, HttpErrorResponse, HttpHeaders, HttpParams } from '@angular/common/http';
import { Observable, firstValueFrom, take } from 'rxjs';
import {
  DestinationOptions,
  FileBody,
  FileObject,
  FileObjectInfo,
  FileOptions,
  ResumableUploadOptions,
  SearchOptions,
  SignedUrl,
  StorageError,
  StorageResult,
  TransformOptions,
  UploadResult
} from './storage-client.types';

const DEFAULT_SEARCH: Required<Pick<SearchOptions, 'limit' | 'offset'>> & SearchOptions = {
  limit: 100,
  offset: 0,
  sortBy: { column: 'name', order: 'asc' }
};

const DEFAULT_CHUNK_SIZE = 6 * 1024 * 1024;

/** The error code of a call that could not reach the server (offline): nothing was sent, nothing was kept. */
export const OFFLINE_UPLOAD_CODE = 'offline_upload';
export const OFFLINE_UPLOAD_MESSAGE = 'The server cannot be reached: nothing was sent and no file was kept on this device. Try again when the connection is back.';

/**
 * Operations on the objects of one bucket, mirroring supabase-js
 * `storage.from(bucket)`. Every method resolves to `{ data, error }` and
 * never rejects for HTTP errors.
 */
export class StorageFileApi {
  constructor(
    private readonly http: HttpClient,
    private readonly url: string,
    private readonly bucketId: string
  ) {}

  /** Create an object (POST). `upsert: true` overwrites one you own. */
  upload(path: string, body: FileBody, options: FileOptions = {}): Promise<StorageResult<UploadResult>> {
    return this.write('POST', path, body, options);
  }

  /** Replace an existing object (PUT). */
  update(path: string, body: FileBody, options: FileOptions = {}): Promise<StorageResult<UploadResult>> {
    return this.write('PUT', path, body, { ...options, upsert: true });
  }

  /** URL + token another client can PUT to without being signed in. */
  createSignedUploadUrl(path: string, options: { upsert?: boolean } = {}): Promise<StorageResult<{ signedUrl: string; token: string; path: string }>> {
    const headers = options.upsert ? new HttpHeaders({ 'x-upsert': 'true' }) : undefined;

    return this.run(
      this.http.post<{ url: string; token: string }>(`${this.url}/object/upload/sign/${this.key(path)}`, {}, { headers }),
      (res) => ({ signedUrl: this.url + res.url, token: res.token, path })
    );
  }

  uploadToSignedUrl(path: string, token: string, body: FileBody, options: FileOptions = {}): Promise<StorageResult<UploadResult>> {
    const params = new HttpParams().set('token', token);
    const { payload, headers } = this.payload(body, options);

    return this.run(
      this.http.put<{ Id: string; Key: string }>(`${this.url}/object/upload/sign/${this.key(path)}`, payload, { headers, params }),
      (res) => ({ id: res.Id, path, fullPath: res.Key })
    );
  }

  /** Download as a Blob (authenticated), optionally transformed. */
  download(path: string, options: { transform?: TransformOptions } = {}): Promise<StorageResult<Blob>> {
    const route = options.transform ? 'render/image/authenticated' : 'object';
    const params = this.transformParams(options.transform);

    return this.run(this.http.get(`${this.url}/${route}/${this.key(path)}`, { params, responseType: 'blob' }), (blob) => blob);
  }

  info(path: string): Promise<StorageResult<FileObjectInfo>> {
    return this.run(this.http.get<FileObjectInfo>(`${this.url}/object/info/${this.key(path)}`), (info) => info);
  }

  async exists(path: string): Promise<StorageResult<boolean>> {
    const { error } = await this.info(path);

    if (error && error.statusCode === 404) {
      return { data: false, error: null };
    }

    return error ? { data: null, error } : { data: true, error: null };
  }

  /** One folder level: sub-folders come back with `id === null`. */
  list(path = '', options: SearchOptions = {}): Promise<StorageResult<FileObject[]>> {
    const body = { ...DEFAULT_SEARCH, ...options, prefix: path };

    return this.run(this.http.post<FileObject[]>(`${this.url}/object/list/${encodeURIComponent(this.bucketId)}`, body), (rows) => rows);
  }

  /** Delete objects by exact name; returns the ones actually deleted. */
  remove(paths: string[]): Promise<StorageResult<FileObjectInfo[]>> {
    return this.run(
      this.http.delete<FileObjectInfo[]>(`${this.url}/object/${encodeURIComponent(this.bucketId)}`, { body: { prefixes: paths } }),
      (rows) => rows
    );
  }

  move(fromPath: string, toPath: string, options: DestinationOptions = {}): Promise<StorageResult<{ message: string }>> {
    return this.run(
      this.http.post<{ message: string }>(`${this.url}/object/move`, {
        bucketId: this.bucketId,
        sourceKey: fromPath,
        destinationKey: toPath,
        destinationBucket: options.destinationBucket
      }),
      (res) => res
    );
  }

  copy(fromPath: string, toPath: string, options: DestinationOptions = {}): Promise<StorageResult<{ path: string }>> {
    return this.run(
      this.http.post<{ Key: string }>(`${this.url}/object/copy`, {
        bucketId: this.bucketId,
        sourceKey: fromPath,
        destinationKey: toPath,
        destinationBucket: options.destinationBucket
      }),
      (res) => ({ path: res.Key })
    );
  }

  /** Time-limited URL (seconds) that works without authentication. */
  createSignedUrl(
    path: string,
    expiresIn: number,
    options: { download?: string | boolean; transform?: TransformOptions } = {}
  ): Promise<StorageResult<{ signedUrl: string }>> {
    return this.run(
      this.http.post<{ signedURL: string }>(`${this.url}/object/sign/${this.key(path)}`, { expiresIn, transform: options.transform }),
      (res) => ({ signedUrl: this.url + res.signedURL + this.downloadQuery(options.download, '&') })
    );
  }

  createSignedUrls(paths: string[], expiresIn: number, options: { download?: string | boolean } = {}): Promise<StorageResult<SignedUrl[]>> {
    return this.run(
      this.http.post<{ error: string | null; path: string; signedURL: string | null }[]>(
        `${this.url}/object/sign/${encodeURIComponent(this.bucketId)}`,
        { expiresIn, paths }
      ),
      (rows) =>
        rows.map((row) => ({
          error: row.error,
          path: row.path,
          signedUrl: row.signedURL ? this.url + row.signedURL + this.downloadQuery(options.download, '&') : null
        }))
    );
  }

  /** URL of an object in a public bucket (no request is made). */
  getPublicUrl(path: string, options: { download?: string | boolean; transform?: TransformOptions } = {}): { data: { publicUrl: string } } {
    const route = options.transform ? 'render/image/public' : 'object/public';
    const params = this.transformParams(options.transform).toString();
    const download = this.downloadQuery(options.download, params ? '&' : '?');

    return { data: { publicUrl: `${this.url}/${route}/${this.key(path)}${params ? '?' + params : ''}${download}` } };
  }

  /**
   * Resumable upload over TUS 1.0.0 (POST /upload/resumable then PATCH per
   * chunk). Pass `uploadUrl` from a previous attempt to resume it, and
   * `signal` to cancel it: the request in flight is aborted, no further
   * chunk is sent and the upload is terminated on the server (DELETE).
   */
  async uploadResumable(path: string, file: Blob, options: ResumableUploadOptions = {}): Promise<StorageResult<{ path: string; uploadUrl: string }>> {
    if (this.offline()) {
      return { data: null, error: this.offlineUploadError() };
    }
    const chunkSize = Math.max(1, options.chunkSize ?? DEFAULT_CHUNK_SIZE);
    const tus = { 'Tus-Resumable': '1.0.0' };
    const signal = options.signal;
    let location = options.uploadUrl;

    try {
      let offset = 0;

      if (location) {
        try {
          const head = await this.send(this.http.head(location, { headers: tus, observe: 'response' }), signal);
          offset = Number(head.headers.get('Upload-Offset') ?? 0);
          if (offset > 0) {
            options.onProgress?.(offset, file.size);
          }
        } catch (error) {
          // The upload is gone on the server (expired, finished, terminated): start a new one from the first byte.
          if (error instanceof HttpErrorResponse && (error.status === 404 || error.status === 410)) {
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
          ['contentType', options.contentType ?? (file.type || 'application/octet-stream')],
          ['cacheControl', options.cacheControl ?? '3600']
        ]
          .map(([key, value]) => `${key} ${this.base64(value)}`)
          .join(',');

        const created = await this.send(
          this.http.post(`${this.url}/upload/resumable`, null, {
            observe: 'response',
            headers: {
              ...tus,
              'Upload-Length': String(file.size),
              'Upload-Metadata': metadata,
              ...(options.upsert ? { 'x-upsert': 'true' } : {})
            }
          }),
          signal
        );
        location = created.headers.get('Location') ?? '';
        options.onUploadUrl?.(location);
      }

      while (offset < file.size) {
        const chunk = file.slice(offset, offset + chunkSize);
        const response = await this.send(
          this.http.patch(location, chunk, {
            observe: 'response',
            headers: { ...tus, 'Upload-Offset': String(offset), 'Content-Type': 'application/offset+octet-stream' }
          }),
          signal
        );
        offset = Number(response.headers.get('Upload-Offset') ?? offset + chunk.size);
        options.onProgress?.(offset, file.size);
      }

      return { data: { path, uploadUrl: location }, error: null };
    } catch (error) {
      if (signal?.aborted && location) {
        // Termination (TUS): drop the parts already sent, best effort.
        await this.send(this.http.delete(location, { headers: tus })).catch(() => undefined);
      }

      return { data: null, error: await this.toStorageError(error) };
    }
  }

  private write(method: 'POST' | 'PUT', path: string, body: FileBody, options: FileOptions): Promise<StorageResult<UploadResult>> {
    if (this.offline()) {
      return Promise.resolve({ data: null, error: this.offlineUploadError() });
    }
    const { payload, headers } = this.payload(body, options);
    const url = `${this.url}/object/${this.key(path)}`;
    const request = method === 'POST' ? this.http.post<{ Id: string; Key: string }>(url, payload, { headers }) : this.http.put<{ Id: string; Key: string }>(url, payload, { headers });

    return this.run(request, (res) => ({ id: res.Id, path, fullPath: res.Key }), options.signal);
  }

  /** Blob/File -> multipart (field `file`), anything else -> raw body. */
  private payload(body: FileBody, options: FileOptions): { payload: FormData | Blob | ArrayBuffer | ArrayBufferView | string; headers: HttpHeaders } {
    let headers = new HttpHeaders({ 'cache-control': `max-age=${options.cacheControl ?? '3600'}` });

    if (options.upsert) {
      headers = headers.set('x-upsert', 'true');
    }

    if (options.metadata) {
      headers = headers.set('x-metadata', this.base64(JSON.stringify(options.metadata)));
    }

    if (body instanceof Blob) {
      const form = new FormData();
      form.append('cacheControl', options.cacheControl ?? '3600');
      form.append('file', body, body instanceof File ? body.name : 'blob');

      return { payload: form, headers };
    }

    return { payload: body, headers: headers.set('Content-Type', options.contentType ?? 'text/plain;charset=UTF-8') };
  }

  private key(path: string): string {
    const cleaned = path.replace(/^\/+|\/+$/g, '');

    return [this.bucketId, ...cleaned.split('/')].map((segment) => encodeURIComponent(segment)).join('/');
  }

  private transformParams(transform?: TransformOptions): HttpParams {
    let params = new HttpParams();

    if (transform) {
      for (const [name, value] of Object.entries(transform)) {
        if (value !== undefined && value !== null) {
          params = params.set(name, String(value));
        }
      }
    }

    return params;
  }

  private downloadQuery(download: string | boolean | undefined, separator: string): string {
    if (download === undefined || download === false) {
      return '';
    }

    return `${separator}download=${download === true ? '' : encodeURIComponent(download)}`;
  }

  private base64(value: string): string {
    return btoa(String.fromCharCode(...new TextEncoder().encode(value)));
  }

  private async run<T, R>(request: Observable<T>, map: (value: T) => R, signal?: AbortSignal): Promise<StorageResult<R>> {
    try {
      return { data: map(await this.send(request, signal)), error: null };
    } catch (error) {
      return { data: null, error: await this.toStorageError(error) };
    }
  }

  /**
   * First value of the request; aborting the signal unsubscribes, which
   * cancels the HTTP call, and rejects with an `aborted` StorageError.
   */
  private send<T>(request: Observable<T>, signal?: AbortSignal): Promise<T> {
    if (!signal) {
      return firstValueFrom(request);
    }

    if (signal.aborted) {
      return Promise.reject(this.abortedError());
    }

    // The handlers are declared before subscribing: an interceptor may fail
    // the request synchronously, inside subscribe(), and the error callback
    // must already be able to detach the listener (a no-op when it was not
    // attached yet). The listener itself is attached once the subscription
    // exists, so an abort can never reach a subscription not yet created.
    return new Promise<T>((resolve, reject) => {
      const onAbort = (): void => {
        subscription.unsubscribe();
        reject(this.abortedError());
      };
      const settle = (): void => signal.removeEventListener('abort', onAbort);
      const subscription = request.pipe(take(1)).subscribe({
        next: (value) => resolve(value),
        error: (error: unknown) => {
          settle();
          reject(error);
        },
        complete: settle
      });

      if (subscription.closed) {
        return;
      }

      signal.addEventListener('abort', onAbort, { once: true });
    });
  }

  /**
   * This API never queues: an upload without a network is refused at once, with a message that says nothing was
   * sent and nothing was kept. Keeping a file for later (design, section 8.1, option B) is `UploadQueueService`,
   * which forms call instead; this refusal is what tells it the server cannot be reached.
   */
  private offline(): boolean {
    return typeof navigator !== 'undefined' && navigator.onLine === false;
  }

  private offlineUploadError(): StorageError {
    return new StorageError(OFFLINE_UPLOAD_MESSAGE, 0, OFFLINE_UPLOAD_CODE);
  }

  private abortedError(): StorageError {
    return new StorageError('The upload was aborted', 0, 'aborted');
  }

  private async toStorageError(error: unknown): Promise<StorageError> {
    if (error instanceof StorageError) {
      return error;
    }

    if (!(error instanceof HttpErrorResponse)) {
      return new StorageError(error instanceof Error ? error.message : String(error), 0, 'unknown');
    }

    let body: unknown = error.error;

    if (body instanceof Blob) {
      try {
        body = JSON.parse(await body.text());
      } catch {
        body = null;
      }
    }

    const payload = (body ?? {}) as { message?: string; error?: string };

    if (error.status === 0) {
      // The server could not be reached (not an answer of the server): said as such, for an upload above all.
      return new StorageError(OFFLINE_UPLOAD_MESSAGE, 0, OFFLINE_UPLOAD_CODE);
    }

    return new StorageError(payload.message ?? error.message, error.status, payload.error ?? 'http_error');
  }
}
