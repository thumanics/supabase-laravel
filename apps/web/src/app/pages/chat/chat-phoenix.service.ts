import { Injectable, inject } from '@angular/core';
import { RealtimeChannel as PhoenixChannel, RealtimeClient as PhoenixClient } from '@supabase/realtime-js';
import { PostgresChangesPayload } from '../../core/realtime-client';
import { ChatApiService } from './chat-api.service';
import { ChatMessageRecord } from './chat.models';

/** Answer of GET /api/chat/realtime. */
export interface ChatRealtimeSettings {
  enabled: boolean;
  /** Websocket address of the Phoenix server, e.g. ws://realtime-dev.example.org:4000/socket. */
  url?: string;
  token?: string;
  /** Seconds the token lives. */
  expires_in?: number;
  event?: string;
  topic_prefix?: string;
}

type MessageHandler = (change: PostgresChangesPayload<ChatMessageRecord>) => void;

/**
 * The messages of the chat over the Supabase Realtime (Phoenix) server,
 * when the API says it is on: one private room per channel of the account
 * (`chat:{channel id}`), which the server only opens to its members. Each
 * change arrives with the payload the Pusher path used to deliver, so the
 * store handles it the same way.
 *
 * Off, unreachable or refused: nothing happens here and the chat keeps the
 * Pusher path. This service never throws.
 */
@Injectable({ providedIn: 'root' })
export class ChatPhoenixService {
  private readonly api = inject(ChatApiService);

  private client: PhoenixClient | null = null;
  private settings: ChatRealtimeSettings | null = null;
  private handler: MessageHandler | null = null;
  private readonly rooms = new Map<string, PhoenixChannel>();
  private wanted: string[] = [];
  private refreshTimer: ReturnType<typeof setTimeout> | null = null;

  /** Opens the connection; resolves to whether the Phoenix path is in use. */
  async connect(handler: MessageHandler): Promise<boolean> {
    this.handler = handler;
    if (this.client) {
      return true;
    }
    try {
      const settings = await this.fetchSettings();
      if (!settings?.enabled || !settings.url || !settings.token) {
        return false;
      }
      this.settings = settings;
      this.client = new PhoenixClient(settings.url, { params: { apikey: settings.token } });
      await this.client.setAuth(settings.token);
      this.scheduleRefresh(settings.expires_in ?? 600);
      this.sync(this.wanted);
      return true;
    } catch {
      this.stop();
      return false;
    }
  }

  /** The channels to listen to: joins the new ones, leaves the others. */
  sync(channelIds: string[]): void {
    this.wanted = channelIds;
    const client = this.client;
    if (!client || !this.settings) {
      return;
    }
    const prefix = this.settings.topic_prefix ?? 'chat:';
    const event = this.settings.event ?? 'postgres_changes';

    for (const [id, room] of this.rooms) {
      if (!channelIds.includes(id)) {
        void client.removeChannel(room);
        this.rooms.delete(id);
      }
    }
    for (const id of channelIds) {
      if (this.rooms.has(id)) {
        continue;
      }
      const room = client.channel(`${prefix}${id}`, { config: { private: true } });
      room.on('broadcast', { event }, (message) => {
        const change = (message as { payload?: PostgresChangesPayload<ChatMessageRecord> }).payload;
        if (change && this.handler) {
          this.handler(change);
        }
      });
      room.subscribe();
      this.rooms.set(id, room);
    }
  }

  stop(): void {
    if (this.refreshTimer !== null) {
      clearTimeout(this.refreshTimer);
      this.refreshTimer = null;
    }
    this.rooms.clear();
    try {
      this.client?.disconnect();
    } catch {
      // Already closed.
    }
    this.client = null;
    this.settings = null;
  }

  private async fetchSettings(): Promise<ChatRealtimeSettings | null> {
    const { data } = await this.api.realtime();
    return data;
  }

  /** The token is short-lived: a new one is presented a minute before it ends. */
  private scheduleRefresh(expiresIn: number): void {
    const delay = Math.max(30, expiresIn - 60) * 1000;
    this.refreshTimer = setTimeout(() => {
      void (async () => {
        try {
          const settings = await this.fetchSettings();
          if (settings?.enabled && settings.token && this.client) {
            this.settings = settings;
            await this.client.setAuth(settings.token);
            this.scheduleRefresh(settings.expires_in ?? 600);
            return;
          }
        } catch {
          // Falls through: the connection is dropped, the Pusher path remains.
        }
        this.stop();
      })();
    }, delay);
  }
}
