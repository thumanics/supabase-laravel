/**
 * Shapes of /api/chat (apps/api, App\Http\Resources\Chat). A message body is
 * plain text: templates interpolate it, they never bind it as HTML.
 */

export type ChatChannelType = 'public' | 'private' | 'direct';
export type ChatRole = 'owner' | 'moderator' | 'member';

export const CHAT_ROLES: readonly ChatRole[] = ['owner', 'moderator', 'member'];

/** Presence room of everybody online, and prefix of the room of a channel. */
export const CHAT_LOBBY_ROOM = 'chat-lobby';
export const chatRoom = (channelId: string): string => `chat-${channelId}`;

/** Private bucket of packages/storage; objects are named `{channel id}/…`. */
export const CHAT_BUCKET = 'chat-attachments';

export interface ChatProfile {
  id: number;
  first_name: string | null;
  last_name: string | null;
  active?: boolean;
}

export interface ChatLastMessage {
  id: string;
  user_id: number | null;
  body: string | null;
  has_attachments: boolean;
  deleted: boolean;
  created_at: string | null;
}

export interface ChatChannel {
  id: string;
  type: ChatChannelType;
  name: string | null;
  topic: string | null;
  /** Image of the channel: an object of the chat bucket, or null. */
  avatar_path?: string | null;
  created_by: number | null;
  role: ChatRole | null;
  is_member: boolean;
  member_count: number;
  unread_count: number;
  /** The other account of a direct conversation. */
  peer: ChatProfile | null;
  last_message: ChatLastMessage | null;
  last_message_at: string | null;
  created_at: string | null;
}

export interface ChatMember {
  user_id: number;
  role: ChatRole;
  first_name: string | null;
  last_name: string | null;
  active: boolean;
  joined_at: string | null;
}

export interface ChatAttachment {
  bucket: string;
  path: string;
  name: string;
  size: number;
  type: string;
}

/** What an answer shows of the message it quotes. */
export interface ChatQuote {
  id: string;
  user_id: number | null;
  author: ChatProfile | null;
  body: string | null;
  has_attachments: boolean;
  deleted: boolean;
}

export interface ChatMessage {
  id: string;
  channel_id: string;
  user_id: number | null;
  author: ChatProfile | null;
  parent_id: string | null;
  /** The message this one answers, quoted above its text. */
  reply_to_id?: string | null;
  reply_to?: ChatQuote | null;
  body: string | null;
  attachments: ChatAttachment[];
  mentions: number[];
  /** emoji → ids of the accounts that reacted. */
  reactions: Record<string, number[]>;
  reply_count: number;
  last_reply_at: string | null;
  edited_at: string | null;
  pinned_at: string | null;
  pinned_by: number | null;
  deleted_at: string | null;
  created_at: string | null;
}

/** Row of chat_messages as the realtime outbox broadcasts it (no author). */
export type ChatMessageRecord = Omit<ChatMessage, 'author'> & Record<string, unknown>;

/** Row of chat_members as the realtime outbox broadcasts it. */
export interface ChatMemberRecord extends Record<string, unknown> {
  id: number;
  channel_id: string;
  user_id: number;
  role: ChatRole;
}

export interface ChatMessagePage {
  items: ChatMessage[];
  hasMore: boolean;
}

export interface ChatMessageInput {
  body?: string | null;
  parent_id?: string | null;
  reply_to_id?: string | null;
  attachments?: Array<Pick<ChatAttachment, 'bucket' | 'path' | 'name'>>;
  mentions?: number[];
}

export interface ChatChannelInput {
  name: string;
  type: Exclude<ChatChannelType, 'direct'>;
  topic?: string | null;
  avatar_path?: string | null;
  members?: number[];
}

/** "Ada Lovelace", or a fallback when the account is gone. */
export function profileName(profile: Pick<ChatProfile, 'first_name' | 'last_name'> | null | undefined, fallback = '—'): string {
  const name = `${profile?.first_name ?? ''} ${profile?.last_name ?? ''}`.trim();
  return name === '' ? fallback : name;
}

/** Two letters for the round avatar. */
export function initials(name: string | null | undefined): string {
  const words = (name ?? '').replace(/^#/, '').trim().split(/\s+/).filter(Boolean);
  const letters = words.length > 1 ? words[0][0] + words[1][0] : (words[0] ?? '?').slice(0, 2);
  return letters.toUpperCase();
}

/** What the conversation list and the header call a channel. */
export function channelTitle(channel: ChatChannel | null | undefined): string {
  if (!channel) {
    return '';
  }
  return channel.type === 'direct' ? profileName(channel.peer) : (channel.name ?? '');
}

/** Message ids are UUID v7: comparing them compares the time they were written. */
export function compareIds(a: string, b: string): number {
  return a < b ? -1 : a > b ? 1 : 0;
}
