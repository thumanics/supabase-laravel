import { HttpClient } from '@angular/common/http';
import { HttpTestingController, TestRequest, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { Router, UrlTree, provideRouter } from '@angular/router';
import { environment } from 'src/environments/environment';
import { AppComponent } from '../app.component';
import { appConfig } from '../app.config';
import { consoleAuthGuard, consoleHostGuard } from '../pages/console/console.guard';
import { CONSOLE_API_URL, ConsoleService } from '../pages/console/console.service';
import { WebsocketService } from '../services/websocket.service';
import { AuthClient } from './auth-client';
import { AUTH_BROADCAST_CHANNEL } from './auth-client/auth-client.config';
import { LEAVE_CONSOLE, PLATFORM_CONSOLE, isConsolePath } from './platform-console';
import { PhoenixEcho } from './realtime-client/phoenix-echo';
import { RealtimeClient } from './realtime-client/realtime-client.service';
import { REALTIME_ECHO, REALTIME_ENABLED } from './realtime-client/realtime-echo';
import { SilentEcho } from './realtime-client/silent-echo';

const API = environment.apiUrl;
const PLATFORM = `${API.replace(/\/api\/?$/, '')}/platform/v1`;

/** The files the application serves itself (translations, icons, images). */
const isOwnFile = (url: string): boolean => !/^[a-z][a-z0-9+.-]*:/i.test(url) && /(^|\/)assets\//.test(url);
const isPlatformCall = (url: string): boolean => url.startsWith(`${PLATFORM}/`);

const tick = (): Promise<void> => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * Answers every request waiting (404 for the API, as the console host does;
 * 401 for the console session; an empty file for the application's own files)
 * until nothing more is asked, and returns every address that was asked.
 */
async function drain(http: HttpTestingController, answer: (request: TestRequest) => void, rounds = 12): Promise<string[]> {
  const asked: string[] = [];
  for (let round = 0; round < rounds; round++) {
    await tick();
    const waiting = http.match(() => true);
    for (const request of waiting) {
      asked.push(request.request.url);
      if (!request.cancelled) {
        answer(request);
      }
    }
  }
  return asked;
}

function answerLikeTheConsoleHost(request: TestRequest): void {
  const url = request.request.url;
  if (isOwnFile(url)) {
    request.flush(url.endsWith('.svg') ? '<svg xmlns="http://www.w3.org/2000/svg"></svg>' : {});
  } else if (url === `${PLATFORM}/auth/me`) {
    request.flush({ error: 'unauthenticated' }, { status: 401, statusText: 'Unauthorized' });
  } else {
    request.flush({ error: 'not_found' }, { status: 404, statusText: 'Not Found' });
  }
}

/** A project host with nobody signed in: the settings are public, the session check says "nobody". */
function answerLikeAProjectHost(request: TestRequest): void {
  const url = request.request.url;
  if (url === `${API}/settings`) {
    request.flush({});
  } else if (url === `${API}/authenticate`) {
    request.flush({ status: false, user: null });
  } else {
    answerLikeTheConsoleHost(request);
  }
}

describe('isConsolePath', () => {
  it('is the console and what is under it, nothing else', () => {
    expect(isConsolePath('/console')).toBeTrue();
    expect(isConsolePath('/console/login')).toBeTrue();
    expect(isConsolePath('/console/projects/abc')).toBeTrue();
    expect(isConsolePath('/')).toBeFalse();
    expect(isConsolePath('/login')).toBeFalse();
    expect(isConsolePath('/index/console')).toBeFalse();
    expect(isConsolePath('/consoles')).toBeFalse();
  });

  it('is read from the address of the page (not the console under Karma)', () => {
    TestBed.configureTestingModule({});
    expect(TestBed.inject(PLATFORM_CONSOLE)).toBeFalse();
  });
});

describe('The application opened on the console of the platform', () => {
  const boot = (platformConsole: boolean): { http: HttpTestingController; leave: jasmine.Spy } => {
    const leave = jasmine.createSpy('leave');
    TestBed.configureTestingModule({
      providers: [
        ...appConfig.providers,
        provideHttpClientTesting(),
        { provide: PLATFORM_CONSOLE, useValue: platformConsole },
        { provide: LEAVE_CONSOLE, useValue: leave },
        { provide: AUTH_BROADCAST_CHANNEL, useValue: `platform-console-spec-${Math.random()}` },
        // A project page would build the real Echo (pusher-js, absent under Karma).
        ...(platformConsole ? [] : [{ provide: REALTIME_ECHO, useValue: new SilentEcho() }])
      ]
    });
    return { http: TestBed.inject(HttpTestingController), leave };
  };

  afterEach(() => {
    TestBed.resetTestingModule();
  });

  it('asks nothing but its own files and /platform/v1, and opens no realtime connection', async () => {
    const { http } = boot(true);

    const fixture = TestBed.createComponent(AppComponent);
    fixture.detectChanges();
    const navigation = TestBed.inject(Router).navigateByUrl('/console');
    const asked = await drain(http, answerLikeTheConsoleHost);
    await navigation;
    fixture.detectChanges();
    asked.push(...(await drain(http, answerLikeTheConsoleHost, 3)));

    // The console itself still asks who is signed in, with the cookie.
    expect(asked).toContain(`${PLATFORM}/auth/me`);
    expect(TestBed.inject(Router).url).toBe('/console/login');

    // Nothing else than the application's own files and the platform API.
    const foreign = asked.filter((url) => !isOwnFile(url) && !isPlatformCall(url));
    expect(foreign).toEqual([]);
    http.expectNone(`${API}/csrf-cookie`);
    http.expectNone(`${API}/authenticate`);
    http.expectNone(`${API}/settings`);
    http.expectNone((request) => request.url.includes('/auth/v1/sso/providers'));
    http.expectNone((request) => request.url.includes('/broadcasting/'));

    // No realtime client: the shared Echo is the silent stand-in.
    expect(TestBed.inject(REALTIME_ENABLED)).toBeFalse();
    expect(TestBed.inject(REALTIME_ECHO)).toBeInstanceOf(SilentEcho);

    // A session check answers "nobody" without a request, whoever asks.
    const auth = TestBed.inject(AuthClient);
    expect((await auth.getSession()).data?.session).toBeNull();
    expect((await auth.refreshSession()).data?.session).toBeNull();
    expect(await auth.verifyWithServer()).toBe('ended');
    http.expectNone(`${API}/authenticate`);
    http.verify();
  });

  it('asks nothing of a project either once a platform administrator is signed in', async () => {
    const { http } = boot(true);
    const answer = (request: TestRequest): void => {
      const url = request.request.url;
      if (url === `${PLATFORM}/auth/me`) {
        request.flush({ data: { user: { id: 1, email: 'root@platform.test', name: 'Root' }, csrf_token: 'csrf-1', recently_authenticated: true, expires_at: '2026-11-25T10:00:00Z' } });
      } else if (isPlatformCall(url)) {
        request.flush({ data: [] });
      } else {
        answerLikeTheConsoleHost(request);
      }
    };

    const fixture = TestBed.createComponent(AppComponent);
    fixture.detectChanges();
    const navigation = TestBed.inject(Router).navigateByUrl('/console');
    const asked = await drain(http, answer);
    await navigation;
    fixture.detectChanges();
    asked.push(...(await drain(http, answer, 6)));

    expect(TestBed.inject(Router).url).toBe('/console');
    expect(asked).toContain(`${PLATFORM}/projects`);
    expect(asked.filter((url) => !isOwnFile(url) && !isPlatformCall(url))).toEqual([]);
    expect(TestBed.inject(REALTIME_ECHO)).toBeInstanceOf(SilentEcho);
    http.verify();
  });

  it('still primes the CSRF cookie, checks the session and reads the settings on a project page', async () => {
    const { http } = boot(false);

    const fixture = TestBed.createComponent(AppComponent);
    fixture.detectChanges();
    const navigation = TestBed.inject(Router).navigateByUrl('/login');
    const asked = await drain(http, answerLikeAProjectHost);
    await navigation;
    fixture.detectChanges();
    asked.push(...(await drain(http, answerLikeAProjectHost, 6)));

    expect(asked).toContain(`${API}/csrf-cookie`);
    expect(asked).toContain(`${API}/authenticate`);
    expect(asked).toContain(`${API}/settings`);
    expect(asked.some((url) => url.includes('/auth/v1/sso/providers'))).toBeTrue();
    expect(TestBed.inject(REALTIME_ENABLED)).toBeTrue();
  });
});

describe('jwtInterceptor on the console of the platform', () => {
  const setup = (platformConsole: boolean): { http: HttpTestingController; client: HttpClient } => {
    TestBed.configureTestingModule({
      providers: [
        // The application's own providers: its interceptors, in their order, and what they inject.
        ...appConfig.providers,
        provideHttpClientTesting(),
        { provide: PLATFORM_CONSOLE, useValue: platformConsole },
        { provide: REALTIME_ECHO, useValue: new SilentEcho() },
        { provide: AUTH_BROADCAST_CHANNEL, useValue: `platform-console-spec-${Math.random()}` }
      ]
    });
    return { http: TestBed.inject(HttpTestingController), client: TestBed.inject(HttpClient) };
  };

  afterEach(() => {
    TestBed.resetTestingModule();
  });

  it('sends the request as it is, without priming the CSRF cookie', async () => {
    const { http, client } = setup(true);

    client.get('assets/probe.json').subscribe();
    await tick();

    http.expectNone(`${API}/csrf-cookie`);
    const request = http.expectOne('assets/probe.json');
    expect(request.request.withCredentials).toBeFalse();
    expect(request.request.headers.has('X-XSRF-TOKEN')).toBeFalse();
    request.flush({});
  });

  it('primes the CSRF cookie and stamps the requests anywhere else', async () => {
    const { http, client } = setup(false);

    client.get('assets/probe.json').subscribe();
    await tick();

    // One priming call for the whole application (the first request started it), then every request is stamped.
    http.expectOne(`${API}/csrf-cookie`).flush({});
    await tick();
    const request = http.expectOne('assets/probe.json');
    expect(request.request.withCredentials).toBeTrue();
    request.flush({});
  });
});

describe('Console guards when the page was opened on the console', () => {
  const run = (guard: typeof consoleHostGuard, platformConsole: boolean): { result: Promise<boolean | UrlTree>; leave: jasmine.Spy } => {
    const leave = jasmine.createSpy('leave');
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        { provide: PLATFORM_CONSOLE, useValue: platformConsole },
        { provide: LEAVE_CONSOLE, useValue: leave },
        { provide: CONSOLE_API_URL, useValue: PLATFORM },
        { provide: ConsoleService, useValue: { probe: () => Promise.resolve('elsewhere') } }
      ]
    });
    const result = TestBed.runInInjectionContext(() => guard({} as never, {} as never)) as Promise<boolean | UrlTree>;
    return { result, leave };
  };

  afterEach(() => {
    TestBed.resetTestingModule();
  });

  it('loads the application again when this host is not the console', async () => {
    for (const guard of [consoleHostGuard, consoleAuthGuard]) {
      const { result, leave } = run(guard, true);
      expect(await result).toBeFalse();
      expect(leave).toHaveBeenCalledTimes(1);
      TestBed.resetTestingModule();
    }
  });

  it('keeps the plain redirect when the console was reached from inside the application', async () => {
    const { result, leave } = run(consoleHostGuard, false);
    expect(TestBed.inject(Router).serializeUrl((await result) as UrlTree)).toBe('/');
    expect(leave).not.toHaveBeenCalled();
  });
});

