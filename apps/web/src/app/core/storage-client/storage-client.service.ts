import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, firstValueFrom } from 'rxjs';
import { STORAGE_URL } from './storage-client.config';
import { StorageFileApi } from './storage-file-api';
import { Bucket, BucketOptions, StorageError, StoragePolicyCatalog, StorageResult } from './storage-client.types';

/**
 * Client of the Laravel `/storage/v1` API, shaped like supabase-js
 * `supabase.storage`:
 *
 *   const { data, error } = await storage.from('avatars').upload('me.png', file);
 *   const { data: { publicUrl } } = storage.from('avatars').getPublicUrl('me.png');
 *
 * Requests go through the app HttpClient, so the Sanctum cookie and the
 * X-XSRF-TOKEN header are added by the existing interceptors.
 */
@Injectable({ providedIn: 'root' })
export class StorageClient {
  private readonly http = inject(HttpClient);
  private readonly url = inject(STORAGE_URL).replace(/\/+$/, '');

  from(bucketId: string): StorageFileApi {
    return new StorageFileApi(this.http, this.url, bucketId);
  }

  listBuckets(): Promise<StorageResult<Bucket[]>> {
    return this.run(this.http.get<Bucket[]>(`${this.url}/bucket`));
  }

  getBucket(id: string): Promise<StorageResult<Bucket>> {
    return this.run(this.http.get<Bucket>(`${this.url}/bucket/${encodeURIComponent(id)}`));
  }

  /** Admin only. */
  createBucket(id: string, options: BucketOptions = { public: false }): Promise<StorageResult<{ name: string }>> {
    return this.run(this.http.post<{ name: string }>(`${this.url}/bucket`, { id, name: id, ...this.bucketBody(options) }));
  }

  /** Admin only. */
  updateBucket(id: string, options: BucketOptions): Promise<StorageResult<{ message: string }>> {
    return this.run(this.http.put<{ message: string }>(`${this.url}/bucket/${encodeURIComponent(id)}`, this.bucketBody(options)));
  }

  /** Admin only: deletes every object of the bucket. */
  emptyBucket(id: string): Promise<StorageResult<{ message: string }>> {
    return this.run(this.http.post<{ message: string }>(`${this.url}/bucket/${encodeURIComponent(id)}/empty`, {}));
  }

  /** Admin only: the bucket must be empty. */
  deleteBucket(id: string): Promise<StorageResult<{ message: string }>> {
    return this.run(this.http.delete<{ message: string }>(`${this.url}/bucket/${encodeURIComponent(id)}`));
  }

  /** Admin only: RLS state and policies of the storage tables (read only). */
  listPolicies(): Promise<StorageResult<StoragePolicyCatalog>> {
    return this.run(this.http.get<StoragePolicyCatalog>(`${this.url}/admin/policies`));
  }

  private bucketBody(options: BucketOptions): Record<string, unknown> {
    const body: Record<string, unknown> = {};

    if (options.public !== undefined) {
      body['public'] = options.public;
    }

    if (options.fileSizeLimit !== undefined) {
      body['file_size_limit'] = options.fileSizeLimit;
    }

    if (options.allowMemberUploads !== undefined) {
      body['allow_member_uploads'] = options.allowMemberUploads;
    }

    if (options.allowedMimeTypes !== undefined) {
      body['allowed_mime_types'] = options.allowedMimeTypes;
    }

    return body;
  }

  private async run<T>(request: Observable<T>): Promise<StorageResult<T>> {
    try {
      return { data: await firstValueFrom(request), error: null };
    } catch (error) {
      if (error instanceof HttpErrorResponse) {
        const body = (error.error ?? {}) as { message?: string; error?: string };

        return { data: null, error: new StorageError(body.message ?? error.message, error.status, body.error ?? 'http_error') };
      }

      return { data: null, error: new StorageError(String(error), 0, 'unknown') };
    }
  }
}
