import { Injectable, Injector, OnDestroy, computed, effect, inject, signal, untracked } from '@angular/core';
import { Subscription } from 'rxjs';
import { PostgresChangesPayload, RealtimeChannel, RealtimeClient } from '../../core/realtime-client';
import { OpsError } from '../studio/ops/ops-http';
import { ChatApiService } from './chat-api.service';
import { ChatFilesService } from './chat-files.service';
import { ChatPhoenixService } from './chat-phoenix.service';
import {
  CHAT_LOBBY_ROOM,
  ChatChannel,
  ChatMember,
  ChatMemberRecord,
  ChatMessage,
  ChatMessageInput,
  ChatMessageRecord,
  ChatProfile,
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

  /** The rooms of the Phoenix server follow the channels of the account. */
  private readonly rooms = effect(() => {
    const ids = this.channels()
      .filter((channel) => channel.is_member)
      .map((channel) => channel.id);
    untracked(() => this.phoenix.sync(ids));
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
  /** Top-level messages of the open channel, oldest first. */
  readonly messages = signal<ChatMessage[]>([]);
  readonly hasMore = signal(false);
  readonly loadingMessages = signal(false);
  readonly members = signal<ChatMember[]>([]);

  /** The open thread: its first message and the replies. */
  readonly threadRoot = signal<ChatMessage | null>(null);
  readonly replies = signal<ChatMessage[]>([]);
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
    this.error.set(error);
    if (data) {
      data.forEach((channel) => this.remember(channel.peer));
      this.channels.set(data);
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
    this.messages.set([]);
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
    const { data, error } = await this.api.messages(channelId, { limit: PAGE_SIZE });
    if (this.activeId() !== channelId) {
      return;
    }
    this.loadingMessages.set(false);
    this.error.set(error);
    if (data) {
      data.items.forEach((message) => this.remember(message.author));
      this.messages.set(data.items);
      this.hasMore.set(data.hasMore);
      void this.markRead();
    }
  }

  /** The page of history before the oldest message shown. */
  async loadOlder(): Promise<void> {
    const channelId = this.activeId();
    const oldest = this.messages()[0];
    if (channelId === null || !oldest || !this.hasMore() || this.loadingMessages()) {
      return;
    }
    this.loadingMessages.set(true);
    const { data } = await this.api.messages(channelId, { before: oldest.id, limit: PAGE_SIZE });
    if (this.activeId() !== channelId) {
      return;
    }
    this.loadingMessages.set(false);
    if (data) {
      data.items.forEach((message) => this.remember(message.author));
      this.messages.update((messages) => this.merge(messages, data.items));
      this.hasMore.set(data.hasMore);
    }
  }

  /** Reads the pinned messages of the channel (also those older than what is loaded). */
  async loadPins(channelId = this.activeId()): Promise<void> {
    if (channelId === null) {
      return;
    }
    const { data } = await this.api.pins(channelId);
    if (data && this.activeId() === channelId) {
      this.pinned.set(this.sortPins(data.filter((message) => message.deleted_at === null)));
    }
  }

  /** Loads the older pages until the first message (the gallery shows the whole history). */
  async loadWholeHistory(maxPages = 40): Promise<void> {
    for (let page = 0; page < maxPages && this.hasMore(); page++) {
      const before = this.messages().length;
      await this.loadOlder();
      if (this.messages().length === before) {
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
      this.messages.update((messages) => messages.map((message) => this.withAuthor(message)));
      this.replies.update((messages) => messages.map((message) => this.withAuthor(message)));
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
    await this.api.markRead(channel.id);
  }

  // ---------------------------------------------------------------------
  // Messages
  // ---------------------------------------------------------------------

  async send(input: ChatMessageInput): Promise<OpsError | null> {
    const channelId = this.activeId();
    if (channelId === null) {
      return null;
    }
    const { data, error } = await this.api.send(channelId, input);
    if (data) {
      // The realtime copy of this message is merged by id: no duplicate.
      this.applyMessage(data, true);
    }
    return error;
  }

  async edit(message: ChatMessage, body: string): Promise<OpsError | null> {
    return this.apply(await this.api.edit(message.id, body));
  }

  async remove(message: ChatMessage): Promise<OpsError | null> {
    return this.apply(await this.api.remove(message.id));
  }

  async react(message: ChatMessage, emoji: string): Promise<OpsError | null> {
    return this.apply(await this.api.react(message.id, emoji));
  }

  async pin(message: ChatMessage, pinned: boolean): Promise<OpsError | null> {
    return this.apply(await this.api.pin(message.id, pinned));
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
    this.replies.set([]);
    this.panel.set('thread');
    const { data } = await this.api.messages(root.channel_id, { thread: root.id, limit: 100 });
    if (data && this.threadRoot()?.id === root.id) {
      data.items.forEach((message) => this.remember(message.author));
      this.replies.update((current) => this.merge(current, data.items));
    }
  }

  closeThread(): void {
    this.threadRoot.set(null);
    this.replies.set([]);
    if (this.panel() === 'thread') {
      this.panel.set(null);
    }
  }

  /** Opens a side panel, or closes it when it is already the one shown. */
  togglePanel(panel: Exclude<ChatPanel, 'thread'>): void {
    const next = this.panel() === panel ? null : panel;
    this.threadRoot.set(null);
    this.replies.set([]);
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
    this.replies.set([]);
    this.panel.set(null);
  }

  /** Replies in the open thread. */
  async sendReply(input: ChatMessageInput): Promise<OpsError | null> {
    const root = this.threadRoot();
    if (root === null) {
      return null;
    }
    const { data, error } = await this.api.send(root.channel_id, { ...input, parent_id: root.id });
    if (data) {
      this.applyMessage(data, true);
    }
    return error;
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
      const current = this.messages().find((existing) => existing.id === message.id);
      this.syncPin(current ? { ...current, ...message, author: message.author ?? current.author } : message);
    }

    if (isActive && message.parent_id === null) {
      const before = this.messages().length;
      const present = this.messages().some((existing) => existing.id === message.id);
      if (present || isNew) {
        this.messages.update((messages) => this.merge(messages, [message]));
      }
      added = this.messages().length > before;
      if (this.threadRoot()?.id === message.id) {
        this.threadRoot.set(this.messages().find((existing) => existing.id === message.id) ?? message);
      }
    }

    if (message.parent_id !== null && this.threadRoot()?.id === message.parent_id) {
      const present = this.replies().some((existing) => existing.id === message.id);
      if (present || isNew) {
        this.replies.update((replies) => this.merge(replies, [message]));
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

  /** Merges by id (the newer copy wins) and keeps the list oldest first. */
  private merge(current: ChatMessage[], incoming: ChatMessage[]): ChatMessage[] {
    const byId = new Map(current.map((message) => [message.id, message]));
    incoming.forEach((message) => {
      const existing = byId.get(message.id);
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
