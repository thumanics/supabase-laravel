import { InjectionToken } from '@angular/core';
import type { ChatAttachment, ChatChannel, ChatMessage, ChatProfile, ChatQuote } from '../../pages/chat/chat.models';
import { OutboxError } from './outbox-model';

/**
 * The chat offline (design, 3.4 / 3.7 / 8.1): what the device keeps of the conversations, and the queue of what
 * the person did without a network.
 *
 * Two kinds of record, with two lives:
 * - the COPY (`chat_channels`, `chat_messages`): the channels the account belongs to and their recent messages.
 *   Emptied by every clear of the copy (sign-out, account switch), like the other copies;
 * - the QUEUE (`chat_queue`): messages written, edited or deleted, and read markers, that were not sent yet.
 *   Kept with the outbox (an involuntary sign-out must not lose a message that was never sent) and emptied
 *   with it (`OfflineStore.clearOutbox`).
 */

export interface ChatOfflineConfig {
  /** Messages kept per channel (top-level ones; the replies of a kept message come with it). */
  maxMessagesPerChannel: number;
  /** Days of history kept per channel. */
  maxAgeDays: number;
  /** Pages of 100 changes a catch-up reads for one channel before it gives up and reads the channel again. */
  catchUpPages: number;
  /** A message the server keeps answering "busy" is "not sent" after this many tries. */
  maxAttempts: number;
}

export const CHAT_OFFLINE_DEFAULTS: ChatOfflineConfig = { maxMessagesPerChannel: 200, maxAgeDays: 30, catchUpPages: 5, maxAttempts: 5 };

export const CHAT_OFFLINE_CONFIG = new InjectionToken<ChatOfflineConfig>('CHAT_OFFLINE_CONFIG', {
  providedIn: 'root',
  factory: () => CHAT_OFFLINE_DEFAULTS
});

/** `meta` key that says the chat was opened on this device (so that a catch-up keeps its copy fresh). Cleared with the copy. */
export const CHAT_META_KEY = 'sync:chat';

/** Where a catch-up of a channel resumes: the last change seen (`updated_at`, then id as the tie-break). */
export interface ChatCursor {
  updatedAt: string;
  id: string;
}

/** A channel of the account as the device keeps it, with how far its messages are known. */
export interface ChatChannelRecord {
  id: string;
  userId: string;
  channel: ChatChannel;
  cursor: ChatCursor | null;
  syncedAt: number;
}

/** A message of the copy. The `local` marker of a queued one is never stored: it is laid over at display time. */
export interface ChatMessageRow {
  id: string;
  channelId: string;
  userId: string;
  message: ChatMessage;
}

export type ChatEntryKind = 'send' | 'edit' | 'delete' | 'read';

/**
 * - `pending`: waiting for the network (or for its turn / its file);
 * - `sending`: in a request that has not ended (a closed tab puts it back to `pending`);
 * - `failed`: "not sent": the server refused it (removed from the channel, channel gone, text refused, too many
 *   tries). Never retried by itself: the person retries or deletes it.
 */
export type ChatEntryState = 'pending' | 'sending' | 'failed';

/** What a message that is being written says, as the person typed it (plus what the screen shows of it). */
export interface ChatDraft {
  body: string | null;
  parent_id: string | null;
  reply_to_id: string | null;
  reply_to: ChatQuote | null;
  attachments: ChatAttachment[];
  mentions: number[];
  /** Who writes it (the viewer): shown on the pending message. */
  author: ChatProfile | null;
  userId: number | null;
}

export interface ChatQueueEntry {
  /** Order of recording (key of the store). */
  seq?: number;
  /**
   * `send`: the CLIENT id of the new message (chosen on the device, sent as `client_id`: it only lets the server
   * recognise a replay; the message gets its own id from the server); other kinds: a UUID of its own.
   */
  id: string;
  userId: string;
  kind: ChatEntryKind;
  channelId: string;
  /** The name of the channel when it was queued, for the screens that list the queue. */
  channelName: string | null;
  /**
   * The message the entry is about (`read`: the last one read). For a message that was still pending when the entry
   * was queued it is the client id, re-pointed to the server id once known.
   */
  messageId: string;
  /** `send`: the whole message; `edit`: the new text. */
  draft: ChatDraft | null;
  state: ChatEntryState;
  attempts: number;
  createdAt: number;
  lastError: OutboxError | null;
}

/** What a message of the conversation says about its own journey (set on the way to the screen, never stored). */
export interface ChatLocalState {
  entryId: string;
  state: ChatEntryState;
  kind: ChatEntryKind;
  /** The status of the refusal (`403`, `404`, `422`, `429`...) or `upload_failed`; null while nothing was refused. */
  code: string | null;
  /** What the server said, as a fallback when the code has no wording of its own. */
  error: string | null;
}

const ZERO_ID = '00000000-0000-0000-0000-000000000000';

/** Where a catch-up starts for a channel the device has just read from the beginning (nothing to skip). */
export const EMPTY_CURSOR: ChatCursor = { updatedAt: '1970-01-01T00:00:00.000Z', id: ZERO_ID };

