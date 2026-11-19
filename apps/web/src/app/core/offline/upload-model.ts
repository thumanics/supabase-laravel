import { OutboxError } from './outbox-model';

/**
 * A file chosen without a network (design, section 8.1, option B): the bytes wait in IndexedDB until the
 * server can be reached, then go through the resumable (TUS) upload. The object is named on the device
 * (`folder/<uuid>-<name>`, the same name the form would have used online), so a change that refers to it can
 * be written at once; it is released only after the upload succeeded (`OutboxEntry.dependsOn`).
 *
 * - `pending`: waiting to be sent (a network failure keeps it here, with `lastError`);
 * - `sending`: in an upload that has not ended (a closed tab puts it back to `pending`, the upload resumes);
 * - `failed`: the server refused the file (size, type, policy): it is never sent again, its changes are refused.
 */
export type UploadState = 'pending' | 'sending' | 'failed';

export interface QueuedUpload {
  /** The key of the store: a UUID made on the device. */
  id: string;
  /** Who chose the file. Nobody else sees it nor sends it. */
  userId: string;
  bucket: string;
  /** Name of the object inside the bucket. */
  path: string;
  /** Name of the file as the person knows it. */
  name: string;
  size: number;
  type: string;
  /** The bytes. */
  blob: Blob;
  createdAt: number;
  state: UploadState;
  /** Bytes the server confirmed (resumes from here). */
  sent: number;
  /** `Location` of the TUS upload once created, to resume it after an interruption. */
  uploadUrl: string | null;
  attempts: number;
  /** Cache-Control max-age of the object (seconds), when the form asked for one. */
  cacheControl?: string;
  lastError: OutboxError | null;
}

/** The code of a change refused because the file it refers to was refused or abandoned. */
export const UPLOAD_FAILED_CODE = 'upload_failed';
export const UPLOAD_CANCELLED_CODE = 'upload_cancelled';

/** The codes `UploadQueueService.enqueue` refuses with. */
export type UploadRefusal = 'too_large' | 'queue_full' | 'no_room' | 'no_session';

export const UPLOAD_ERROR_PREFIX = 'offline_upload_';

/** How a file is written in a value (`<bucket>/<path>`): the module `file` field stores it as text. */
export function refText(bucket: string, path: string): string {
  return `${bucket}/${path}`;
}

/** The plain, short form of an error for the person ("HTTP 413: …"), never the content of a file. */
export function describeUploadError(status: number, message: string): OutboxError {
  return { code: status > 0 ? `HTTP ${status}` : 'network', message, details: null };
}

/** Whether a status says "the server will never take this file" (as opposed to "try again later"). */
export function isFinalUploadStatus(status: number): boolean {
  return [400, 403, 404, 405, 413, 415, 422].includes(status);
}

export function uploadBytes(upload: Pick<QueuedUpload, 'size'>): number {
  return typeof upload.size === 'number' && Number.isFinite(upload.size) ? upload.size : 0;
}
