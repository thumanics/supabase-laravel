import type { ChatRealtimeSettings } from './chat-phoenix.service';
import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { OPS_API_URL, OpsResult, runOps, toParams } from '../studio/ops/ops-http';
import {
  ChatChannel,
  ChatChannelInput,
  ChatMember,
  ChatMessage,
  ChatMessageInput,
  ChatMessagePage,
  ChatProfile,
  ChatRole
} from './chat.models';

interface Wrapped<T> {
  data: T;
}

interface MessageListing {
  data: ChatMessage[];
  meta?: { has_more?: boolean; cursor?: { updated_at: string | null; id: string } | null };
}

export interface ChatHistoryQuery {
  before?: string;
  after?: string;
  thread?: string;
  limit?: number;
  /** Catch-up: what was written or changed after this instant (and, at that very instant, after `changed_after`). */
  changed_since?: string;
  changed_after?: string;
  /** Also answer where a later catch-up starts. */
  with_cursor?: boolean;
}

const unwrap = <T>(body: Wrapped<T>): T => body.data;

/**
 * HTTP client of /api/chat. Like the studio services it never throws: every
 * call resolves to `{ data, error }`. The interceptors carry the session
 * cookie and the CSRF token; the API decides who may do what (row policies).
 */
@Injectable({ providedIn: 'root' })
export class ChatApiService {
  private readonly http = inject(HttpClient);
  private readonly base = `${inject(OPS_API_URL)}/chat`;

  // ---- Channels ------------------------------------------------------------

  channels(): Promise<OpsResult<ChatChannel[]>> {
    return runOps(this.http.get<Wrapped<ChatChannel[]>>(`${this.base}/channels`), unwrap);
  }

  directory(term = ''): Promise<OpsResult<ChatChannel[]>> {
    return runOps(this.http.get<Wrapped<ChatChannel[]>>(`${this.base}/channels/directory`, { params: toParams({ q: term }) }), unwrap);
  }

  channel(id: string): Promise<OpsResult<ChatChannel>> {
    return runOps(this.http.get<Wrapped<ChatChannel>>(`${this.base}/channels/${id}`), unwrap);
  }

  createChannel(input: ChatChannelInput): Promise<OpsResult<ChatChannel>> {
    return runOps(this.http.post<Wrapped<ChatChannel>>(`${this.base}/channels`, input), unwrap);
  }

  updateChannel(id: string, changes: Partial<Omit<ChatChannelInput, 'members'>>): Promise<OpsResult<ChatChannel>> {
    return runOps(this.http.patch<Wrapped<ChatChannel>>(`${this.base}/channels/${id}`, changes), unwrap);
  }

  deleteChannel(id: string): Promise<OpsResult<null>> {
    return runOps(this.http.delete<null>(`${this.base}/channels/${id}`), () => null);
  }

  openDirect(userId: number): Promise<OpsResult<ChatChannel>> {
    return runOps(this.http.post<Wrapped<ChatChannel>>(`${this.base}/direct`, { user_id: userId }), unwrap);
  }

  /** People picker: active accounts whose name contains the term. */
  users(term = ''): Promise<OpsResult<ChatProfile[]>> {
    return runOps(this.http.get<Wrapped<ChatProfile[]>>(`${this.base}/users`, { params: toParams({ q: term }) }), unwrap);
  }

  // ---- Members -------------------------------------------------------------

  members(channelId: string): Promise<OpsResult<ChatMember[]>> {
    return runOps(this.http.get<Wrapped<ChatMember[]>>(`${this.base}/channels/${channelId}/members`), unwrap);
  }

  addMembers(channelId: string, userIds: number[]): Promise<OpsResult<ChatMember[]>> {
    return runOps(this.http.post<Wrapped<ChatMember[]>>(`${this.base}/channels/${channelId}/members`, { user_ids: userIds }), unwrap);
  }

