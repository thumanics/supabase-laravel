import { Injectable, Injector, OnDestroy, computed, effect, inject, signal, untracked } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { Subscription } from 'rxjs';
import { AuthClient } from '../../core/auth-client';
import { ChatDraft, overlayMessages } from '../../core/offline/chat-offline-model';
import { ChatOfflineService } from '../../core/offline/chat-offline.service';
import { ConnectivityService } from '../../core/offline/connectivity.service';
import { isOfflineFailure } from '../../core/offline/offline-errors';
import { PostgresChangesPayload, RealtimeChannel, RealtimeClient } from '../../core/realtime-client';
import { OpsError } from '../studio/ops/ops-http';
import { ChatApiService } from './chat-api.service';
import { ChatFilesService } from './chat-files.service';
import { ChatPhoenixService } from './chat-phoenix.service';
import {
  CHAT_LOBBY_ROOM,
  ChatAttachment,
  ChatChannel,
  ChatMember,
  ChatMemberRecord,
  ChatMessage,
  ChatMessageInput,
  ChatMessageRecord,
  ChatProfile,
  channelTitle,
  chatRoom,
  compareIds
} from './chat.models';

/** How long a "is typing" signal is shown without a new one. */
export const TYPING_TTL_MS = 5000;
/** At most one "is typing" signal sent per this delay. */
export const TYPING_THROTTLE_MS = 3000;

const PAGE_SIZE = 50;

export type ChatPanel = 'thread' | 'pins' | 'search' | 'members';

/**
 * State of the chat screen, one instance per visit of /index/chat.
 *
 * Everything realtime comes from the platform bricks through the
 * RealtimeClient:
 * - `postgres_changes` of chat_messages and chat_members: the API re-reads
 *   each change under the row policies of every subscriber, so what arrives
 *   here is what this account may read. A deletion is an UPDATE (soft
 *   delete), a reaction or a reply count too.
 * - the presence room `chat-{channel}` of the open channel carries the
 *   "is typing" signal; the room `chat-lobby` tells who is online.
 *
 * The broadcast rows carry no author name: names come from the members of
 * the open channel and from the messages the API returned.
 */
@Injectable()
export class ChatStore implements OnDestroy {
  private readonly api = inject(ChatApiService);
  private readonly realtime = inject(RealtimeClient);
  private readonly injector = inject(Injector);
  private readonly phoenix = inject(ChatPhoenixService);
  private readonly offline = inject(ChatOfflineService);
  private readonly connectivity = inject(ConnectivityService);

  /** The rooms of the Phoenix server follow the channels of the account. */
  private readonly rooms = effect(() => {
    const ids = this.channels()
      .filter((channel) => channel.is_member)
      .map((channel) => channel.id);
    untracked(() => this.phoenix.sync(ids));
  });

  /** A catch-up (or a settled queue) changed the copy kept on the device: what is shown follows it. */
  private readonly copyWatcher = effect(() => {
    const version = this.offline.version();
    untracked(() => {
      if (version > 0 && this.started) {
        void this.reloadFromCopy();
      }
    });
  });

  private readonly profiles = new Map<number, ChatProfile>();
  private readonly subscriptions = new Subscription();
  private roomSubscription: Subscription | null = null;
  private room: RealtimeChannel | null = null;
  private typingTimer: ReturnType<typeof setInterval> | null = null;
  private lastTypingSentAt = 0;
  private reloadTimer: ReturnType<typeof setTimeout> | null = null;
  private started = false;

