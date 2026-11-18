import { Injectable, effect, inject, untracked } from '@angular/core';
import { ConnectivityService } from '../offline/connectivity.service';
import { OfflineCache } from '../offline/offline-cache.service';
import { OfflineStore } from '../offline/offline-store';
import { MODULE_RECORDS_TABLE, OutboxError } from '../offline/outbox-model';
import { OutboxService } from '../offline/outbox.service';
import { ModuleRegistryService } from './module-registry.service';
import { ModuleDefinition } from './module.model';

/**
 * Keeps the records on the device in step with the modules the account may open (step 7).
 *
 * Nothing is written to the journal of `module_records` when a module is disabled or a role is taken away, so the
 * pull never says that its records left: without this they would stay readable for up to the periodic check. As
 * soon as the server ANSWERS a manifest (`ModuleRegistryService.confirmed`: a failed load is not an answer and
 * closes nothing), the records of every module that is no longer in it are removed from the copy, what is queued on
 * them is refused with the reason, and a visibility check of the table is owed. The manifest is also read again
 * when the server becomes reachable, so that a change made while the device was away is seen at once.
 */
@Injectable({ providedIn: 'root' })
export class ModuleAccessService {
  private readonly registry = inject(ModuleRegistryService);
  private readonly store = inject(OfflineStore);
  private readonly cache = inject(OfflineCache);
  private readonly outbox = inject(OutboxService);
  private readonly connectivity = inject(ConnectivityService);
  private lastOnline = this.connectivity.online();

  constructor() {
    effect(() => {
      const answers = this.registry.confirmed();
      if (answers > 0) {
        untracked(() => void this.apply(this.registry.snapshot()));
      }
    });

    // The server is back: the manifest is read again (only once a first one was read for this session).
    effect(() => {
      const online = this.connectivity.online();
      untracked(() => {
        if (online && !this.lastOnline && this.registry.confirmed() > 0) {
          this.registry.reload().subscribe();
        }
        this.lastOnline = online;
      });
    });
  }

  /** Removes the records of the modules `modules` (the manifest as the server just gave it) no longer lists. */
  async apply(modules: readonly ModuleDefinition[]): Promise<number> {
    const owner = this.cache.captureOwner();
    if (owner === null) {
      return 0;
    }
    try {
      if ((await this.store.getMeta('owner')) !== owner.userId) {
        return 0;
      }
      const open = new Set(modules.filter((module) => module.isEnabled && module.dataSource !== 'resource').map((module) => module.id));
      const held = new Set<number>();
      for (const stored of await this.store.listRows(MODULE_RECORDS_TABLE)) {
        const id = stored.row['module_id'];
        if (typeof id === 'number') {
          held.add(id);
        }
      }
      const closed = [...held].filter((id) => !open.has(id));
      if (closed.length === 0) {
        return 0;
      }
      const error: OutboxError = {
        code: 'module_unavailable',
        message: this.outbox.message('outbox.reason.module_unavailable'),
        details: null
      };
      let removed = 0;
      await this.cache.commit(owner, async () => {
        removed = (await this.store.dropModules(owner.userId, closed, error)).rows;
      });
      return removed;
    } catch {
      return 0;
    }
  }
}
