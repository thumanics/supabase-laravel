/**
 * Minimal Phoenix channels client (wire protocol 1.0.0, JSON objects), the
 * transport of the Supabase Realtime server behind /realtime. Heartbeat,
 * reconnection with backoff and channel rejoin are handled here; nothing in
 * this file knows about Supabase or Laravel.
 */

export interface WebSocketLike {
  readyState: number;
  send(data: string): void;
  close(code?: number, reason?: string): void;
  onopen: ((event: unknown) => void) | null;
  onclose: ((event: { code?: number; reason?: string }) => void) | null;
  onerror: ((event: unknown) => void) | null;
  onmessage: ((event: { data: unknown }) => void) | null;
}

export type WebSocketConstructor = new (url: string) => WebSocketLike;

export interface PhoenixMessage {
  topic: string;
  event: string;
  payload: Record<string, unknown>;
  ref: string | null;
  join_ref?: string | null;
}

export type SocketState = 'closed' | 'connecting' | 'open';

export interface PhoenixSocketOptions {
  /** Query parameters of the connection; a function is read at each (re)connection. */
  params?: Record<string, string> | (() => Record<string, string>);
  WebSocket?: WebSocketConstructor;
  /** Milliseconds between heartbeats (default 25000). */
  heartbeatIntervalMs?: number;
  /** Milliseconds before a join or a push without reply times out (default 10000). */
  timeout?: number;
  /** Delay before reconnection attempt number `tries` (1-based). */
  reconnectAfterMs?: (tries: number) => number;
  /** Awaited before each connection attempt (refresh the credentials here). */
  beforeConnect?: () => Promise<void>;
  logger?: (kind: string, message: string, data?: unknown) => void;
}

export const DEFAULT_RECONNECT_STEPS = [1000, 2000, 5000, 10000];
export const defaultBackoff = (tries: number): number => DEFAULT_RECONNECT_STEPS[tries - 1] ?? 10000;

export class PhoenixSocket {
  state: SocketState = 'closed';
  private ws: WebSocketLike | null = null;
  private ref = 0;
  private readonly channels = new Set<PhoenixChannel>();
  private readonly sendBuffer: PhoenixMessage[] = [];
  private heartbeat: ReturnType<typeof setInterval> | null = null;
  private pendingHeartbeat: string | null = null;
  private reconnectTimer: ReturnType<typeof setTimeout> | null = null;
  private tries = 0;
  private manual = true;
  /** Incremented on each connection attempt: an obsolete async attempt gives up. */
  private attempt = 0;
  private readonly openListeners = new Set<() => void>();
  private readonly closeListeners = new Set<(event: { code?: number; reason?: string }) => void>();
  private readonly errorListeners = new Set<(event: unknown) => void>();

  readonly timeout: number;
  private readonly heartbeatIntervalMs: number;
  private readonly backoff: (tries: number) => number;

  constructor(
    private readonly endpoint: string,
    private readonly options: PhoenixSocketOptions = {}
  ) {
    this.timeout = options.timeout ?? 10_000;
    this.heartbeatIntervalMs = options.heartbeatIntervalMs ?? 25_000;
    this.backoff = options.reconnectAfterMs ?? defaultBackoff;
  }

  get isOpen(): boolean {
    return this.state === 'open';
  }

  /** Opens the connection and keeps it open: it reconnects by itself until `disconnect()`. */
  connect(): void {
    this.manual = false;
    if (this.state !== 'closed') {
      return;
    }
    this.clearReconnect();
    void this.open();
  }

  disconnect(code = 1000, reason = 'disconnect'): void {
    this.manual = true;
    this.attempt++;
    this.clearReconnect();
    this.stopHeartbeat();
    const ws = this.ws;
    this.ws = null;
    this.state = 'closed';
    this.sendBuffer.length = 0;
    if (ws) {
      detach(ws);
      try {
        ws.close(code, reason);
      } catch {
        // Already closed.
      }
    }
    this.channels.forEach((channel) => channel.socketClosed());
  }

  channel(topic: string, params: () => Record<string, unknown>): PhoenixChannel {
    const channel = new PhoenixChannel(topic, params, this);
    this.channels.add(channel);
    return channel;
  }

  removeChannel(channel: PhoenixChannel): void {
    this.channels.delete(channel);
  }

  makeRef(): string {
    this.ref = (this.ref + 1) % Number.MAX_SAFE_INTEGER;
    return String(this.ref);
  }

