import { Injectable, computed, effect, inject, signal, untracked } from '@angular/core';
import { Subject } from 'rxjs';
import { ChatApiService } from '../../pages/chat/chat-api.service';
import type { ChatChannel, ChatMessage } from '../../pages/chat/chat.models';
import { OpsError } from '../../pages/studio/ops/ops-http';
import { AuthClient } from '../auth-client';
import {
  CHAT_META_KEY,
  CHAT_OFFLINE_CONFIG,
  ChatCursor,
  ChatDraft,
  ChatQueueEntry,
  EMPTY_CURSOR,
  compareMessageIds,
  newMessageId
} from './chat-offline-model';
import { ConnectivityService, isNetworkFailure } from './connectivity.service';
import { CopyOwner, OfflineCache } from './offline-cache.service';
import { OfflineStore } from './offline-store';
import { OutboxError } from './outbox-model';
import { UPLOAD_FAILED_CODE } from './upload-model';

/** Messages read per request of a catch-up (the server's ceiling). */
const PAGE = 100;

/** What `flush()` did: whether nothing is left waiting for the network, and how many entries it settled. */
export interface ChatFlushResult {
  clear: boolean;
  handled: number;
}

/**
 * The chat on a device that may be offline (design 3.4, 3.7, 8.1, 8.2).
 *
 * - READ: the channels the account belongs to and their recent messages (200 per channel and 30 days by default,
 *   `CHAT_OFFLINE_CONFIG`) are kept in IndexedDB as the screens receive them, and shown when the server cannot be
 *   reached. A catch-up (`catchUp()`, run with every synchronisation and when the network is back) reads what
 *   changed per channel since the last change seen (`changed_since` + the id of the last one as the tie-break:
 *   an exact cursor made of the rows themselves, no clock involved, no duplicate, no gap), and lists the channels
 *   again: a channel the account left is removed with all its messages (the sweep of design 3.7).
 * - WRITE: a message written without a network gets its id on the device (a UUID v7), is shown at once as pending
 *   and waits in `chat_queue`. `flush()` (run by `PushService`) sends the queue in order, channel by channel, with
 *   the SAME ids: the server keeps the id, so a send repeated after a lost answer finds the same message and
 *   nothing is posted twice, and another account's id is refused (409). An edit or a deletion of the person's own
 *   message is queued the same way (and merged into the message when it was never sent). The server stays the
 *   judge: the membership, the frozen columns, the rate limit and the rules of the endpoints apply to every entry;
 *   a refusal makes the entry "not sent" (retry or delete), never a silent loss.
 * - FILES: a message names its attachments (`chat-attachments/{channel}/…`); the files wait in the upload queue
 *   and the message is sent only after they were (`PushService` flushes the files first).
 * - READ MARKERS: kept locally at once, sent as ONE entry per channel (the server never moves a marker back).
 *
 * Everything is bound to the signed-in user, captured before anything is written or sent. Nothing logs a message.
 */
@Injectable({ providedIn: 'root' })
export class ChatOfflineService {
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly api = inject(ChatApiService);
  private readonly connectivity = inject(ConnectivityService);
  private readonly auth = inject(AuthClient);
  private readonly config = inject(CHAT_OFFLINE_CONFIG);

  /** The queue of the signed-in user, in order. */
  readonly entries = signal<ChatQueueEntry[]>([]);
  /** Waiting for the network (or for its turn). */
  readonly pending = computed(() => this.entries().filter((entry) => entry.state !== 'failed'));
  /** How many are waiting: a number, so that what watches it wakes only when it changes. */
  readonly waiting = computed(() => this.pending().length);
  /** Refused by the server, or given up: shown as "not sent". Read markers never are. */
  readonly failed = computed(() => this.entries().filter((entry) => entry.state === 'failed'));
  /** Raised when the kept copy changed behind the screen's back (a catch-up, a settled entry). */
  readonly version = signal(0);
  /** A queued message, edit or deletion the server accepted: the message as the server holds it now. */
  readonly applied = new Subject<ChatMessage>();

