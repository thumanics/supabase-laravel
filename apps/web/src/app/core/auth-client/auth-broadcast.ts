import { AUTH_CHANGE_EVENTS, AuthChangeEvent } from './auth-client.types';

interface AuthBroadcastMessage {
  type: 'auth';
  event: AuthChangeEvent;
  sender: string;
}

/**
 * Cross-tab channel of the AuthClient (supabase-js does the same with a
 * BroadcastChannel named after its storage key, see GoTrueClient
 * `broadcastChannel`). Only the event name travels, never user data: the
 * receiving tab asks the server itself. The session cookie is shared by
 * the tabs anyway, so a sign-out in one of them has already closed the
 * others on the server; the message only makes their UI follow at once.
 *
 * Silently inactive where BroadcastChannel does not exist (old browsers,
 * server-side rendering, some test runners).
 */
export class AuthBroadcast {
  private readonly sender = Math.random().toString(36).slice(2) + Date.now().toString(36);
  private channel: BroadcastChannel | null = null;

  constructor(name: string, onEvent: (event: AuthChangeEvent) => void) {
    if (typeof BroadcastChannel === 'undefined') {
      return;
    }
    try {
      this.channel = new BroadcastChannel(name);
    } catch {
      this.channel = null;
      return;
    }
    this.channel.onmessage = (message: MessageEvent<unknown>) => {
      const data = message.data as Partial<AuthBroadcastMessage> | null;
      if (
        data?.type === 'auth' &&
        data.sender !== this.sender &&
        typeof data.event === 'string' &&
        AUTH_CHANGE_EVENTS.includes(data.event)
      ) {
        onEvent(data.event);
      }
    };
  }

  post(event: AuthChangeEvent): void {
    try {
      this.channel?.postMessage({ type: 'auth', event, sender: this.sender } satisfies AuthBroadcastMessage);
    } catch {
      // A closed channel (tab being unloaded) has nobody left to tell.
    }
  }

  close(): void {
    this.channel?.close();
    this.channel = null;
  }
}