  /** Sends now when open, otherwise on the next opening (the buffer is capped). */
  push(message: PhoenixMessage): void {
    if (this.isOpen && this.ws) {
      this.ws.send(JSON.stringify(message));
    } else if (this.sendBuffer.length < 100) {
      this.sendBuffer.push(message);
    }
  }

  onOpen(listener: () => void): () => void {
    this.openListeners.add(listener);
    return () => this.openListeners.delete(listener);
  }

  onClose(listener: (event: { code?: number; reason?: string }) => void): () => void {
    this.closeListeners.add(listener);
    return () => this.closeListeners.delete(listener);
  }

  onError(listener: (event: unknown) => void): () => void {
    this.errorListeners.add(listener);
    return () => this.errorListeners.delete(listener);
  }

  /** The URL of one connection attempt, with the `vsn` and current params. */
  url(): string {
    const params = typeof this.options.params === 'function' ? this.options.params() : (this.options.params ?? {});
    const base = /\/websocket\/?$/.test(this.endpoint) ? this.endpoint.replace(/\/$/, '') : `${this.endpoint.replace(/\/$/, '')}/websocket`;
    const query = Object.entries({ ...params, vsn: '1.0.0' })
      .map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(value)}`)
      .join('&');
    return `${base}${base.includes('?') ? '&' : '?'}${query}`;
  }

  private async open(): Promise<void> {
    const attempt = ++this.attempt;
    this.state = 'connecting';
    try {
      await this.options.beforeConnect?.();
    } catch (error) {
      this.options.logger?.('socket', 'beforeConnect failed', error);
    }
    if (attempt !== this.attempt || this.manual) {
      return;
    }

    const Impl = this.options.WebSocket ?? (globalThis as { WebSocket?: WebSocketConstructor }).WebSocket;
    if (!Impl) {
      this.state = 'closed';
      const error = new Error('No WebSocket implementation found: pass `WebSocket` in the realtime options (for example the `ws` package on Node < 22).');
      this.errorListeners.forEach((listener) => listener(error));
      return;
    }

    let ws: WebSocketLike;
    try {
      ws = new Impl(this.url());
    } catch (error) {
      this.options.logger?.('socket', 'could not create the socket', error);
      this.state = 'closed';
      this.scheduleReconnect();
      return;
    }
    this.ws = ws;
    ws.onopen = () => this.handleOpen();
    ws.onclose = (event) => this.handleClose(ws, event);
    ws.onerror = (event) => this.errorListeners.forEach((listener) => listener(event));
    ws.onmessage = (event) => this.handleMessage(event.data);
  }

  private handleOpen(): void {
    this.state = 'open';
    this.tries = 0;
    this.clearReconnect();
    this.startHeartbeat();
    const buffered = this.sendBuffer.splice(0);
    buffered.forEach((message) => this.push(message));
    this.channels.forEach((channel) => channel.onSocketOpen());
    this.openListeners.forEach((listener) => listener());
  }

  private handleClose(ws: WebSocketLike, event: { code?: number; reason?: string }): void {
    if (this.ws !== ws) {
      return;
    }
    this.ws = null;
    this.state = 'closed';
    this.stopHeartbeat();
    this.channels.forEach((channel) => channel.socketClosed());
    this.closeListeners.forEach((listener) => listener(event));
    if (!this.manual) {
      this.scheduleReconnect();
    }
  }

  private handleMessage(data: unknown): void {
    let message: PhoenixMessage;
    try {
      message = JSON.parse(typeof data === 'string' ? data : String(data)) as PhoenixMessage;
    } catch {
      return;
    }
    if (message.ref !== null && message.ref !== undefined && message.ref === this.pendingHeartbeat) {
      this.pendingHeartbeat = null;
    }
    [...this.channels].filter((channel) => channel.topic === message.topic).forEach((channel) => channel.receive(message));
  }

  private startHeartbeat(): void {
    this.stopHeartbeat();
    this.heartbeat = setInterval(() => this.sendHeartbeat(), this.heartbeatIntervalMs);
    (this.heartbeat as { unref?: () => void }).unref?.();
  }

  private stopHeartbeat(): void {
    if (this.heartbeat !== null) {
      clearInterval(this.heartbeat);
      this.heartbeat = null;
    }
    this.pendingHeartbeat = null;
  }

  private sendHeartbeat(): void {
    if (!this.isOpen || !this.ws) {
      return;
    }
    if (this.pendingHeartbeat !== null) {
      // The last heartbeat was never answered: the connection is dead. Closing it reconnects.
      this.pendingHeartbeat = null;
      this.options.logger?.('socket', 'heartbeat timeout');
      const dead = this.ws;
      try {
        dead.close(1000, 'heartbeat timeout');
      } catch {
        // Ignore: handled below.
      }
      // A half-open socket may never report its close: do it ourselves (a no-op when it did).
      this.handleClose(dead, { code: 1000, reason: 'heartbeat timeout' });
      return;
    }
    this.pendingHeartbeat = this.makeRef();
    this.ws.send(JSON.stringify({ topic: 'phoenix', event: 'heartbeat', payload: {}, ref: this.pendingHeartbeat }));
  }

  private scheduleReconnect(): void {
    this.clearReconnect();
    this.tries++;
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null;
      if (!this.manual && this.state === 'closed') {
        void this.open();
      }
    }, this.backoff(this.tries));
    (this.reconnectTimer as { unref?: () => void }).unref?.();
  }

  private clearReconnect(): void {
    if (this.reconnectTimer !== null) {
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
  }
}

function detach(ws: WebSocketLike): void {
  ws.onopen = null;
  ws.onclose = null;
  ws.onerror = null;
  ws.onmessage = null;
}

export type ChannelState = 'closed' | 'errored' | 'joining' | 'joined' | 'leaving';

export type PushReply = { status: 'ok' | 'error' | 'timeout'; response: Record<string, unknown> };

export interface ChannelHooks {
  onJoin?: (response: Record<string, unknown>) => void;
  /** The server refused the join (or it timed out). Return false to stop retrying. */
  onJoinError?: (reason: Record<string, unknown>, timedOut: boolean) => boolean | void;
  /** The channel left the `joined` state without being asked to (socket lost, server error). */
  onInterrupted?: () => void;
  onClose?: () => void;
}

export class PhoenixChannel {
  state: ChannelState = 'closed';
  hooks: ChannelHooks = {};
  private joinRef: string | null = null;
  private rejoinTimer: ReturnType<typeof setTimeout> | null = null;
  private joinTimer: ReturnType<typeof setTimeout> | null = null;
  private rejoinTries = 0;
  private wantsJoin = false;
  private readonly pending = new Map<string, (reply: PushReply) => void>();
  private readonly pushBuffer: Array<() => void> = [];
  private readonly bindings = new Map<string, Set<(payload: Record<string, unknown>, message: PhoenixMessage) => void>>();

  constructor(
    readonly topic: string,
    private readonly params: () => Record<string, unknown>,
    private readonly socket: PhoenixSocket
  ) {}

  get isJoined(): boolean {
    return this.state === 'joined';
  }

  on(event: string, callback: (payload: Record<string, unknown>, message: PhoenixMessage) => void): () => void {
    let callbacks = this.bindings.get(event);
    if (!callbacks) {
      callbacks = new Set();
      this.bindings.set(event, callbacks);
    }
    callbacks.add(callback);
    return () => callbacks.delete(callback);
  }

  /** Joins (once); rejoins by itself after any interruption until `leave()`. */
  join(): void {
    if (this.wantsJoin && this.state !== 'closed') {
      return;
    }
    this.wantsJoin = true;
    this.rejoinTries = 0;
    this.state = 'joining';
    this.sendJoin();
  }

  /** Sends an event; buffered while the channel is not joined. */
  push(event: string, payload: Record<string, unknown> = {}, timeout = this.socket.timeout): Promise<PushReply> {
    if (this.isJoined) {
      return this.sendNow(event, payload, timeout);
    }
    if (this.pushBuffer.length >= 100) {
      return Promise.resolve({ status: 'error', response: { reason: 'buffer_full' } });
    }
    return new Promise((resolve) => {
      this.pushBuffer.push(() => void this.sendNow(event, payload, timeout).then(resolve));
    });
  }

  private sendNow(event: string, payload: Record<string, unknown>, timeout: number): Promise<PushReply> {
    return new Promise((resolve) => {
      const ref = this.socket.makeRef();
      const timer = setTimeout(() => {
        this.pending.delete(ref);
        resolve({ status: 'timeout', response: {} });
      }, timeout);
      (timer as { unref?: () => void }).unref?.();
      this.pending.set(ref, (reply) => {
        clearTimeout(timer);
        this.pending.delete(ref);
        resolve(reply);
      });
      this.socket.push({ topic: this.topic, event, payload, ref, join_ref: this.joinRef });
    });
  }

  /** Leaves the topic for good. */
  async leave(): Promise<void> {
    this.wantsJoin = false;
    this.clearTimers();
    const wasJoined = this.isJoined;
    this.state = 'leaving';
    this.pushBuffer.length = 0;
    if (wasJoined && this.socket.isOpen) {
      await this.sendNow('phx_leave', {}, Math.min(this.socket.timeout, 3000));
    }
    this.state = 'closed';
    this.socket.removeChannel(this);
    this.hooks.onClose?.();
  }

  /** @internal The socket closed: wait for it to open again. */
  socketClosed(): void {
    this.clearTimers();
    if (this.state === 'closed' || this.state === 'leaving') {
      return;
    }
    const interrupted = this.state === 'joined';
    this.state = 'errored';
    this.pending.forEach((resolve) => resolve({ status: 'error', response: { reason: 'socket_closed' } }));
    this.pending.clear();
    if (interrupted) {
      this.hooks.onInterrupted?.();
    }
    // The rejoin starts when the socket opens (`onSocketOpen`).
  }

  /** @internal The socket opened: join (again) if the channel wants to be joined. */
  onSocketOpen(): void {
    if (this.wantsJoin && (this.state === 'errored' || this.state === 'joining')) {
      this.state = 'joining';
      this.rejoinTries = 0;
      this.sendJoin();
    }
  }

  /** @internal */
  receive(message: PhoenixMessage): void {
    const { event, ref } = message;
    if (event === 'phx_reply') {
      const reply = {
        status: (message.payload['status'] as PushReply['status']) ?? 'error',
        response: (message.payload['response'] as Record<string, unknown>) ?? {}
      };
      if (ref !== null && ref === this.joinRef) {
        this.handleJoinReply(reply);
        return;
      }
      if (ref !== null) {
        this.pending.get(ref)?.(reply);
      }
      return;
    }
    if (event === 'phx_close') {
      this.wantsJoin = false;
      this.state = 'closed';
      this.clearTimers();
      this.hooks.onClose?.();
      return;
    }
    if (event === 'phx_error') {
      this.interruptAndRetry();
      return;
    }
    this.bindings.get(event)?.forEach((callback) => callback(message.payload, message));
    this.bindings.get('*')?.forEach((callback) => callback(message.payload, message));
  }

  private sendJoin(): void {
    if (!this.socket.isOpen) {
      return; // `onSocketOpen` takes over.
    }
    this.clearTimers();
    this.joinRef = this.socket.makeRef();
    this.joinTimer = setTimeout(() => this.handleJoinFailure({ reason: 'timeout' }, true), this.socket.timeout);
    (this.joinTimer as { unref?: () => void }).unref?.();
    this.socket.push({ topic: this.topic, event: 'phx_join', payload: this.params(), ref: this.joinRef, join_ref: this.joinRef });
  }

  private handleJoinReply(reply: PushReply): void {
    if (this.joinTimer !== null) {
      clearTimeout(this.joinTimer);
      this.joinTimer = null;
    }
    if (reply.status === 'ok') {
      this.state = 'joined';
      this.rejoinTries = 0;
      const buffered = this.pushBuffer.splice(0);
      this.hooks.onJoin?.(reply.response);
      buffered.forEach((send) => send());
    } else {
      this.handleJoinFailure(reply.response, false);
    }
  }

  private handleJoinFailure(reason: Record<string, unknown>, timedOut: boolean): void {
    if (this.joinTimer !== null) {
      clearTimeout(this.joinTimer);
      this.joinTimer = null;
    }
    this.state = 'errored';
    const retry = this.hooks.onJoinError?.(reason, timedOut);
    if (retry === false) {
      this.wantsJoin = false;
      return;
    }
    this.scheduleRejoin();
  }

  private interruptAndRetry(): void {
    const interrupted = this.state === 'joined';
    this.clearTimers();
    this.state = 'errored';
    if (interrupted) {
      this.hooks.onInterrupted?.();
    }
    this.scheduleRejoin();
  }

  private scheduleRejoin(): void {
    if (!this.wantsJoin) {
      return;
    }
    if (this.rejoinTimer !== null) {
      clearTimeout(this.rejoinTimer);
    }
    this.rejoinTries++;
    this.rejoinTimer = setTimeout(() => {
      this.rejoinTimer = null;
      if (this.wantsJoin && this.socket.isOpen) {
        this.state = 'joining';
        this.sendJoin();
      }
    }, defaultBackoff(this.rejoinTries));
    (this.rejoinTimer as { unref?: () => void }).unref?.();
  }

  private clearTimers(): void {
    if (this.rejoinTimer !== null) {
      clearTimeout(this.rejoinTimer);
      this.rejoinTimer = null;
    }
    if (this.joinTimer !== null) {
      clearTimeout(this.joinTimer);
      this.joinTimer = null;
    }
  }
}