  setRole(channelId: string, userId: number, role: ChatRole): Promise<OpsResult<ChatMember>> {
    return runOps(this.http.patch<Wrapped<ChatMember>>(`${this.base}/channels/${channelId}/members/${userId}`, { role }), unwrap);
  }

  removeMember(channelId: string, userId: number): Promise<OpsResult<null>> {
    return runOps(this.http.delete<null>(`${this.base}/channels/${channelId}/members/${userId}`), () => null);
  }

  join(channelId: string): Promise<OpsResult<ChatMember>> {
    return runOps(this.http.post<Wrapped<ChatMember>>(`${this.base}/channels/${channelId}/join`, {}), unwrap);
  }

  leave(channelId: string): Promise<OpsResult<null>> {
    return runOps(this.http.post<null>(`${this.base}/channels/${channelId}/leave`, {}), () => null);
  }

  // ---- Messages ------------------------------------------------------------

  messages(channelId: string, query: ChatHistoryQuery = {}): Promise<OpsResult<ChatMessagePage>> {
    return runOps(
      this.http.get<MessageListing>(`${this.base}/channels/${channelId}/messages`, { params: toParams({ ...query }) }),
      (body) => ({ items: body.data ?? [], hasMore: body.meta?.has_more === true, ...(body.meta !== undefined && 'cursor' in body.meta ? { cursor: body.meta.cursor ?? null } : {}) })
    );
  }

  send(channelId: string, input: ChatMessageInput): Promise<OpsResult<ChatMessage>> {
    return runOps(this.http.post<Wrapped<ChatMessage>>(`${this.base}/channels/${channelId}/messages`, input), unwrap);
  }

  edit(messageId: string, body: string, mentions?: number[]): Promise<OpsResult<ChatMessage>> {
    return runOps(
      this.http.patch<Wrapped<ChatMessage>>(`${this.base}/messages/${messageId}`, mentions ? { body, mentions } : { body }),
      unwrap
    );
  }

  remove(messageId: string): Promise<OpsResult<ChatMessage>> {
    return runOps(this.http.delete<Wrapped<ChatMessage>>(`${this.base}/messages/${messageId}`), unwrap);
  }

  markRead(channelId: string, messageId?: string): Promise<OpsResult<{ channel_id: string; last_read_message_id: string | null }>> {
    return runOps(
      this.http.post<Wrapped<{ channel_id: string; last_read_message_id: string | null }>>(
        `${this.base}/channels/${channelId}/read`,
        messageId ? { message_id: messageId } : {}
      ),
      unwrap
    );
  }

  // ---- Reactions, pins, search ---------------------------------------------

  /** Adds the caller's reaction, or removes it when it is already there. */
  react(messageId: string, emoji: string): Promise<OpsResult<ChatMessage>> {
    return runOps(this.http.post<Wrapped<ChatMessage>>(`${this.base}/messages/${messageId}/reactions`, { emoji }), unwrap);
  }

  pin(messageId: string, pinned: boolean): Promise<OpsResult<ChatMessage>> {
    const url = `${this.base}/messages/${messageId}/pin`;
    return runOps(pinned ? this.http.post<Wrapped<ChatMessage>>(url, {}) : this.http.delete<Wrapped<ChatMessage>>(url), unwrap);
  }

  pins(channelId: string): Promise<OpsResult<ChatMessage[]>> {
    return runOps(this.http.get<Wrapped<ChatMessage[]>>(`${this.base}/channels/${channelId}/pins`), unwrap);
  }

  /** Whether the messages also arrive over the Phoenix realtime server, and how to reach it. */
  realtime(): Promise<OpsResult<ChatRealtimeSettings>> {
    return runOps(this.http.get<Wrapped<ChatRealtimeSettings>>(`${this.base}/realtime`), unwrap);
  }

  search(term: string, channelId?: string): Promise<OpsResult<ChatMessage[]>> {
    return runOps(this.http.get<Wrapped<ChatMessage[]>>(`${this.base}/search`, { params: toParams({ q: term, channel: channelId }) }), unwrap);
  }
}
