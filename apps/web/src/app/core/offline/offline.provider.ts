import { EnvironmentProviders, inject, isDevMode, makeEnvironmentProviders, provideAppInitializer } from '@angular/core';
import { AuthClient } from '../auth-client';
import { PLATFORM_CONSOLE } from '../platform-console';
import { AccountStateService } from './account-state.service';
import { ServerClock } from './server-clock.service';
import { StorageBudgetService } from './storage-budget.service';
import { IdPoolService } from './id-pool.service';
import { OfflineCache } from './offline-cache.service';
import { OfflineFilesService } from './offline-files.service';
import { OfflineSessionService } from './offline-session.service';
import { ModuleAccessService } from '../modules/module-access.service';
import { PushService } from './push.service';
import { RealtimeWakeService } from './realtime-wake.service';
import { SyncService } from './sync.service';

/**
 * Wires the offline layer to the application:
 *
 * - the local copy follows the session: a sign-out clears it, a different user
 *   signing in on the same browser clears it, the same user keeps it. A network
 *   failure is not an auth event (the AuthClient only signs out on a 401), so it
 *   never reaches this code;
 * - a session restored from the local snapshot (cold start without network) is
 *   confirmed for real when the network returns (`OfflineSessionService`);
 * - the application shell service worker is registered, in production builds
 *   only. In `ng serve` (dev mode) the shell is not cached and nothing is
 *   registered.
 *
 * On the console of the platform (`PLATFORM_CONSOLE`) none of the services
 * above is started: only the shell worker is registered.
 */
export function provideOfflineSupport(): EnvironmentProviders {
  return makeEnvironmentProviders([
    provideAppInitializer(() => {
      // The console of the platform holds no copy of a project and has no
      // project API to synchronise with: only the shell cache is kept.
      if (inject(PLATFORM_CONSOLE)) {
        registerShellWorker();
        return;
      }
      const cache = inject(OfflineCache);
      const auth = inject(AuthClient);
      const account = inject(AccountStateService);
      // The trusted time of every age window: read back before anything is measured with it.
      void inject(ServerClock).ready();
      // The room the copy takes, trimmed in a defined order when over budget.
      inject(StorageBudgetService);
      // Confirms a session restored from the snapshot as soon as the server answers.
      inject(OfflineSessionService);
      // Keeps the per-table copy current: at sign-in, when the server returns, on an interval.
      inject(SyncService);
      // The records of a module the account may no longer open leave the copy as soon as the manifest says so.
      inject(ModuleAccessService);
      // The socket coming back (and, for published tables, an event) wakes a pull: realtime never writes the copy.
      inject(RealtimeWakeService);
      // Sends what was edited without a network, once the server is reachable and the session confirmed.
      inject(PushService);
      // Keeps a reserve of ids to create rows with while offline (refilled while online).
      inject(IdPoolService);
      // The files kept available offline are checked against the server's version when it comes back.
      inject(OfflineFilesService);

      auth.onAuthStateChange((event, session) => {
        if (event === 'SIGNED_OUT') {
          void cache.onSignedOut();
        } else if (session?.user?.id) {
          if (event === 'SIGNED_IN') {
            account.reset();
          }
          void cache.bindUser(String(session.user.id));
        }
      });

      registerShellWorker();
    })
  ]);
}

function registerShellWorker(): void {
  if (isDevMode() || typeof navigator === 'undefined' || !('serviceWorker' in navigator)) {
    return;
  }
  // After the page has loaded, so that it never competes with the first paint.
  const register = () => {
    navigator.serviceWorker.register('service-worker.js').catch(() => undefined);
  };
  if (document.readyState === 'complete') {
    register();
  } else {
    window.addEventListener('load', register, { once: true });
  }
}
