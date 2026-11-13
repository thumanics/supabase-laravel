import { DOCUMENT } from '@angular/common';
import { Injectable, inject } from '@angular/core';
import { StorageClient } from '../../core/storage-client';
import { CHAT_BUCKET, ChatAttachment } from './chat.models';

export interface ChatUploadResult {
  attachments: Array<Pick<ChatAttachment, 'bucket' | 'path' | 'name'>>;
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
  private readonly document = inject(DOCUMENT);
  private readonly urls = new Map<string, Promise<string | null>>();

  async upload(channelId: string, files: File[]): Promise<ChatUploadResult> {
    const attachments: ChatUploadResult['attachments'] = [];

    for (const file of files) {
      const path = `${channelId}/${crypto.randomUUID()}-${safeFileName(file.name)}`;
      const { error } = await this.storage.from(CHAT_BUCKET).upload(path, file, { contentType: file.type || undefined });
      if (error) {
        return { attachments, error: error.message };
      }
      attachments.push({ bucket: CHAT_BUCKET, path, name: file.name.slice(0, 255) });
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

  /** Object URL of an image of the chat bucket (kept for the session), or null. */
  objectUrl(path: string): Promise<string | null> {
    let pending = this.urls.get(path);
    if (!pending) {
      pending = this.storage
        .from(CHAT_BUCKET)
        .download(path)
        .then(({ data, error }) => (error || !data ? null : URL.createObjectURL(data)))
        .catch(() => null);
      this.urls.set(path, pending);
    }
    return pending;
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