  private catching: Promise<void> | null = null;
  /** The queue was read from the store at least once for the signed-in user (before that, an empty list says nothing). */
  private loaded = false;

  constructor() {
    effect(() => {
      this.auth.user();
      this.cache.revision();
      untracked(() => void this.refresh());
    });
  }

  async refresh(): Promise<void> {
    const userId = this.cache.currentUserId();
    const next = userId === null ? [] : await this.store.listChatQueue(userId).catch(() => []);
    this.loaded = userId !== null;
    // Only a real change reaches the screens and the push service (a new array every time would wake them for nothing).
    if (JSON.stringify(next) !== JSON.stringify(this.entries())) {
      this.entries.set(next);
    }
  }

  /** Nothing is queued (and the queue was read): a push has nothing to ask of the chat, and loses no time on it. */
  quiet(): boolean {
    return this.loaded && this.entries().length === 0;
  }

  /** A client id for a message about to be written (the same one is used for the first try and for every later one). */
  newId(): string {
    return newMessageId(this.cache.timestamp());
  }

  // ---------------------------------------------------------------------
  // The copy
  // ---------------------------------------------------------------------

  /** The chat was opened on this device: its copy is now kept fresh by the catch-up. */
  async remember(): Promise<void> {
    const owner = this.cache.captureOwner();
    await this.cache.commit(owner, async () => {
      await this.store.setMeta(CHAT_META_KEY, '1');
    });
  }

  private async isEnabled(userId: string): Promise<boolean> {
    await this.cache.idle();
    return (await this.store.getMeta(CHAT_META_KEY).catch(() => undefined)) === '1' && (await this.store.getMeta('owner').catch(() => undefined)) === userId;
  }

  /** Keeps the channels the account belongs to (and forgets, with their messages, the ones it no longer does). */
  async saveChannels(channels: readonly ChatChannel[]): Promise<string[]> {
    return this.replaceChannels(this.cache.captureOwner(), channels);
  }

  private async replaceChannels(owner: CopyOwner | null, channels: readonly ChatChannel[]): Promise<string[]> {
    if (owner === null) {
      return [];
    }
    let removed: string[] = [];
    await this.cache.commit(owner, async () => {
      removed = await this.store.replaceChatChannels(owner.userId, channels.filter((channel) => channel.is_member), this.cache.timestamp());
    });
    return removed;
  }

  /** The channels kept on the device. */
  async localChannels(): Promise<ChatChannel[]> {
    const userId = this.cache.currentUserId();
    if (userId === null) {
      return [];
    }
    await this.cache.idle();
    return (await this.store.listChatChannels(userId).catch(() => [])).map((record) => record.channel);
  }

  /** Keeps messages the screen received (a page, a realtime change) in the window of the channel. */
  async saveMessages(channelId: string, messages: readonly ChatMessage[], bumpReplies = false): Promise<void> {
    const owner = this.cache.captureOwner();
    if (owner === null || messages.length === 0) {
      return;
    }
    await this.cache.commit(owner, async () => {
      await this.store.putChatMessages(owner.userId, channelId, messages, { ...this.window(), bumpReplies });
    });
  }

  /** The messages kept for a channel (replies included), oldest first. */
  async localMessages(channelId: string): Promise<ChatMessage[]> {
    const userId = this.cache.currentUserId();
    if (userId === null) {
      return [];
    }
    await this.cache.idle();
    return this.store.listChatMessages(userId, channelId).catch(() => []);
  }

  private window(): { max: number; minTime: number } {
    return { max: this.config.maxMessagesPerChannel, minTime: this.cache.timestamp() - this.config.maxAgeDays * 86_400_000 };
  }

  // ---------------------------------------------------------------------
  // What the person does without a network
  // ---------------------------------------------------------------------

