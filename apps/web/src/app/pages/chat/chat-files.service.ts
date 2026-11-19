import { DOCUMENT } from '@angular/common';
import { Injectable, inject } from '@angular/core';
import { UploadQueueService } from '../../core/offline/upload-queue.service';
import { StorageClient } from '../../core/storage-client';
import { CHAT_BUCKET, ChatAttachment } from './chat.models';

export interface ChatUploadResult {
  /** `size` and `type` are what the screen shows of a message that waits for the network. */
  attachments: Array<Pick<ChatAttachment, 'bucket' | 'path' | 'name'> & Partial<Pick<ChatAttachment, 'size' | 'type'>>>;
  /** Message of the first upload that failed, null when all went through. */
  error: string | null;
}

/** Keeps letters, digits, dots, dashes and underscores of a file name. */
export function safeFileName(name: string): string {
  const cleaned = name
    .normalize('NFKD')
    .replace(/[^\w.-]+/g, '_')
    .replace(/^[._]+/, '')
    .slice(-120);
  return cleaned === '' ? 'file' : cleaned;
}

/**
 * Attachments of the chat, on the StorageClient only (packages/storage):
 * a file is uploaded to `chat-attachments/{channel id}/{uuid}-{name}`, the
 * folder the storage policies open to the members of that channel, and
 * downloaded through the authenticated object route.
 *
 * Offline, the file is kept on the device (the upload queue, `UploadQueueService`) and the message that names it
 * waits for it: the path is chosen here, so the message can refer to it at once.
 */
/** Image types a channel accepts, and the extension their object gets. */
export const AVATAR_TYPES: Readonly<Record<string, string>> = {
  'image/png': 'png',
  'image/jpeg': 'jpg',
  'image/webp': 'webp',
  'image/gif': 'gif'
};
export const AVATAR_MAX_SIZE = 2 * 1024 * 1024;

@Injectable({ providedIn: 'root' })
export class ChatFilesService {
  private readonly storage = inject(StorageClient);
  private readonly queue = inject(UploadQueueService);
  private readonly document = inject(DOCUMENT);
  private readonly urls = new Map<string, Promise<string | null>>();

  async upload(channelId: string, files: File[]): Promise<ChatUploadResult> {
    const attachments: ChatUploadResult['attachments'] = [];

    for (const file of files) {
      const path = `${channelId}/${crypto.randomUUID()}-${safeFileName(file.name)}`;
      const { error } = await this.queue.upload(CHAT_BUCKET, path, file);
      if (error) {
        return { attachments, error: error.message };
      }
      attachments.push({ bucket: CHAT_BUCKET, path, name: file.name.slice(0, 255), size: file.size, type: file.type });
    }

    return { attachments, error: null };
  }

  /** Uploads the image of a channel in its folder; resolves to its path or an error. */
  async uploadAvatar(channelId: string, file: File): Promise<{ path: string | null; error: string | null }> {
    const extension = AVATAR_TYPES[file.type];
    if (!extension) {
      return { path: null, error: 'type' };
    }
    const path = `${channelId}/avatar-${crypto.randomUUID()}.${extension}`;
    const { error } = await this.storage.from(CHAT_BUCKET).upload(path, file, { contentType: file.type });
    return error ? { path: null, error: error.message } : { path, error: null };
  }

  /**
   * Object URL of a file of the chat bucket (kept for the session), or null.
   * With `size`, the API sends a square picture of that many pixels instead
   * of the whole file (/storage/v1/render/image); what it cannot resize (a
   * GIF, a server without GD) falls back to the file itself.
   */
  objectUrl(path: string, size?: number): Promise<string | null> {
    const key = `${size ?? 'full'}:${path}`;
    let pending = this.urls.get(key);
    if (!pending) {
      pending = this.read(path, size)
        .then((blob) => (blob ? URL.createObjectURL(blob) : null))
        .catch(() => null);
      this.urls.set(key, pending);
    }
    return pending;
  }

  private async read(path: string, size?: number): Promise<Blob | null> {
    const bucket = this.storage.from(CHAT_BUCKET);
    if (size) {
      const small = await bucket.download(path, { transform: { width: size, height: size, resize: 'cover', quality: 75 } });
      if (small.data && !small.error) {
        return small.data;
      }
    }
    const { data, error } = await bucket.download(path);
    return error || !data ? null : data;
  }

  /** Saves an attachment on the user's device; resolves to an error message or null. */
  async download(attachment: ChatAttachment): Promise<string | null> {
    const { data, error } = await this.storage.from(attachment.bucket).download(attachment.path);
    if (error || !data) {
      return error?.message ?? 'download failed';
    }

    const url = URL.createObjectURL(data);
    const link = this.document.createElement('a');
    link.href = url;
    link.download = attachment.name;
    link.rel = 'noopener';
    link.click();
    URL.revokeObjectURL(url);

    return null;
  }
}