  readonly channels = signal<ChatChannel[]>([]);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);

  readonly activeId = signal<string | null>(null);
  readonly active = computed(() => this.channels().find((channel) => channel.id === this.activeId()) ?? null);
  /** What the server (or, offline, the copy kept on the device) holds of the top-level messages of the open channel. */
  private readonly stored = signal<ChatMessage[]>([]);
  /**
   * Top-level messages of the open channel, oldest first: what is stored, with what still waits to be sent laid over
   * it (a message written without a network is there at once, `local.state` says it is pending or not sent).
   */
  readonly messages = computed(() => {
    const id = this.activeId();
    return id === null ? [] : overlayMessages(this.stored(), this.offline.entries(), id, null);
  });
  /** The device has no network: what is shown comes from the copy kept on it. */
  readonly offlineMode = this.connectivity.offline;
  /** The reader asked for messages older than the ones kept on the device, and there is no network. */
  readonly olderNeedsNetwork = signal(false);
  readonly hasMore = signal(false);
  readonly loadingMessages = signal(false);
  readonly members = signal<ChatMember[]>([]);

  /** The open thread: its first message and the replies. */
  readonly threadRoot = signal<ChatMessage | null>(null);
  private readonly storedReplies = signal<ChatMessage[]>([]);
  readonly replies = computed(() => {
    const root = this.threadRoot();
    return root === null ? [] : overlayMessages(this.storedReplies(), this.offline.entries(), root.channel_id, root.id);
  });
  /** What the right panel shows, if anything. */
  readonly panel = signal<ChatPanel | null>(null);

  /** Pinned messages of the open channel, the last pinned first. */
  readonly pinned = signal<ChatMessage[]>([]);

  /** Message the conversation scrolls to and flashes; `n` tells two requests for the same one apart. */
  readonly focus = signal<{ id: string; n: number } | null>(null);
  /** Messages found by the last search, newest first, and the one being shown. */
  readonly hits = signal<string[]>([]);
  readonly hitIndex = signal(0);
  /** storage path → object URL of a channel image ('' = it could not be read). */
  private readonly avatars = signal<Record<string, string>>({});
  private readonly avatarLoads = new Set<string>();

  /** The list of conversations (drawer of the screen) is open: the header of a conversation opens it on a phone. */
  readonly drawerOpen = signal(true);
  /** Ids of the accounts connected to the chat right now. */
  readonly online = signal<ReadonlySet<number>>(new Set());
  /** user id → time the "is typing" signal expires. */
  private readonly typing = signal<ReadonlyMap<number, number>>(new Map());
  readonly typingNames = computed(() =>
    [...this.typing().keys()].map((id) => this.nameOf(id)).filter((name): name is string => name !== null)
  );

  readonly totalUnread = computed(() => this.channels().reduce((total, channel) => total + channel.unread_count, 0));

  userId(): number | null {
    const id = this.realtime.userId();
    return id === null ? null : Number(id);
  }

  // ---------------------------------------------------------------------
  // Lifecycle
  // ---------------------------------------------------------------------

  /** Loads the conversations and starts listening. Safe to call twice. */
  async start(): Promise<void> {
    if (!this.started) {
      this.started = true;
      this.listen();
      // Also over the Phoenix server when the API has it on (no-op otherwise).
      void this.phoenix.connect((change) => this.onMessageChange(change));
      // What the server accepted of the queue (a message, an edit, a deletion written offline).
      this.subscriptions.add(this.offline.applied.subscribe((message) => this.applyMessage(message, true)));
    }
    await this.loadChannels();
  }

  ngOnDestroy(): void {
    this.subscriptions.unsubscribe();
    this.phoenix.stop();
    this.leaveRoom();
    if (this.typingTimer !== null) {
      clearInterval(this.typingTimer);
    }
    if (this.reloadTimer !== null) {
      clearTimeout(this.reloadTimer);
    }
  }

  async loadChannels(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.channels();
    this.loading.set(false);
    if (data) {
      this.error.set(null);
      data.forEach((channel) => this.remember(channel.peer));
      this.channels.set(data);
      // The copy of the device follows (and forgets the channels the account left): it is what an offline visit shows.
      void this.offline.remember().then(() => this.offline.saveChannels(data));
      return;
    }
    if (isOfflineFailure(error)) {
      const kept = await this.offline.localChannels();
      if (kept.length > 0) {
        kept.forEach((channel) => this.remember(channel.peer));
        this.channels.set(this.sortChannels(kept));
        this.error.set(null);
        return;
      }
    }
    this.error.set(error);
  }

  /**
   * The copy on the device was brought up to date by a catch-up (the channels the account still belongs to, the
   * messages written or changed meanwhile): the list, the open conversation and its thread take it in. Messages
   * already shown stay (the copy is merged by id); a channel the account left is closed.
   */
  private async reloadFromCopy(): Promise<void> {
    const kept = await this.offline.localChannels();
    if (kept.length === 0) {
      await this.loadChannels();
      return;
    }
    const active = this.activeId();
    const wasMember = this.active()?.is_member === true;
    this.channels.set(this.sortChannels(kept));
    if (active === null) {
      return;
    }
    if (!kept.some((channel) => channel.id === active)) {
      if (wasMember) {
        void this.open(null);
      }
      return;
    }
    const local = await this.offline.localMessages(active);
    if (this.activeId() !== active) {
      return;
    }
    this.stored.update((messages) => this.merge(messages, local.filter((message) => message.parent_id === null)));
    const root = this.threadRoot();
    if (root !== null) {
      this.storedReplies.update((replies) => this.merge(replies, local.filter((message) => message.parent_id === root.id)));
    }
  }

  // ---------------------------------------------------------------------
  // Open channel
  // ---------------------------------------------------------------------

  /** Opens a channel: its latest messages, its members, its typing room. */
  async open(channelId: string | null): Promise<void> {
    if (channelId === this.activeId()) {
      return;
    }
    this.leaveRoom();
    this.activeId.set(channelId);
    this.stored.set([]);
    this.members.set([]);
    this.hasMore.set(false);
    this.closePanel();
    this.pinned.set([]);
    this.clearHits();
    this.focus.set(null);
    this.typing.set(new Map());

    if (channelId === null) {
      return;
    }

    if (!this.channels().some((channel) => channel.id === channelId)) {
      // A public channel reached by its link, not joined yet.
      const { data } = await this.api.channel(channelId);
      if (data && this.activeId() === channelId) {
        this.upsertChannel(data);
      }
    }

    if (this.active()?.is_member) {
      this.joinRoom(channelId);
      await Promise.all([this.loadLatest(channelId), this.loadMembers(channelId), this.loadPins(channelId)]);
    }
  }

  private async loadLatest(channelId: string): Promise<void> {
    this.loadingMessages.set(true);
    this.olderNeedsNetwork.set(false);
    const { data, error } = await this.api.messages(channelId, { limit: PAGE_SIZE });
    if (this.activeId() !== channelId) {
      return;
    }
    if (data) {
      this.loadingMessages.set(false);
      this.error.set(null);
      data.items.forEach((message) => this.remember(message.author));
      this.stored.set(data.items);
      this.hasMore.set(data.hasMore);
      void this.offline.saveMessages(channelId, data.items);
      void this.markRead();
      return;
    }
    if (isOfflineFailure(error)) {
      // No network: the recent messages kept on the device (older ones need it).
      const kept = (await this.offline.localMessages(channelId)).filter((message) => message.parent_id === null);
      if (this.activeId() !== channelId) {
        return;
      }
      this.loadingMessages.set(false);
      if (kept.length > 0 || this.channels().some((channel) => channel.id === channelId)) {
        kept.forEach((message) => this.remember(message.author));
        this.error.set(null);
        this.stored.set(kept.slice(-PAGE_SIZE));
        this.hasMore.set(kept.length > PAGE_SIZE);
        this.olderNeedsNetwork.set(kept.length <= PAGE_SIZE);
        void this.markRead();
        return;
      }
    }
    this.loadingMessages.set(false);
    this.error.set(error);
  }

  /** The page of history before the oldest message shown. */
  async loadOlder(): Promise<void> {
    const channelId = this.activeId();
    const oldest = this.stored()[0];
    if (channelId === null || !oldest || !this.hasMore() || this.loadingMessages()) {
      return;
    }
    this.loadingMessages.set(true);
    const { data, error } = await this.api.messages(channelId, { before: oldest.id, limit: PAGE_SIZE });
    if (this.activeId() !== channelId) {
      return;
    }
    if (data) {
      this.loadingMessages.set(false);
      data.items.forEach((message) => this.remember(message.author));
      this.stored.update((messages) => this.merge(messages, data.items));
      this.hasMore.set(data.hasMore);
      void this.offline.saveMessages(channelId, data.items);
      return;
    }
    if (isOfflineFailure(error)) {
      // What the device kept before the oldest message shown; beyond it, the network is needed.
      const older = (await this.offline.localMessages(channelId)).filter((message) => message.parent_id === null && compareIds(message.id, oldest.id) < 0);
      if (this.activeId() !== channelId) {
        return;
      }
      const page = older.slice(-PAGE_SIZE);
      this.stored.update((messages) => this.merge(messages, page));
      this.hasMore.set(older.length > page.length);
      this.olderNeedsNetwork.set(older.length <= page.length);
    }
    this.loadingMessages.set(false);
  }

  /** Reads the pinned messages of the channel (also those older than what is loaded). */
  async loadPins(channelId = this.activeId()): Promise<void> {
    if (channelId === null) {
      return;
    }
    const { data, error } = await this.api.pins(channelId);
    if (data && this.activeId() === channelId) {
      this.pinned.set(this.sortPins(data.filter((message) => message.deleted_at === null)));
    } else if (isOfflineFailure(error) && this.activeId() === channelId) {
      const kept = await this.offline.localMessages(channelId);
      this.pinned.set(this.sortPins(kept.filter((message) => message.pinned_at != null && message.deleted_at === null)));
    }
  }

  /** Loads the older pages until the first message (the gallery shows the whole history). */
  async loadWholeHistory(maxPages = 40): Promise<void> {
    for (let page = 0; page < maxPages && this.hasMore(); page++) {
      const before = this.stored().length;
      await this.loadOlder();
      if (this.stored().length === before) {
        break;
      }
    }
  }

  private sortPins(messages: ChatMessage[]): ChatMessage[] {
    return [...messages].sort((a, b) => (b.pinned_at ?? '').localeCompare(a.pinned_at ?? ''));
  }

  /** A pin, an unpin, an edit or a deletion seen on a message: keep the pinned list true. */
  private syncPin(message: ChatMessage): void {
    const others = this.pinned().filter((pin) => pin.id !== message.id);
    const keep = message.pinned_at != null && message.deleted_at == null;
    if (keep || others.length !== this.pinned().length) {
      this.pinned.set(this.sortPins(keep ? [...others, message] : others));
    }
  }

  async loadMembers(channelId = this.activeId()): Promise<void> {
    if (channelId === null) {
      return;
    }
    const { data } = await this.api.members(channelId);
    if (data && this.activeId() === channelId) {
      data.forEach((member) => this.remember({ id: member.user_id, first_name: member.first_name, last_name: member.last_name }));
      this.members.set(data);
      // Names learnt late: give them to the messages that arrived without.
      this.stored.update((messages) => messages.map((message) => this.withAuthor(message)));
      this.storedReplies.update((messages) => messages.map((message) => this.withAuthor(message)));
    }
  }

  /** Marks the open channel read up to its latest message. */
  async markRead(): Promise<void> {
    const channel = this.active();
    if (!channel || !channel.is_member) {
      return;
    }
    if (channel.unread_count > 0) {
      this.patchChannel(channel.id, { unread_count: 0 });
    }
    // The latest message the server gave: what a marker queued without a network points at.
    const latest = [...this.stored()].reverse().find((message) => message.local === undefined);
    if (!this.connectivity.offline()) {
      const { error } = await this.api.markRead(channel.id);
      if (!isOfflineFailure(error)) {
        return;
      }
    }
    if (latest) {
      await this.offline.queueRead({ channelId: channel.id, channelName: channelTitle(channel), messageId: latest.id });
    }
  }

  // ---------------------------------------------------------------------
  // Messages
  // ---------------------------------------------------------------------

  async send(input: ChatMessageInput): Promise<OpsError | null> {
    const channel = this.active();
    return channel === null ? null : this.post(channel, input);
  }

  /**
   * Sends a message with a client id chosen here. Online it goes at once; when the server cannot be reached (or there
   * is no network) it waits in the queue under the SAME client id: the server remembers it, so a message whose answer
   * was lost is found again, never posted twice (the id of the message itself is made by the server). An answer of the server that REFUSES the message (not a network failure) is
   * returned and nothing is queued.
   */
  private async post(channel: ChatChannel, input: ChatMessageInput): Promise<OpsError | null> {
    const id = this.offline.newId();
    if (!this.connectivity.offline()) {
      const { data, error } = await this.api.send(channel.id, { ...input, client_id: id, ...(input.attachments ? { attachments: input.attachments.map(({ bucket, path, name }) => ({ bucket, path, name })) } : {}) });
      if (data) {
        // The realtime copy of this message is merged by id and by client id: no duplicate.
        this.applyMessage(data, true);
        void this.offline.saveMessages(channel.id, [data]);
        return null;
      }
      if (!isOfflineFailure(error)) {
        return error;
      }
    }
    const kept = await this.offline.queueSend({ id, channelId: channel.id, channelName: channelTitle(channel), draft: this.draftOf(input) });
    return kept === null ? new OpsError(this.say('chat.offline.not_kept', 'The message could not be kept on this device.'), 0, 'offline') : null;
  }

  async edit(message: ChatMessage, body: string): Promise<OpsError | null> {
    // A message that was never sent has no server copy to change: its text changes in the queue.
    if (message.local === undefined && !this.connectivity.offline()) {
      const result = await this.api.edit(message.id, body);
      if (!isOfflineFailure(result.error)) {
        return this.apply(result);
      }
    }
    await this.offline.queueEdit({ channelId: message.channel_id, channelName: this.nameOfChannel(message.channel_id), messageId: message.id, body, mentions: message.mentions });
    return null;
  }

  async remove(message: ChatMessage): Promise<OpsError | null> {
    if (message.local === undefined && !this.connectivity.offline()) {
      const result = await this.api.remove(message.id);
      if (!isOfflineFailure(result.error)) {
        return this.apply(result);
      }
    }
    await this.offline.queueDelete({ channelId: message.channel_id, channelName: this.nameOfChannel(message.channel_id), messageId: message.id });
    return null;
  }

  async react(message: ChatMessage, emoji: string): Promise<OpsError | null> {
    return this.onlineOnly(() => this.api.react(message.id, emoji));
  }

  async pin(message: ChatMessage, pinned: boolean): Promise<OpsError | null> {
    return this.onlineOnly(() => this.api.pin(message.id, pinned));
  }

  /** Reactions and pins are not queued: they say what they need instead of failing with a network error. */
  private async onlineOnly(call: () => Promise<{ data: ChatMessage | null; error: OpsError | null }>): Promise<OpsError | null> {
    if (this.connectivity.offline()) {
      return new OpsError(this.say('chat.offline.online_only', 'This needs the network.'), 0, 'offline');
    }
    return this.apply(await call());
  }

  /** The message as the queue shows it before the server has it. */
  private draftOf(input: ChatMessageInput): ChatDraft {
    const quoted = input.reply_to_id ? [...this.stored(), ...this.storedReplies()].find((message) => message.id === input.reply_to_id) : undefined;
    return {
      body: input.body ?? null,
      parent_id: input.parent_id ?? null,
      reply_to_id: input.reply_to_id ?? null,
      reply_to:
        quoted === undefined
          ? null
          : {
              id: quoted.id,
              user_id: quoted.user_id,
              author: quoted.author,
              body: quoted.deleted_at ? null : (quoted.body ?? '').slice(0, 160),
              has_attachments: quoted.attachments.length > 0,
              deleted: quoted.deleted_at !== null
            },
      attachments: (input.attachments ?? []).map(
        (attachment): ChatAttachment => ({ bucket: attachment.bucket, path: attachment.path, name: attachment.name, size: attachment.size ?? 0, type: attachment.type ?? '' })
      ),
      mentions: input.mentions ?? [],
      author: this.viewer(),
      userId: this.userId()
    };
  }

  /** The signed-in account as the others see it (its own name, for the message it wrote without a network). */
  private viewer(): ChatProfile | null {
    const userId = this.userId();
    if (userId === null) {
      return null;
    }
    const known = this.profiles.get(userId);
    if (known) {
      return known;
    }
    try {
      const user = this.injector.get(AuthClient).user();
      return { id: userId, first_name: user?.first_name ?? null, last_name: user?.last_name ?? null };
    } catch {
      return { id: userId, first_name: null, last_name: null };
    }
  }

  private nameOfChannel(channelId: string): string | null {
    const channel = this.channels().find((candidate) => candidate.id === channelId);
    return channel ? channelTitle(channel) : null;
  }

  private say(key: string, fallback: string): string {
    try {
      const text = this.injector.get(TranslateService).instant(key);
      return text === key ? fallback : text;
    } catch {
      return fallback;
    }
  }

  private apply(result: { data: ChatMessage | null; error: OpsError | null }): OpsError | null {
    if (result.data) {
      this.applyMessage(result.data, false);
    }
    return result.error;
  }

  // ---------------------------------------------------------------------
  // Threads
  // ---------------------------------------------------------------------

  async openThread(root: ChatMessage): Promise<void> {
    this.threadRoot.set(root);
    this.storedReplies.set([]);
    this.panel.set('thread');
    const { data, error } = await this.api.messages(root.channel_id, { thread: root.id, limit: 100 });
    if (data && this.threadRoot()?.id === root.id) {
      data.items.forEach((message) => this.remember(message.author));
      this.storedReplies.update((current) => this.merge(current, data.items));
      void this.offline.saveMessages(root.channel_id, data.items);
    } else if (isOfflineFailure(error) && this.threadRoot()?.id === root.id) {
      const kept = (await this.offline.localMessages(root.channel_id)).filter((message) => message.parent_id === root.id);
      this.storedReplies.update((current) => this.merge(current, kept));
    }
  }

  closeThread(): void {
    this.threadRoot.set(null);
    this.storedReplies.set([]);
    if (this.panel() === 'thread') {
      this.panel.set(null);
    }
  }

  /** Opens a side panel, or closes it when it is already the one shown. */
  togglePanel(panel: Exclude<ChatPanel, 'thread'>): void {
    const next = this.panel() === panel ? null : panel;
    this.threadRoot.set(null);
    this.storedReplies.set([]);
    this.panel.set(next);
  }

  /** Shows a message in the conversation (the first message of its thread for a reply). */
  jumpTo(message: Pick<ChatMessage, 'id' | 'parent_id'>): void {
    this.focus.set({ id: message.parent_id ?? message.id, n: (this.focus()?.n ?? 0) + 1 });
  }

  /** Keeps what a search found, to walk through it from the conversation. */
  setHits(messages: ChatMessage[]): void {
    const ids = [...new Set(messages.map((message) => message.parent_id ?? message.id))].sort((a, b) => compareIds(b, a));
    this.hits.set(ids);
    this.hitIndex.set(0);
    if (ids.length > 0) {
      this.jumpTo({ id: ids[0], parent_id: null });
    }
  }

  /** +1 = the older result, -1 = the newer one. */
  stepHit(delta: number): void {
    const index = this.hitIndex() + delta;
    const id = this.hits()[index];
    if (id !== undefined) {
      this.hitIndex.set(index);
      this.jumpTo({ id, parent_id: null });
    }
  }

  clearHits(): void {
    this.hits.set([]);
    this.hitIndex.set(0);
  }

  /** Object URL of the image of a channel, once read; null meanwhile and when it has none. */
  avatarUrl(channel: Pick<ChatChannel, 'avatar_path'> | null | undefined): string | null {
    const path = channel?.avatar_path;
    if (!path) {
      return null;
    }
    const known = this.avatars()[path];
    if (known === undefined && !this.avatarLoads.has(path)) {
      this.avatarLoads.add(path);
      void this.injector
        .get(ChatFilesService)
        .objectUrl(path, 128)
        .then((url) => this.avatars.update((urls) => ({ ...urls, [path]: url ?? '' })));
    }
    return known ? known : null;
  }

  closePanel(): void {
    this.threadRoot.set(null);
    this.storedReplies.set([]);
    this.panel.set(null);
  }

  /** Replies in the open thread. */
  async sendReply(input: ChatMessageInput): Promise<OpsError | null> {
    const root = this.threadRoot();
    if (root === null) {
      return null;
    }
    const channel = this.channels().find((candidate) => candidate.id === root.channel_id);
    return channel === undefined ? null : this.post(channel, { ...input, parent_id: root.id });
  }

  // ---------------------------------------------------------------------
  // Typing
  // ---------------------------------------------------------------------

  /** Tells the room the user is typing, at most once per TYPING_THROTTLE_MS. */
  notifyTyping(now = Date.now()): void {
    if (this.room === null || now - this.lastTypingSentAt < TYPING_THROTTLE_MS) {
      return;
    }
    this.lastTypingSentAt = now;
    void this.room.send({ type: 'broadcast', event: 'typing', payload: {} });
  }

  // ---------------------------------------------------------------------
  // Channel list
  // ---------------------------------------------------------------------

  upsertChannel(channel: ChatChannel): void {
    this.remember(channel.peer);
    this.channels.update((channels) =>
      channels.some((existing) => existing.id === channel.id)
        ? channels.map((existing) => (existing.id === channel.id ? channel : existing))
        : [channel, ...channels]
    );
  }

  removeChannel(channelId: string): void {
    this.channels.update((channels) => channels.filter((channel) => channel.id !== channelId));
    if (this.activeId() === channelId) {
      void this.open(null);
    }
  }

  nameOf(userId: number | null): string | null {
    const profile = userId === null ? undefined : this.profiles.get(userId);
    const name = `${profile?.first_name ?? ''} ${profile?.last_name ?? ''}`.trim();
    return name === '' ? null : name;
  }

  // ---------------------------------------------------------------------
  // Realtime
  // ---------------------------------------------------------------------

  private listen(): void {
    const changes = this.realtime.channel('chat-changes');

    this.subscriptions.add(
      changes
        .on<ChatMessageRecord>('postgres_changes', { table: 'chat_messages' })
        .subscribe((change) => this.onMessageChange(change))
    );
    this.subscriptions.add(
      changes
        .on<ChatMemberRecord>('postgres_changes', { table: 'chat_members' })
        .subscribe((change) => this.onMemberChange(change))
    );

    const lobby = this.realtime.channel(CHAT_LOBBY_ROOM);
    this.subscriptions.add(
      lobby.on('presence', { event: 'sync' }).subscribe((state) => {
        this.online.set(new Set(Object.keys(state).map(Number)));
      })
    );

    this.typingTimer = setInterval(() => this.expireTyping(), 1000);
  }

  private joinRoom(channelId: string): void {
    this.room = this.realtime.channel(chatRoom(channelId));
    this.roomSubscription = this.room.on('broadcast', { event: 'typing' }).subscribe((message) => {
      const from = message.from === null ? null : Number(message.from);
      if (from !== null && from !== this.userId()) {
        this.typing.update((typing) => new Map(typing).set(from, Date.now() + TYPING_TTL_MS));
      }
    });
  }

  private leaveRoom(): void {
    this.roomSubscription?.unsubscribe();
    this.roomSubscription = null;
    this.room = null;
    this.lastTypingSentAt = 0;
  }

  private expireTyping(now = Date.now()): void {
    const typing = this.typing();
    if ([...typing.values()].some((expiry) => expiry <= now)) {
      this.typing.set(new Map([...typing].filter(([, expiry]) => expiry > now)));
    }
  }

  /** @internal A row of chat_messages was inserted or updated. */
  onMessageChange(change: PostgresChangesPayload<ChatMessageRecord>): void {
    const record = change.record;
    if (!record || typeof record.id !== 'string') {
      return;
    }
    const message = this.withAuthor({
      id: record.id,
      client_id: record.client_id ?? null,
      channel_id: record.channel_id,
      user_id: record.user_id,
      author: null,
      parent_id: record.parent_id ?? null,
      body: record.body ?? null,
      attachments: record.attachments ?? [],
      mentions: record.mentions ?? [],
      reactions: record.reactions ?? {},
      reply_count: record.reply_count ?? 0,
      last_reply_at: record.last_reply_at ?? null,
      edited_at: record.edited_at ?? null,
      pinned_at: record.pinned_at ?? null,
      pinned_by: record.pinned_by ?? null,
      deleted_at: record.deleted_at ?? null,
      created_at: record.created_at ?? null
    });

    if (message.user_id !== null) {
      // Whoever writes is no longer "typing".
      this.typing.update((typing) => {
        if (!typing.has(message.user_id as number)) {
          return typing;
        }
        const next = new Map(typing);
        next.delete(message.user_id as number);
        return next;
      });
    }

    this.applyMessage(message, change.type === 'INSERT');
    // What the realtime stream brings is kept for an offline visit too.
    void this.offline.saveMessages(message.channel_id, [message]);
  }

  /** @internal A row of chat_members was inserted, updated or deleted. */
  onMemberChange(change: PostgresChangesPayload<ChatMemberRecord>): void {
    const record = change.record;
    if (change.type === 'DELETE' || !record) {
      // A deletion only carries the id of the membership: refresh.
      this.scheduleReload();
      return;
    }
    if (record.user_id === this.userId()) {
      // Invited somewhere, or my role changed.
      this.scheduleReload();
    } else if (this.channels().some((channel) => channel.id === record.channel_id) && change.type === 'INSERT') {
      this.patchChannel(record.channel_id, (channel) => ({ member_count: channel.member_count + 1 }));
    }
    if (record.channel_id === this.activeId()) {
      void this.loadMembers();
    }
  }

  private scheduleReload(): void {
    if (this.reloadTimer !== null) {
      clearTimeout(this.reloadTimer);
    }
    this.reloadTimer = setTimeout(() => {
      this.reloadTimer = null;
      void this.loadChannels().then(() => {
        const active = this.activeId();
        if (active !== null && !this.channels().some((channel) => channel.id === active)) {
          // Removed from the open channel.
          void this.open(null);
        } else {
          void this.loadMembers();
        }
      });
    }, 300);
  }

  /**
   * Puts a message (from the API or from the realtime stream) where it
   * belongs: the open channel, the open thread, the conversation list.
   */
  private applyMessage(message: ChatMessage, isNew: boolean): void {
    const known = this.channels().some((channel) => channel.id === message.channel_id);
    if (!known) {
      if (isNew) {
        this.scheduleReload();
      }
      return;
    }

    const mine = message.user_id === this.userId();
    const isActive = message.channel_id === this.activeId();
    let added = false;

    if (isActive) {
      const current = this.stored().find((existing) => existing.id === message.id);
      this.syncPin(current ? { ...current, ...message, author: message.author ?? current.author } : message);
    }

    if (isActive && message.parent_id === null) {
      const before = this.stored().length;
      const present = this.stored().some((existing) => this.sameMessage(existing, message));
      if (present || isNew) {
        this.stored.update((messages) => this.merge(messages, [message]));
      }
      added = this.stored().length > before;
      if (this.threadRoot()?.id === message.id) {
        this.threadRoot.set(this.stored().find((existing) => existing.id === message.id) ?? message);
      }
    }

    if (message.parent_id !== null && this.threadRoot()?.id === message.parent_id) {
      const present = this.storedReplies().some((existing) => this.sameMessage(existing, message));
      if (present || isNew) {
        this.storedReplies.update((replies) => this.merge(replies, [message]));
      }
    }

    if (message.parent_id === null) {
      this.patchChannel(message.channel_id, (channel) => {
        const last = channel.last_message;
        const isLatest = last === null || compareIds(message.id, last.id) >= 0;
        const firstSight = isNew && (last === null || compareIds(message.id, last.id) > 0);
        return {
          ...(isLatest
            ? {
                last_message: {
                  id: message.id,
                  user_id: message.user_id,
                  body: message.deleted_at ? null : message.body,
                  has_attachments: message.attachments.length > 0,
                  deleted: message.deleted_at !== null,
                  created_at: message.created_at
                },
                last_message_at: message.created_at
              }
            : {}),
          ...(firstSight && !mine && !isActive ? { unread_count: channel.unread_count + 1 } : {})
        };
      });
      if (isNew) {
        this.channels.update((channels) => this.sortChannels(channels));
      }
    }

    if (added && !mine && isActive) {
      void this.api.markRead(message.channel_id);
    }
  }

  // ---------------------------------------------------------------------
  // Helpers
  // ---------------------------------------------------------------------

  /** The same message: the same id, or the one a device knew under its client id before the server named it. */
  private sameMessage(existing: ChatMessage, message: ChatMessage): boolean {
    return existing.id === message.id || (!!message.client_id && existing.user_id === message.user_id && ((existing.id === message.client_id && !!existing.local) || existing.client_id === message.client_id));
  }

  /** Merges by id, then by client id (the newer copy wins) and keeps the list oldest first. */
  private merge(current: ChatMessage[], incoming: ChatMessage[]): ChatMessage[] {
    const byId = new Map(current.map((message) => [message.id, message]));
    incoming.forEach((message) => {
      let existing = byId.get(message.id);
      if (existing === undefined && message.client_id) {
        // The same message known under another id (a copy made while it waited under its client id).
        // Same author only, and a bare client id only on a pending copy: another member could pick the same value.
        const twin = [...byId.values()].find((candidate) => candidate.user_id === message.user_id
          && ((candidate.id === message.client_id && !!candidate.local) || candidate.client_id === message.client_id));
        if (twin !== undefined) {
          byId.delete(twin.id);
          existing = twin;
        }
      }
      byId.set(message.id, existing ? { ...existing, ...message, author: message.author ?? existing.author } : message);
    });
    return [...byId.values()].sort((a, b) => compareIds(a.id, b.id));
  }

  private patchChannel(channelId: string, patch: Partial<ChatChannel> | ((channel: ChatChannel) => Partial<ChatChannel>)): void {
    this.channels.update((channels) =>
      channels.map((channel) =>
        channel.id === channelId ? { ...channel, ...(typeof patch === 'function' ? patch(channel) : patch) } : channel
      )
    );
  }

  private sortChannels(channels: ChatChannel[]): ChatChannel[] {
    const time = (channel: ChatChannel): string => channel.last_message?.id ?? '';
    return [...channels].sort((a, b) => compareIds(time(b), time(a)));
  }

  private remember(profile: ChatProfile | null | undefined): void {
    if (profile && typeof profile.id === 'number') {
      this.profiles.set(profile.id, profile);
    }
  }

  private withAuthor(message: ChatMessage): ChatMessage {
    if (message.author !== null || message.user_id === null) {
      return message;
    }
    return { ...message, author: this.profiles.get(message.user_id) ?? null };
  }
}
