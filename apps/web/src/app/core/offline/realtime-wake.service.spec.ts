import { signal } from '@angular/core';
import { TestBed, fakeAsync, tick } from '@angular/core/testing';
import { BehaviorSubject, Subject } from 'rxjs';
import { AuthClient } from '../auth-client';
import { RealtimeClient } from '../realtime-client';
import { ConnectivityService } from './connectivity.service';
import { OfflineCache } from './offline-cache.service';
import { RealtimeWakeService, SYNC_WAKE_TABLES, WAKE_DEBOUNCE_MS } from './realtime-wake.service';
import { SyncService } from './sync.service';

/** Realtime wakes the pull; it never writes the copy. The pull cursor is the only truth. */
describe('RealtimeWakeService', () => {
  let state: BehaviorSubject<string>;
  let events: Record<string, Subject<unknown>>;
  let subscribed: string[];
  let unsubscribed: string[];
  let syncAll: jasmine.Spy;
  let user: ReturnType<typeof signal<{ id: string } | null>>;
  let current: string | null;
  let online: ReturnType<typeof signal<boolean>>;

  const build = (tables: readonly string[]) => {
    state = new BehaviorSubject<string>('connected');
    events = {};
    subscribed = [];
    unsubscribed = [];
    syncAll = jasmine.createSpy('syncAll').and.resolveTo();
    user = signal<{ id: string } | null>({ id: 'user-a' });
    current = 'user-a';
    online = signal(true);
    TestBed.configureTestingModule({
      providers: [
        { provide: SYNC_WAKE_TABLES, useValue: tables },
        {
          provide: RealtimeClient,
          useValue: {
            connectionState$: state.asObservable(),
            channel: (topic: string) => ({
              on: () => {
                const subject = new Subject<unknown>();
                events[topic] = subject;
                return {
                  subscribe: (observer: { next: (value: unknown) => void }) => {
                    subscribed.push(topic);
                    const inner = subject.subscribe(observer.next);
                    return { unsubscribe: () => (unsubscribed.push(topic), inner.unsubscribe()) };
                  }
                };
              }
            })
          }
        },
        { provide: SyncService, useValue: { syncAll } },
        { provide: AuthClient, useValue: { user } },
        { provide: OfflineCache, useValue: { currentUserId: () => current } },
        { provide: ConnectivityService, useValue: { online } }
      ]
    });
    TestBed.inject(RealtimeWakeService);
    TestBed.tick();
  };

  describe('the socket', () => {
    beforeEach(() => build([]));

    it('does not pull for the first connection, and pulls every table when the socket comes back', () => {
      expect(syncAll).not.toHaveBeenCalled();

      state.next('unavailable');
      state.next('connecting');
      state.next('connected');

      expect(syncAll).toHaveBeenCalledOnceWith();
    });

    it('does not pull again for a connection that was never down', () => {
      state.next('connected');
      state.next('connected');

      expect(syncAll).not.toHaveBeenCalled();
    });

    it('does not pull without a session or a network', () => {
      state.next('disconnected');
      online.set(false);
      state.next('connected');
      expect(syncAll).not.toHaveBeenCalled();

      state.next('failed');
      online.set(true);
      user.set(null);
      state.next('connected');
      expect(syncAll).not.toHaveBeenCalled();
    });
  });

  describe('the events of a published table', () => {
    beforeEach(() => build(['categories']));

    it('a burst of events is one pull of that table after a calm', fakeAsync(() => {
      events['categories'].next({ type: 'INSERT' });
      events['categories'].next({ type: 'UPDATE' });
      events['categories'].next({ type: 'DELETE' });
      tick(WAKE_DEBOUNCE_MS - 1);
      expect(syncAll).not.toHaveBeenCalled();

      tick(1);

      expect(syncAll).toHaveBeenCalledOnceWith('categories');
    }));

    it('writes nothing itself: the only thing it does with an event is to ask for a pull', fakeAsync(() => {
      events['categories'].next({ type: 'UPDATE', record: { id: 1, name: 'would be applied' } });
      tick(WAKE_DEBOUNCE_MS);

      expect(syncAll.calls.allArgs()).toEqual([['categories']]);
    }));

    it('an event for a session that is no longer the signed-in one wakes nothing', fakeAsync(() => {
      events['categories'].next({ type: 'UPDATE' });
      current = 'user-b';
      tick(WAKE_DEBOUNCE_MS);

      expect(syncAll).not.toHaveBeenCalled();
    }));

    it('stops listening when the user signs out, and listens again for the next one', () => {
      user.set(null);
      TestBed.tick();
      expect(unsubscribed).toEqual(['categories']);

      user.set({ id: 'user-b' });
      TestBed.tick();
      expect(subscribed).toEqual(['categories', 'categories']);
    });
  });
});
