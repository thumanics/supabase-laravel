import { DestroyRef, Injectable, InjectionToken, NgZone, effect, inject, untracked } from '@angular/core';
import { Subscription } from 'rxjs';
import { AuthClient } from '../auth-client';
import { RealtimeClient } from '../realtime-client';
import { ConnectivityService } from './connectivity.service';
import { OfflineCache } from './offline-cache.service';
import { SyncService } from './sync.service';

/**
 * The synchronised tables whose `postgres_changes` wake a pull. A table is only listed here once an
 * administrator PUBLISHED it for realtime (`realtime.publications` + `php artisan realtime:sync`): subscribing to an
 * unpublished table is refused by the server at every sign-in. None is published today (only the chat tables are),
 * so the wake-up that does not depend on that - the socket coming back, the network returning, the tab becoming
 * visible, the 5 minute pull - is what keeps the copy current; this list is the one place to add a table to.
 */
export const SYNC_WAKE_TABLES = new InjectionToken<readonly string[]>('SYNC_WAKE_TABLES', {
  providedIn: 'root',
  factory: () => []
});

/** A burst of events is one pull, after this much calm. */
export const WAKE_DEBOUNCE_MS = 300;

/**
 * Realtime only WAKES the synchronisation, it never writes to the local copy (step 7, section 8.2 of the design).
 *
 *  - the socket comes back (`connected` after an interruption): one pull of every table, at once;
 *  - an event for a published synchronised table: one pull of that table, after a short calm (a burst is one pull);
 *  - the pull cursor is the only truth: whatever was missed while the socket was down is read again from the
 *    journal, so there is no gap to detect, and an event applied twice or never changes nothing;
 *  - an event is a signal for the SIGNED-IN user: the subscriptions follow the session (they are dropped on a
 *    sign-out or a user switch) and the pull itself is made, and applied, for the user captured when it leaves
 *    (`SyncService`, `OfflineCache.commit`): an event can never put a row in another user's copy.
 */
@Injectable({ providedIn: 'root' })
export class RealtimeWakeService {
  private readonly realtime = inject(RealtimeClient);
  private readonly sync = inject(SyncService);
  private readonly auth = inject(AuthClient);
  private readonly cache = inject(OfflineCache);
  private readonly connectivity = inject(ConnectivityService);
  private readonly tables = inject(SYNC_WAKE_TABLES);
  private readonly zone = inject(NgZone);

  private subscriptions: Subscription[] = [];
  private bound: string | null = null;
  private pending = new Set<string>();
  private timer: ReturnType<typeof setTimeout> | null = null;
  private seenDown = false;

  constructor() {
    // The socket: a return from any state other than `connected` re-reads every table.
    const state = this.realtime.connectionState$.subscribe((current) => {
      if (current === 'connected') {
        if (this.seenDown) {
          this.seenDown = false;
          this.wake();
        }
      } else if (current !== 'initialized' && current !== 'connecting') {
        this.seenDown = true;
      }
    });

    // The subscriptions belong to the session.
    effect(() => {
      const userId = this.auth.user()?.id;
      untracked(() => this.follow(userId === undefined || userId === null ? null : String(userId)));
    });

    inject(DestroyRef).onDestroy(() => {
      state.unsubscribe();
      this.unfollow();
      this.cancel();
    });
  }

  /** One pull of everything now (the socket is back). */
  wake(): void {
    if (this.auth.user() !== null && this.connectivity.online()) {
      void this.sync.syncAll();
    }
  }

  /** An event of a table: one pull of that table after a calm. */
  private touch(table: string, userId: string): void {
    // The session this event was received for is still the one signed in.
    if (this.cache.currentUserId() !== userId) {
      return;
    }
    this.pending.add(table);
    if (this.timer !== null) {
      return;
    }
    this.zone.runOutsideAngular(() => {
      this.timer = setTimeout(() => {
        this.timer = null;
        const tables = [...this.pending];
        this.pending.clear();
        this.zone.run(() => {
          if (this.cache.currentUserId() === userId && this.connectivity.online()) {
            // One run: the sync service queues what is asked while it is running.
            for (const table of tables) {
              void this.sync.syncAll(table);
            }
          }
        });
      }, WAKE_DEBOUNCE_MS);
    });
  }

  private follow(userId: string | null): void {
    if (userId === this.bound) {
      return;
    }
    this.unfollow();
    this.cancel();
    this.bound = userId;
    if (userId === null) {
      return;
    }
    for (const table of this.tables) {
      this.subscriptions.push(
        this.realtime
          .channel(table)
          .on('postgres_changes', { event: '*', table })
          .subscribe({
            next: () => this.touch(table, userId),
            // Not published, or refused: the other wake-ups remain. Never an error on screen.
            error: () => undefined
          })
      );
    }
  }

  private unfollow(): void {
    this.subscriptions.forEach((subscription) => subscription.unsubscribe());
    this.subscriptions = [];
    this.bound = null;
  }

  private cancel(): void {
    if (this.timer !== null) {
      clearTimeout(this.timer);
      this.timer = null;
    }
    this.pending.clear();
  }
}
