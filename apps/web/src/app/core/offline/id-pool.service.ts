import { HttpClient } from '@angular/common/http';
import { Injectable, Injector, effect, inject, signal, untracked } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { AuthClient } from '../auth-client';
import { AccountStateService } from './account-state.service';
import { ServerClock } from './server-clock.service';
import { ConnectivityService } from './connectivity.service';
import { OfflineCache } from './offline-cache.service';
import { OfflineStore } from './offline-store';
import { ModuleRegistryService } from '../modules/module-registry.service';
import { MODULE_RECORDS_TABLE, OUTBOX_INSERT_TABLES } from './outbox-model';
import { SYNC_API_URL } from './sync.service';

/** Ids asked per request (the server gives at most 100). */
export const POOL_BLOCK_SIZE = 50;

/** Below this many ids a table is topped up (while online). */
export const POOL_LOW_WATER = 20;

/** What `POST /sync/v1/reserve` answers. */
interface ReserveResponse {
  user: string;
  table: string;
  ids: number[];
  expires_at: string;
  server_time?: string;
}

/**
 * The reserved ids of the signed-in user, one pool per table whose keys are an
 * integer sequence (step 4). A row created without a network takes its key
 * from here; the server accepts that key once, only from this user (see
 * `ReservationService` of the API).
 *
 * Refilled while online and below the low-water mark, and at sign-in. The user
 * and the clear-count are captured BEFORE the request leaves: a block that
 * comes back after a sign-out or a user switch is dropped, never stored for
 * the new user, and the answer must name the very user it was asked for.
 */
@Injectable({ providedIn: 'root' })
export class IdPoolService {
  private readonly injector = inject(Injector);
  private readonly http = inject(HttpClient);
  private readonly baseUrl = inject(SYNC_API_URL);
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly auth = inject(AuthClient);
  private readonly connectivity = inject(ConnectivityService);
  private readonly clock = inject(ServerClock);
  private readonly account = inject(AccountStateService);

  /** Ids held per table by the signed-in user. */
  readonly levels = signal<Record<string, number>>({});

  private refilling: Promise<void> | null = null;

  constructor() {
    // At sign-in, when the server is back, and whenever the copy changes (an id was taken).
    effect(() => {
      // The modules the account may create records in decide whether `module_records` needs a pool (read here to follow it).
      this.createsRecords();
      this.auth.user();
      this.connectivity.online();
      this.auth.offlineSession();
      this.cache.revision();
      untracked(() => void this.refill());
    });
  }

  /** The tables that need a pool. */
  tables(): string[] {
    return Object.entries(OUTBOX_INSERT_TABLES)
      .filter(([, kind]) => kind === 'int')
      .map(([table]) => table)
      // The records of the modules: only for an account that has a module it may create records in (the server
      // refuses the reservation of everybody else, and asking at every sign-in would only collect refusals).
      .filter((table) => table !== MODULE_RECORDS_TABLE || this.createsRecords());
  }

  /** Whether the manifest of the signed-in account has a managed module whose `create` action is open. */
  private createsRecords(): boolean {
    try {
      return this.injector
        .get(ModuleRegistryService)
        .modules()
        .some((module) => module.isEnabled && module.dataSource !== 'resource' && module.actions.create === true);
    } catch {
      return false;
    }
  }

  /** Reads the levels of the signed-in user from the store. */
  async refreshLevels(): Promise<void> {
    const userId = this.cache.currentUserId();
    try {
      this.levels.set(userId === null ? {} : await this.store.poolLevels(userId, this.cache.timestamp()));
    } catch {
      this.levels.set({});
    }
  }

  /** Tops up every table below the low-water mark; one run at a time. */
  refill(): Promise<void> {
    if (this.refilling !== null) {
      return this.refilling;
    }
    this.refilling = this.run().finally(() => {
      this.refilling = null;
    });
    return this.refilling;
  }

  private async run(): Promise<void> {
    await this.refreshLevels();
    if (
      this.auth.user() === null ||
      !this.auth.isAuthenticated() ||
      this.auth.offlineSession() ||
      this.auth.signOutPending() ||
      this.account.suspended() ||
      this.connectivity.browserOffline() ||
      !this.connectivity.online()
    ) {
      return;
    }
    for (const table of this.tables()) {
      if ((this.levels()[table] ?? 0) < POOL_LOW_WATER) {
        await this.reserve(table);
      }
    }
  }

  private async reserve(table: string): Promise<void> {
    // Whose ids these are, BEFORE the request leaves.
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return;
    }
    try {
      const response = await firstValueFrom(
        this.http.post<ReserveResponse>(`${this.baseUrl}/reserve`, { table, count: POOL_BLOCK_SIZE }, { withCredentials: true })
      );
      this.clock.observe(response.server_time);
      // The cookie is shared by every tab: the ids are for the account that holds the session now.
      if (String(response.user) !== owner.userId || response.table !== table || !Array.isArray(response.ids)) {
        return;
      }
      const ids = response.ids.filter((id) => Number.isSafeInteger(id) && id > 0);
      const expiresAt = Date.parse(response.expires_at);
      if (ids.length === 0 || !Number.isFinite(expiresAt)) {
        return;
      }
      await this.cache.commit(owner, async () => {
        await this.store.poolAdd(owner.userId, table, ids, expiresAt);
      });
    } catch (error) {
      // Offline, refused, capped: the pool stays as it is, tried again later. A suspended account is wiped.
      await this.account.onRefusal(error, { owner }).catch(() => null);
    }
    await this.refreshLevels();
  }
}