let lastMillis = 0;

/**
 * A UUID v7 (48 bits of time, then random) used as the CLIENT id of a message: the server never keeps it as the
 * message id (that one orders the history and the read markers, so it is made on receipt), it only remembers it to
 * recognise a replay. Two ids of the same device never repeat nor go backwards.
 */
export function newMessageId(now: number): string {
  lastMillis = Math.max(now, lastMillis + 1);
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  let rest = lastMillis;
  for (let index = 5; index >= 0; index--) {
    bytes[index] = rest % 256;
    rest = Math.floor(rest / 256);
  }
  bytes[6] = 0x70 | (bytes[6] & 0x0f);
  bytes[8] = 0x80 | (bytes[8] & 0x3f);
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** Message ids are UUID v7 made by the server: comparing them compares the time it received them. */
export function compareMessageIds(a: string, b: string): number {
  return a < b ? -1 : a > b ? 1 : 0;
}

/** The message a `send` entry shows while it waits. */
export function pendingMessage(entry: ChatQueueEntry): ChatMessage | null {
  const draft = entry.draft;
  if (entry.kind !== 'send' || draft === null) {
    return null;
  }
  const at = new Date(entry.createdAt).toISOString();
  return {
    id: entry.id,
    client_id: entry.id,
    channel_id: entry.channelId,
    user_id: draft.userId,
    author: draft.author,
    parent_id: draft.parent_id,
    reply_to_id: draft.reply_to_id,
    reply_to: draft.reply_to,
    body: draft.body,
    attachments: draft.attachments,
    mentions: draft.mentions,
    reactions: {},
    reply_count: 0,
    last_reply_at: null,
    edited_at: null,
    pinned_at: null,
    pinned_by: null,
    deleted_at: null,
    created_at: at,
    local: localOf(entry)
  };
}

function localOf(entry: ChatQueueEntry): ChatLocalState {
  return { entryId: entry.id, state: entry.state, kind: entry.kind, code: entry.lastError?.code ?? null, error: entry.lastError?.message ?? null };
}

/**
 * The messages of a conversation as the person must see them: what the server holds (`base`), with what is still
 * waiting laid over it - the messages written without a network (clock icon), the edits and the deletions of the
 * person's own messages. Only the entries of this conversation (`parentId`: null = the channel, an id = that thread).
 * What the server holds is sorted like the server sorts (by id, the time it received each message); what is still
 * waiting comes after it, in the order it was written: that is where the server will put it. A waiting message the
 * server already holds (its realtime copy came first) is not shown twice: they are the same message when the
 * `client_id` of the server one is the id of the waiting one. An edit or a deletion queued under the client id of a
 * message the server now holds applies to that message.
 */
export function overlayMessages(base: readonly ChatMessage[], entries: readonly ChatQueueEntry[], channelId: string, parentId: string | null): ChatMessage[] {
  const mine = entries.filter((entry) => entry.channelId === channelId);
  const edits = new Map<string, ChatQueueEntry>();
  const deletions = new Map<string, ChatQueueEntry>();
  for (const entry of mine) {
    if (entry.kind === 'edit') {
      edits.set(entry.messageId, entry);
    } else if (entry.kind === 'delete') {
      deletions.set(entry.messageId, entry);
    }
  }

  // The queue is the current user's: a client id names one of their entries
  // only on a message of their own (another member could pick the same value).
  const self = mine.length > 0 ? String(mine[0].userId) : null;
  const held = new Set<string>();
  const shown: ChatMessage[] = [];
  for (const message of base) {
    held.add(message.id);
    const ownClient = message.client_id && self !== null && String(message.user_id) === self ? message.client_id : null;
    if (ownClient) {
      held.add(ownClient);
    }
    const deletion = deletions.get(message.id) ?? (ownClient ? deletions.get(ownClient) : undefined);
    const edit = edits.get(message.id) ?? (ownClient ? edits.get(ownClient) : undefined);
    if (deletion !== undefined) {
      shown.push({ ...message, body: null, attachments: [], mentions: [], pinned_at: null, deleted_at: new Date(deletion.createdAt).toISOString(), local: localOf(deletion) });
    } else if (edit !== undefined && edit.draft !== null && message.deleted_at === null) {
      shown.push({ ...message, body: edit.draft.body, mentions: edit.draft.mentions, edited_at: new Date(edit.createdAt).toISOString(), local: localOf(edit) });
    } else {
      shown.push(message);
    }
  }
  shown.sort((a, b) => compareMessageIds(a.id, b.id));

  const waiting: ChatMessage[] = [];
  for (const entry of mine) {
    const pending = pendingMessage(entry);
    if (pending !== null && pending.parent_id === parentId && !held.has(pending.id)) {
      waiting.push(pending);
    }
  }
  waiting.sort((a, b) => (a.created_at ?? '').localeCompare(b.created_at ?? '') || compareMessageIds(a.id, b.id));
  return [...shown, ...waiting];
}
