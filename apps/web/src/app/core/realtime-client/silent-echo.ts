/**
 * The Laravel Echo surface the application uses, with nothing behind it: no
 * socket is opened, no channel is authorized, no callback is ever called.
 *
 * Provided as `REALTIME_ECHO` when realtime is switched off for the
 * deployment (`APP_REALTIME=off`) and on the console of the platform, so the
 * RealtimeClient and the WebsocketService keep their code unchanged: their
 * observables simply never emit.
 */
export class SilentEchoChannel {
  /** What `channel.subscription` is to pusher-js. */
  readonly subscription = {
    bind_global: (): void => undefined,
    unbind_global: (): void => undefined
  };

  listen(): this {
    return this;
  }

  stopListening(): this {
    return this;
  }

  notification(): this {
    return this;
  }

  listenForWhisper(): this {
    return this;
  }

  stopListeningForWhisper(): this {
    return this;
  }

  whisper(): this {
    return this;
  }

  subscribed(): this {
    return this;
  }

  error(): this {
    return this;
  }

  here(): this {
    return this;
  }

  joining(): this {
    return this;
  }

  leaving(): this {
    return this;
  }
}

export class SilentEcho {
  /** No `pusher`: the RealtimeClient then has no connection to drive. */
  readonly connector: { pusher?: undefined; signin: () => void } = {
    signin: () => undefined
  };

  private readonly silent = new SilentEchoChannel();

  socketId(): undefined {
    return undefined;
  }

  private(): SilentEchoChannel {
    return this.silent;
  }

  encryptedPrivate(): SilentEchoChannel {
    return this.silent;
  }

  join(): SilentEchoChannel {
    return this.silent;
  }

  channel(): SilentEchoChannel {
    return this.silent;
  }

  listen(): SilentEchoChannel {
    return this.silent;
  }

  leave(): void {
    return undefined;
  }

  leaveChannel(): void {
    return undefined;
  }

  leaveAllChannels(): void {
    return undefined;
  }

  connect(): void {
    return undefined;
  }

  disconnect(): void {
    return undefined;
  }
}