describe('Realtime switched off (APP_REALTIME=off)', () => {
  const settings = environment as { realtime?: string };
  const before = settings.realtime;

  const setup = (): HttpTestingController => {
    TestBed.configureTestingModule({
      providers: [
        // The application's own providers: its interceptors, in their order, and what they inject.
        ...appConfig.providers,
        provideHttpClientTesting(),
        { provide: AUTH_BROADCAST_CHANNEL, useValue: `platform-console-spec-${Math.random()}` }
      ]
    });
    return TestBed.inject(HttpTestingController);
  };

  /** Opens a session, as GET /api/authenticate of a signed-in account does. */
  const signIn = async (http: HttpTestingController): Promise<void> => {
    const session = TestBed.inject(AuthClient).getSession();
    await tick();
    http.match(`${API}/csrf-cookie`).forEach((request) => request.flush({}));
    await tick();
    http.expectOne(`${API}/authenticate`).flush({ status: true, user: { id: 5, name: 'Ada', roles: [] }, otp_pending: false });
    await session;
    await tick();
  };

  beforeEach(() => {
    settings.realtime = 'off';
  });

  afterEach(() => {
    settings.realtime = before;
    try {
      localStorage.removeItem('realtime_driver');
    } catch {
      // Storage unavailable: nothing was written.
    }
    TestBed.resetTestingModule();
  });

  it('gives the silent stand-in whatever the driver, and the real one when it is on', () => {
    for (const driver of ['pusher', 'phoenix']) {
      localStorage.setItem('realtime_driver', driver);
      setup();
      expect(TestBed.inject(REALTIME_ENABLED)).toBeFalse();
      expect(TestBed.inject(REALTIME_ECHO)).toBeInstanceOf(SilentEcho);
      TestBed.resetTestingModule();
    }

    // Switched on again: the Phoenix adapter is built (it connects only once a session opens).
    settings.realtime = 'on';
    localStorage.setItem('realtime_driver', 'phoenix');
    setup();
    expect(TestBed.inject(REALTIME_ENABLED)).toBeTrue();
    expect(TestBed.inject(REALTIME_ECHO)).toBeInstanceOf(PhoenixEcho);
  });

  it('WebsocketService opens nothing, never throws and never emits', async () => {
    for (const driver of ['pusher', 'phoenix']) {
      localStorage.setItem('realtime_driver', driver);
      const http = setup();
      const service = TestBed.inject(WebsocketService);
      const emitted: unknown[] = [];
      service.blockStatusUpdate$.subscribe((value) => emitted.push(value));
      service.newNotification$.subscribe((value) => emitted.push(value));
      service.jobFinished$.subscribe((value) => emitted.push(value));
      const listener = jasmine.createSpy('listener');

      expect(() => {
        service.initListeners(5);
        service.listenPrivate('.event', 'channel', listener);
        service.listenPrivateWebsocket('.event', 'channel', listener);
        service.stopBlockStatusListener(5);
        service.leaveChannel('channel');
        service.disconnectListeners(5);
        service.initListeners(6);
        service.disconnect();
        service.disconnectListeners(6);
      }).not.toThrow();
      expect(service.echoInstance).toBeInstanceOf(SilentEcho);

      let online: unknown[] | null = null;
      service.onlineUsers$.subscribe((users) => (online = users));
      await tick();

      expect(online as unknown).toEqual([]);
      expect(emitted).toEqual([]);
      expect(listener).not.toHaveBeenCalled();
      http.expectNone((request) => request.url.includes('/broadcasting/'));
      TestBed.resetTestingModule();
    }
  });

  it('RealtimeClient joins nothing with a session open: no authorization, no relay, no error', async () => {
    for (const driver of ['pusher', 'phoenix']) {
      localStorage.setItem('realtime_driver', driver);
      const http = setup();
      const realtime = TestBed.inject(RealtimeClient);
      await signIn(http);
      expect(realtime.userId()).toBe(5);

      const received: unknown[] = [];
      const errors: unknown[] = [];
      const states: string[] = [];
      realtime.connectionState$.subscribe((state) => states.push(state));
      const room = realtime.channel('lobby');
      const subscriptions = [
        room.on('broadcast', { event: 'typing' }).subscribe({ next: (value) => received.push(value), error: (error) => errors.push(error) }),
        room.on('presence', { event: 'sync' }).subscribe({ next: (value) => received.push(value), error: (error) => errors.push(error) }),
        realtime
          .channel('chat_messages')
          .on('postgres_changes', { event: '*', table: 'chat_messages' })
          .subscribe({ next: (value) => received.push(value), error: (error) => errors.push(error) })
      ];

      expect(await room.send({ type: 'broadcast', event: 'typing', payload: {} })).toEqual({ data: 'ok', error: null });
      expect((await room.track({ online: true })).error).toBeNull();
      expect(realtime.socketId()).toBeNull();
      await tick();

      // `track()` shows the member its own state at once: that is local, not a message of the server.
      expect(received.filter((value) => !isOwnPresence(value))).toEqual([]);
      expect(errors).toEqual([]);
      expect(states).toEqual(['initialized']);
      http.expectNone((request) => request.url.includes('/broadcasting/'));
      http.expectNone((request) => request.url.includes('/realtime/v1/'));

      expect(() => {
        subscriptions.forEach((subscription) => subscription.unsubscribe());
        realtime.removeAllChannels();
      }).not.toThrow();
      TestBed.resetTestingModule();
    }
  });
});

/** The presence state a member sees of itself after `track()` (keyed by its own id). */
function isOwnPresence(value: unknown): boolean {
  return typeof value === 'object' && value !== null && Object.keys(value).every((key) => key === '5');
}
