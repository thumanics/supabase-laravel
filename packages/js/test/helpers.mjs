// Shared test doubles: a recording fetch and a scriptable WebSocket. No network.

export function json(body, init = {}) {
  return new Response(body === null ? null : JSON.stringify(body), {
    status: init.status ?? 200,
    headers: { 'Content-Type': 'application/json', ...(init.headers ?? {}) }
  });
}

/**
 * `handler(request)` returns a Response (or a plain object, sent as 200 JSON).
 * `request` = { url, method, headers, body, json }. Calls are kept in `fetch.calls`.
 */
export function mockFetch(handler) {
  const calls = [];
  const fn = async (url, init = {}) => {
    const headers = Object.fromEntries(Object.entries(init.headers ?? {}).map(([k, v]) => [k.toLowerCase(), v]));
    const body = init.body;
    let parsed;
    if (typeof body === 'string') {
      try {
        parsed = JSON.parse(body);
      } catch {
        parsed = undefined;
      }
    }
    const request = { url: String(url), method: init.method ?? 'GET', headers, body, json: parsed, signal: init.signal };
    calls.push(request);
    const result = await handler(request, calls.length - 1);
    if (result instanceof Response) {
      return result;
    }
    if (result instanceof Error) {
      throw result;
    }
    return json(result ?? {});
  };
  fn.calls = calls;
  return fn;
}

export const flush = async () => {
  for (let i = 0; i < 5; i++) {
    await new Promise((resolve) => setImmediate(resolve));
  }
};

/** A JWT-looking token (unsigned): the client only reads the claims. */
export function fakeJwt(claims = {}) {
  const part = (value) => Buffer.from(JSON.stringify(value)).toString('base64url');
  return `${part({ alg: 'none' })}.${part(claims)}.sig`;
}

export function tokenBody(overrides = {}) {
  return {
    access_token: fakeJwt({ aal: 'aal1' }),
    token_type: 'bearer',
    expires_in: 3600,
    expires_at: Math.floor(Date.now() / 1000) + 3600,
    refresh_token: 'refresh-1',
    aal: 'aal1',
    mfa_required: false,
    user: { id: 7, email: 'a@b.c' },
    ...overrides
  };
}

export class FakeWebSocket {
  static instances = [];
  static autoJoin = true;
  static answerHeartbeat = true;
  static autoOpen = true;
  static joinReply = () => ({ status: 'ok', response: {} });

  static reset() {
    FakeWebSocket.instances = [];
    FakeWebSocket.autoJoin = true;
    FakeWebSocket.answerHeartbeat = true;
    FakeWebSocket.autoOpen = true;
    FakeWebSocket.joinReply = () => ({ status: 'ok', response: {} });
  }

  constructor(url) {
    this.url = url;
    this.sent = [];
    this.readyState = 0;
    this.onopen = this.onclose = this.onerror = this.onmessage = null;
    FakeWebSocket.instances.push(this);
    if (FakeWebSocket.autoOpen) {
      queueMicrotask(() => this.open());
    }
  }

  send(data) {
    const message = JSON.parse(data);
    this.sent.push(message);
    if (message.event === 'phx_join' && FakeWebSocket.autoJoin) {
      const reply = FakeWebSocket.joinReply(message);
      queueMicrotask(() => this.receive({ topic: message.topic, event: 'phx_reply', payload: reply, ref: message.ref, join_ref: message.ref }));
    } else if (message.event === 'heartbeat' && FakeWebSocket.answerHeartbeat) {
      queueMicrotask(() => this.receive({ topic: 'phoenix', event: 'phx_reply', payload: { status: 'ok', response: {} }, ref: message.ref }));
    } else if (!['phx_join', 'heartbeat'].includes(message.event)) {
      queueMicrotask(() => this.receive({ topic: message.topic, event: 'phx_reply', payload: { status: 'ok', response: {} }, ref: message.ref }));
    }
  }

  open() {
    this.readyState = 1;
    this.onopen?.({});
  }

  receive(message) {
    this.onmessage?.({ data: JSON.stringify(message) });
  }

  /** Server side close. */
  drop(code = 1006) {
    this.readyState = 3;
    this.onclose?.({ code });
  }

  close(code = 1000, reason) {
    this.readyState = 3;
    this.onclose?.({ code, reason });
  }

  eventsSent(event) {
    return this.sent.filter((message) => message.event === event);
  }
}
