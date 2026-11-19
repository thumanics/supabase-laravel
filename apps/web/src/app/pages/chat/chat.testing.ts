import { signal } from '@angular/core';
import { Subject } from 'rxjs';
import type { ChatQueueEntry } from '../../core/offline/chat-offline-model';
import { ChatChannel, ChatMember, ChatMessage } from './chat.models';

/** Fixtures and fakes shared by the chat specs. */

export const channel = (overrides: Partial<ChatChannel> = {}): ChatChannel => ({
  id: 'c1',
  type: 'public',
  name: 'general',
  topic: null,
  created_by: 1,
  role: 'member',
  is_member: true,
  member_count: 2,
  unread_count: 0,
  peer: null,
  last_message: null,
  last_message_at: null,
  created_at: '2026-11-13T09:00:00+00:00',
  ...overrides
});

export const message = (overrides: Partial<ChatMessage> = {}): ChatMessage => ({
  id: '0190a000-0000-7000-8000-000000000001',
  channel_id: 'c1',
  user_id: 2,
  author: { id: 2, first_name: 'Bob', last_name: 'Martin' },
  parent_id: null,
  body: 'hello',
  attachments: [],
  mentions: [],
  reactions: {},
  reply_count: 0,
  last_reply_at: null,
  edited_at: null,
  pinned_at: null,
  pinned_by: null,
  deleted_at: null,
  created_at: '2026-11-13T10:00:00+00:00',
  ...overrides
});

export const member = (overrides: Partial<ChatMember> = {}): ChatMember => ({
  user_id: 2,
  role: 'member',
  first_name: 'Bob',
  last_name: 'Martin',
  active: true,
  joined_at: '2026-11-13T09:00:00+00:00',
  ...overrides
});

/** Ids that sort like the order they were created in (as UUID v7 do). */
export const messageId = (index: number): string => `0190a000-0000-7000-8000-${String(index).padStart(12, '0')}`;

/** One fake realtime channel: `on()` hands out a Subject per (type, table or event). */
export class FakeRealtimeChannel {
  readonly streams = new Map<string, Subject<unknown>>();
  readonly sent: Array<{ type: string; event: string; payload?: unknown }> = [];

  constructor(readonly topic: string) {}

  on(type: string, filter: { table?: string; event?: string }): Subject<unknown> {
    const key = `${type}:${filter.table ?? filter.event ?? ''}`;
    let stream = this.streams.get(key);
    if (!stream) {
      stream = new Subject<unknown>();
      this.streams.set(key, stream);
    }
    return stream;
  }

  send(sent: { type: string; event: string; payload?: unknown }): Promise<{ data: 'ok'; error: null }> {
    this.sent.push(sent);
    return Promise.resolve({ data: 'ok', error: null });
  }

  emit(key: string, value: unknown): void {
    this.streams.get(key)?.next(value);
  }
}

/** Stand-in for the RealtimeClient: channels by topic, a settable user id. */
export class FakeRealtimeClient {
  readonly channels = new Map<string, FakeRealtimeChannel>();
  readonly userId = signal<number | string | null>(1);

  channel(topic: string): FakeRealtimeChannel {
    let existing = this.channels.get(topic);
    if (!existing) {
      existing = new FakeRealtimeChannel(topic);
      this.channels.set(topic, existing);
    }
    return existing;
  }
}

/** Stand-in for the ChatOfflineService in the specs that are not about the offline chat (nothing kept, nothing queued). */
export function fakeChatOffline() {
  let id = 0;
  return {
    entries: signal<ChatQueueEntry[]>([]),
    version: signal(0),
    applied: new Subject<ChatMessage>(),
    newId: () => `0190b000-0000-7000-8000-${String(++id).padStart(12, '0')}`,
    remember: () => Promise.resolve(),
    saveChannels: () => Promise.resolve([] as string[]),
    localChannels: () => Promise.resolve([] as ChatChannel[]),
    saveMessages: () => Promise.resolve(),
    localMessages: () => Promise.resolve([] as ChatMessage[]),
    queueSend: (args: { id: string; draft: { body: string | null } }): Promise<{ id: string } | null> => Promise.resolve({ id: args.id }),
    queueEdit: (_args: unknown): Promise<'merged' | 'queued' | 'none'> => Promise.resolve('queued'),
    queueDelete: (_args: unknown): Promise<'dropped' | 'queued' | 'none'> => Promise.resolve('queued'),
    queueRead: (_args: unknown): Promise<void> => Promise.resolve(),
    retry: () => Promise.resolve(true),
    discard: () => Promise.resolve(true)
  };
}
