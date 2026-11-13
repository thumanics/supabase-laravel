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
@Injectable({ providedIn: 'root' })
export class ChatFilesService {
  private readonly storage = inject(StorageClient);
  private readonly document = inject(DOCUMENT);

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