  /** Queues a message. Returns the entry, or null when no account is signed in or the device could not keep it. */
  async queueSend(args: { id: string; channelId: string; channelName: string | null; draft: ChatDraft }): Promise<ChatQueueEntry | null> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return null;
    }
    const entry: ChatQueueEntry = {
      id: args.id,
      userId: owner.userId,
      kind: 'send',
      channelId: args.channelId,
      channelName: args.channelName,
      messageId: args.id,
      draft: args.draft,
      state: 'pending',
      attempts: 0,
      createdAt: this.cache.timestamp(),
      lastError: null
    };
    const kept = await this.cache.commit(owner, async () => {
      // Sent again after a lost answer: the entry of that id is still there.
      if ((await this.store.listChatQueue(owner.userId)).some((existing) => existing.id === entry.id)) {
        return;
      }
      await this.store.addChatEntry(entry);
    });
    await this.refresh();
    return kept ? entry : null;
  }

  /**
   * Queues the new text of one of the person's own messages. A message that was never sent takes the text itself
   * (one entry, one request); an edit already waiting is replaced. Returns what was done.
   */
  async queueEdit(args: { channelId: string; channelName: string | null; messageId: string; body: string; mentions: number[] }): Promise<'merged' | 'queued' | 'none'> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return 'none';
    }
    let outcome: 'merged' | 'queued' | 'none' = 'none';
    await this.cache.commit(owner, async () => {
      const entries = await this.store.listChatQueue(owner.userId);
      const send = entries.find((entry) => entry.kind === 'send' && entry.id === args.messageId);
      if (send?.draft && send.state !== 'sending') {
        await this.store.updateChatEntry(owner.userId, send.id, (entry) => (entry.draft === null ? entry : { ...entry, draft: { ...entry.draft, body: args.body } }));
        outcome = 'merged';
        return;
      }
      // The server may have answered since the screen showed the message: it is then known under its own id.
      const messageId = await this.serverId(owner.userId, args.channelId, args.messageId);
      const edit = entries.find((entry) => entry.kind === 'edit' && entry.messageId === messageId && entry.state !== 'sending');
      const draft = this.editDraft(owner.userId, args.body, args.mentions);
      if (edit !== undefined) {
        await this.store.updateChatEntry(owner.userId, edit.id, (entry) => ({ ...entry, draft, state: 'pending', attempts: 0, lastError: null }));
      } else {
        await this.store.addChatEntry({
          id: crypto.randomUUID(),
          userId: owner.userId,
          kind: 'edit',
          channelId: args.channelId,
          channelName: args.channelName,
          messageId,
          draft,
          state: 'pending',
          attempts: 0,
          createdAt: this.cache.timestamp(),
          lastError: null
        });
      }
      outcome = 'queued';
    });
    await this.refresh();
    return outcome;
  }

  /** Queues the deletion of one of the person's own messages. A message that was never sent just disappears. */
  async queueDelete(args: { channelId: string; channelName: string | null; messageId: string }): Promise<'dropped' | 'queued' | 'none'> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return 'none';
    }
    let outcome: 'dropped' | 'queued' | 'none' = 'none';
    await this.cache.commit(owner, async () => {
      const entries = await this.store.listChatQueue(owner.userId);
      const send = entries.find((entry) => entry.kind === 'send' && entry.id === args.messageId);
      if (send !== undefined && send.state !== 'sending') {
        await this.store.updateChatEntry(owner.userId, send.id, () => null);
        outcome = 'dropped';
        return;
      }
      const messageId = await this.serverId(owner.userId, args.channelId, args.messageId);
      for (const edit of entries.filter((entry) => entry.kind === 'edit' && entry.messageId === messageId && entry.state !== 'sending')) {
        await this.store.updateChatEntry(owner.userId, edit.id, () => null);
      }
      if (!entries.some((entry) => entry.kind === 'delete' && entry.messageId === messageId)) {
        await this.store.addChatEntry({
          id: crypto.randomUUID(),
          userId: owner.userId,
          kind: 'delete',
          channelId: args.channelId,
          channelName: args.channelName,
          messageId,
          draft: null,
          state: 'pending',
          attempts: 0,
          createdAt: this.cache.timestamp(),
          lastError: null
        });
      }
      outcome = 'queued';
    });
    await this.refresh();
    return outcome;
  }

  /**
   * The id the server gave to a message the device knew under its client id (a message written without a network,
   * answered since): the copy holds it with both ids. Any other id is returned as it is.
   */
  private async serverId(userId: string, channelId: string, messageId: string): Promise<string> {
    const known = await this.store.listChatMessages(userId, channelId).catch(() => [] as ChatMessage[]);
    // Only one of the user's own messages: another member's message could carry the same client id.
    return known.find((message) => message.client_id === messageId && message.id !== messageId && String(message.user_id) === String(userId))?.id ?? messageId;
  }

  /**
   * "Read up to this message" in a channel: the counter goes to zero on the device at once, and ONE marker per channel
   * waits for the network (the latest wins: the server never moves a marker back, whatever the order of arrival).
   */
  async queueRead(args: { channelId: string; channelName: string | null; messageId: string }): Promise<void> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return;
    }
    await this.cache.commit(owner, async () => {
      await this.store.patchChatChannel(owner.userId, args.channelId, { unread_count: 0 });
      const waiting = (await this.store.listChatQueue(owner.userId)).find((entry) => entry.kind === 'read' && entry.channelId === args.channelId && entry.state !== 'sending');
      if (waiting !== undefined) {
        if (compareMessageIds(args.messageId, waiting.messageId) > 0) {
          await this.store.updateChatEntry(owner.userId, waiting.id, (entry) => ({ ...entry, messageId: args.messageId }));
        }
        return;
      }
      await this.store.addChatEntry({
        id: crypto.randomUUID(),
        userId: owner.userId,
        kind: 'read',
        channelId: args.channelId,
        channelName: args.channelName,
        messageId: args.messageId,
        draft: null,
        state: 'pending',
        attempts: 0,
        createdAt: this.cache.timestamp(),
        lastError: null
      });
    });
    await this.refresh();
  }

  /** "Retry" on an entry that was not sent. */
  async retry(id: string): Promise<boolean> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return false;
    }
    let done = false;
    await this.cache.commit(owner, async () => {
      done = await this.store.updateChatEntry(owner.userId, id, (entry) => (entry.state === 'failed' ? { ...entry, state: 'pending', attempts: 0, lastError: null } : entry));
    });
    // Pending again: the push service sees it waiting and sends it.
    await this.refresh();
    return done;
  }

  /** "Delete" on an entry that was not sent: a message disappears, an edit or a deletion is undone. */
  async discard(id: string): Promise<boolean> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return false;
    }
    let done = false;
    await this.cache.commit(owner, async () => {
      done = await this.store.updateChatEntry(owner.userId, id, (entry) => (entry.state === 'failed' ? null : entry));
    });
    await this.refresh();
    this.version.update((value) => value + 1);
    return done;
  }

  private editDraft(userId: string, body: string, mentions: number[]): ChatDraft {
    return { body, parent_id: null, reply_to_id: null, reply_to: null, attachments: [], mentions, author: null, userId: Number(userId) };
  }

  // ---------------------------------------------------------------------
  // Sending (run by PushService, under its lock)
  // ---------------------------------------------------------------------

  /**
   * Sends the queue of the owner in the order it was written. An entry the server cannot take NOW (network, busy,
   * its file not there yet) stops the entries of its channel behind it (the order of a conversation is kept) but not
   * the other channels; a network failure stops everything. A refusal is final for that entry only ("not sent").
   */
  async flush(owner: CopyOwner, canGo: () => boolean = () => true): Promise<ChatFlushResult> {
    const { userId } = owner;
    let queued = await this.store.listChatQueue(userId).catch(() => []);
    if (queued.length === 0) {
      return { clear: true, handled: 0 };
    }
    // We hold the lock: whatever is `sending` belongs to a request nobody waits for any more.
    if (queued.some((entry) => entry.state === 'sending')) {
      await this.store.resetChatSending(userId).catch(() => undefined);
      queued = await this.store.listChatQueue(userId).catch(() => []);
    }
    let clear = true;
    let handled = 0;
    const held = new Set<string>();
    for (const entry of queued) {
      if (entry.state !== 'pending' || held.has(entry.channelId)) {
        continue;
      }
      if (!canGo() || this.cache.captureOwner()?.userId !== userId) {
        clear = false;
        break;
      }
      const result = await this.deliver(owner, entry);
      if (result === 'done') {
        handled++;
      } else if (result === 'network') {
        clear = false;
        break;
      } else if (result === 'later') {
        clear = false;
        held.add(entry.channelId);
      }
    }
    await this.refresh();
    if (handled > 0) {
      this.version.update((value) => value + 1);
    }
    return { clear, handled };
  }

  private async deliver(owner: CopyOwner, queued: ChatQueueEntry): Promise<'done' | 'later' | 'network'> {
    const { userId } = owner;
    // Read again: an answer to an earlier entry of this run may have re-pointed this one at a server id.
    const entry = (await this.store.listChatQueue(userId).catch(() => [])).find((candidate) => candidate.id === queued.id) ?? queued;
    if (entry.kind === 'send') {
      const waiting = await this.attachmentGate(userId, entry);
      if (waiting === 'wait') {
        return 'later';
      }
      if (waiting !== null) {
        await this.fail(owner, entry, waiting);
        return 'done';
      }
    }
    await this.write(owner, entry.id, { state: 'sending', attempts: entry.attempts + 1 });

    const draft = entry.draft;
    // An edit, a deletion or a marker queued under the client id of a message the server holds by now.
    const target = entry.kind === 'send' ? entry.messageId : await this.serverId(owner.userId, entry.channelId, entry.messageId);
    if (entry.kind === 'read') {
      const read = await this.api.markRead(entry.channelId, target);
      if (read.error === null) {
        await this.settle(owner, entry, null);
        return 'done';
      }
      return this.refused(owner, entry, read.error);
    }

    let result: { data: ChatMessage | null; error: OpsError | null };
    switch (entry.kind) {
      case 'send':
        result = await this.api.send(entry.channelId, {
          client_id: entry.id,
          body: draft?.body ?? null,
          attachments: (draft?.attachments ?? []).map(({ bucket, path, name }) => ({ bucket, path, name })),
          mentions: draft?.mentions ?? [],
          ...(draft?.parent_id ? { parent_id: draft.parent_id } : {}),
          ...(draft?.reply_to_id ? { reply_to_id: draft.reply_to_id } : {})
        });
        break;
      case 'edit':
        result = await this.api.edit(target, draft?.body ?? '');
        break;
      default:
        result = await this.api.remove(target);
    }

    if (result.error === null) {
      await this.settle(owner, entry, result.data);
      return 'done';
    }
    return this.refused(owner, entry, result.error);
  }

  private async refused(owner: CopyOwner, entry: ChatQueueEntry, error: OpsError): Promise<'done' | 'later' | 'network'> {
    const attempts = entry.attempts + 1;
    // The server could not be reached, or the session is not usable now: nothing was judged, try again later.
    if (isNetworkFailure(error.status) || error.status === 401 || error.status === 419) {
      await this.write(owner, entry.id, { state: 'pending' });
      return 'network';
    }
    // Busy (rate limit) or a server error: tried again a few times, then "not sent".
    if (error.status === 429 || error.status >= 500) {
      if (attempts >= this.config.maxAttempts) {
        await this.fail(owner, entry, this.describe(error));
        return 'done';
      }
      await this.write(owner, entry.id, { state: 'pending', lastError: this.describe(error) });
      return 'later';
    }
    // A read marker or a deletion of something that is gone has nothing left to do.
    if (entry.kind === 'read' || (entry.kind === 'delete' && error.status === 404)) {
      await this.settle(owner, entry, null);
      return 'done';
    }
    await this.fail(owner, entry, this.describe(error));
    return 'done';
  }

  /**
   * A message waits for the files it names: `null` = go, `'wait'` = a file is still on its way, an error = a file was
   * refused (the message cannot be sent without it).
   */
  private async attachmentGate(userId: string, entry: ChatQueueEntry): Promise<OutboxError | 'wait' | null> {
    const attachments = entry.draft?.attachments ?? [];
    if (attachments.length === 0) {
      return null;
    }
    const uploads = await this.store.listUploads(userId).catch(() => []);
    for (const attachment of attachments) {
      const upload = uploads.find((candidate) => candidate.bucket === attachment.bucket && candidate.path === attachment.path);
      if (upload?.state === 'failed') {
        return { code: UPLOAD_FAILED_CODE, message: upload.lastError?.message ?? '', details: attachment.name };
      }
      if (upload !== undefined) {
        return 'wait';
      }
    }
    return null;
  }

  private describe(error: OpsError): OutboxError {
    return { code: error.status > 0 ? String(error.status) : 'network', message: error.message, details: error.code };
  }

  private async fail(owner: CopyOwner, entry: ChatQueueEntry, error: OutboxError): Promise<void> {
    await this.write(owner, entry.id, { state: 'failed', lastError: error });
  }

  private async write(owner: CopyOwner, id: string, patch: Partial<Pick<ChatQueueEntry, 'state' | 'attempts' | 'lastError'>>): Promise<void> {
    await this.cache.commit(owner, async () => {
      await this.store.updateChatEntry(owner.userId, id, (entry) => ({ ...entry, ...patch }));
    });
  }

  /** The server took it: the entry leaves the queue and the server's message goes to the copy. */
  private async settle(owner: CopyOwner, entry: ChatQueueEntry, message: ChatMessage | null): Promise<void> {
    await this.cache.commit(owner, async () => {
      await this.store.updateChatEntry(owner.userId, entry.id, () => null);
      if (message !== null) {
        await this.store.putChatMessages(owner.userId, message.channel_id, [message], { ...this.window(), bumpReplies: false });
        if (entry.kind === 'send' && message.id !== entry.id) {
          await this.repoint(owner.userId, entry.id, message.id);
        }
      }
    });
    if (message !== null) {
      this.applied.next(message);
    }
  }

  /**
   * The server named a message that waited under its client id: whatever was queued about it (an edit, a deletion, a
   * read marker, a reply or a quote still waiting in the queue) now points at the server id.
   */
  private async repoint(userId: string, clientId: string, serverId: string): Promise<void> {
    for (const waiting of await this.store.listChatQueue(userId)) {
      const draft = waiting.draft;
      const touchesDraft = waiting.kind === 'send' && draft !== null && (draft.parent_id === clientId || draft.reply_to_id === clientId);
      if (waiting.messageId !== clientId && !touchesDraft) {
        continue;
      }
      await this.store.updateChatEntry(userId, waiting.id, (current) => ({
        ...current,
        messageId: current.kind !== 'send' && current.messageId === clientId ? serverId : current.messageId,
        draft:
          current.draft === null
            ? null
            : {
                ...current.draft,
                parent_id: current.draft.parent_id === clientId ? serverId : current.draft.parent_id,
                reply_to_id: current.draft.reply_to_id === clientId ? serverId : current.draft.reply_to_id
              }
      }));
    }
  }

  // ---------------------------------------------------------------------
  // Catching up
  // ---------------------------------------------------------------------

  /**
   * Brings the copy up to date with the server, per channel: the channels first (what the account no longer belongs
   * to is swept away), then the messages written or changed since the last change seen. Does nothing until the chat
   * was opened on this device. One run at a time.
   */
  catchUp(): Promise<void> {
    if (this.catching === null) {
      this.catching = this.run().finally(() => {
        this.catching = null;
      });
    }
    return this.catching;
  }

  private async run(): Promise<void> {
    const owner = this.cache.captureOwner();
    if (owner === null || this.connectivity.offline() || !(await this.isEnabled(owner.userId))) {
      return;
    }
    const { data, error } = await this.api.channels();
    if (error !== null || data === null) {
      return;
    }
    const members = data.filter((channel) => channel.is_member);
    await this.replaceChannels(owner, members);
    for (const channel of members) {
      if (this.cache.captureOwner()?.userId !== owner.userId || this.connectivity.offline()) {
        break;
      }
      await this.catchUpChannel(owner, channel.id);
    }
    // The channels (unread counters, last messages) and the messages may all have changed.
    this.version.update((value) => value + 1);
  }

  /** True when the copy of the channel changed. */
  private async catchUpChannel(owner: CopyOwner, channelId: string): Promise<boolean> {
    const record = await this.store.getChatChannel(owner.userId, channelId).catch(() => undefined);
    let cursor: ChatCursor | null = record?.cursor ?? null;
    if (cursor === null) {
      return this.fill(owner, channelId);
    }
    let changed = false;
    for (let page = 0; page < this.config.catchUpPages; page++) {
      const { data, error } = await this.api.messages(channelId, { changed_since: cursor.updatedAt, changed_after: cursor.id, limit: PAGE });
      if (error !== null || data === null) {
        if (error?.status === 403 || error?.status === 404) {
          // No longer a member (or the channel is gone) between the list and now.
          await this.dropChannel(owner, channelId);
          return true;
        }
        return changed;
      }
      if (data.items.length > 0) {
        await this.saveMessagesFor(owner, channelId, data.items, true);
        changed = true;
        const last = data.items[data.items.length - 1];
        if (last.updated_at) {
          cursor = { updatedAt: last.updated_at, id: last.id };
          await this.moveCursor(owner, channelId, cursor);
        }
      }
      if (!data.hasMore) {
        return changed;
      }
    }
    // Too much changed while the device was away: read the channel again from its latest messages.
    await this.cache.commit(owner, async () => {
      await this.store.clearChatMessages(owner.userId, channelId);
      await this.store.setChatCursor(owner.userId, channelId, null);
    });
    await this.fill(owner, channelId);
    return true;
  }

  /** The first reading of a channel: its latest messages (up to the window), and where the catch-ups start. */
  private async fill(owner: CopyOwner, channelId: string): Promise<boolean> {
    const first = await this.api.messages(channelId, { limit: PAGE, with_cursor: true });
    if (first.error !== null || first.data === null) {
      if (first.error?.status === 403 || first.error?.status === 404) {
        await this.dropChannel(owner, channelId);
        return true;
      }
      return false;
    }
    let items = first.data.items;
    let more = first.data.hasMore;
    while (more && items.length < this.config.maxMessagesPerChannel) {
      const older = await this.api.messages(channelId, { before: items[0].id, limit: PAGE });
      if (older.error !== null || older.data === null) {
        break;
      }
      items = [...older.data.items, ...items];
      more = older.data.hasMore;
    }
    await this.saveMessagesFor(owner, channelId, items, false);
    const from = first.data.cursor;
    await this.moveCursor(owner, channelId, from ? { updatedAt: from.updated_at ?? EMPTY_CURSOR.updatedAt, id: from.id } : EMPTY_CURSOR);
    return true;
  }

  private async saveMessagesFor(owner: CopyOwner, channelId: string, messages: readonly ChatMessage[], bumpReplies: boolean): Promise<void> {
    await this.cache.commit(owner, async () => {
      await this.store.putChatMessages(owner.userId, channelId, messages, { ...this.window(), bumpReplies });
    });
  }

  private async moveCursor(owner: CopyOwner, channelId: string, cursor: ChatCursor | null): Promise<void> {
    await this.cache.commit(owner, async () => {
      await this.store.setChatCursor(owner.userId, channelId, cursor);
    });
  }

  /** A channel the account no longer belongs to: it goes with its messages. */
  private async dropChannel(owner: CopyOwner, channelId: string): Promise<void> {
    const kept = (await this.store.listChatChannels(owner.userId).catch(() => [])).map((record) => record.channel).filter((channel) => channel.id !== channelId);
    await this.replaceChannels(owner, kept);
  }
}
