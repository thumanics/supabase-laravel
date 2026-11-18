import { Injectable, inject } from '@angular/core';
import { AuthSession, AuthUser } from '../auth-client/auth-client.types';
import { OFFLINE_MAX_AGE_MS } from './offline-cache.constants';
import { OfflineStore } from './offline-store';
import { ServerClock } from './server-clock.service';

/** Version of the stored shape: a snapshot of another version is ignored. */
const SNAPSHOT_VERSION = 1;

/**
 * What a cold start without network needs to draw the shell, and nothing
 * else: no token and no secret (the session itself is the HttpOnly cookie,
 * which JavaScript never sees), only what the application already holds in
 * memory for the toolbar, the menus and `ngx-permissions`.
 */
export interface SessionSnapshot {
  version: number;
  /** The user id as text (the API sends a number). */
  userId: string;
  /** When the server last confirmed the session (epoch ms). */
  savedAt: number;
  user: AuthUser;
  aal: AuthSession['aal'];
  nextLevel: AuthSession['nextLevel'];
}

/** Top-level fields of the user kept in the snapshot (strings, numbers, booleans). */
const USER_SCALARS = [
  'id',
  'uuid',
  'slug',
  'first_name',
  'last_name',
  'email',
  'otp_enabled',
  'session_user_second',
  'photo'
] as const;

/** Fields kept from each role / permission. */
const NAMED_ITEM_FIELDS = ['id', 'name', 'display_name', 'guard_name'] as const;

/** Field names that never go to disk, whatever object they are found in. */
const SECRET_NAME = /token|secret|password|passphrase|api_?key|cookie|csrf|jwt|credential|otp_?(code|secret)/i;

function isPrimitive(value: unknown): value is string | number | boolean {
  return typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean';
}

function pruneItems(items: unknown): Array<Record<string, string | number | boolean>> | undefined {
  if (!Array.isArray(items)) {
    return undefined;
  }
  return items
    .filter((item): item is Record<string, unknown> => typeof item === 'object' && item !== null)
    .map((item) => {
      const kept: Record<string, string | number | boolean> = {};
      for (const field of NAMED_ITEM_FIELDS) {
        const value = item[field];
        if (isPrimitive(value)) {
          kept[field] = value;
        }
      }
      return kept;
    })
    .filter((item) => typeof item['name'] === 'string');
}

/**
 * The user as the snapshot keeps it: an explicit allow-list of fields, so a
 * field added to the profile later (a token, a secret) never ends up on disk.
 * `photo` is kept only when it is a path / URL (never a File), the language
 * only as its primitive fields.
 */
export function pruneUser(user: AuthUser): AuthUser {
  const kept: Record<string, unknown> = {};
  for (const field of USER_SCALARS) {
    const value = user[field];
    if (isPrimitive(value)) {
      kept[field] = value;
    }
  }
  kept['is_blocked'] = false;
  const roles = pruneItems(user.roles);
  if (roles) {
    kept['roles'] = roles;
  }
  const permissions = pruneItems(user['permissions']);
  if (permissions) {
    kept['permissions'] = permissions;
  }
  const language = user['preferred_language'];
  if (typeof language === 'object' && language !== null) {
    const fields: Record<string, string | number | boolean> = {};
    for (const [name, value] of Object.entries(language)) {
      // Defence in depth: whatever a profile grows later, nothing that is named like a credential is written to disk.
      if (isPrimitive(value) && !SECRET_NAME.test(name)) {
        fields[name] = value;
      }
    }
    kept['preferred_language'] = fields;
  }
  return kept as AuthUser;
}

/** The text id of a user, or null when it has none. */
export function userIdText(user: AuthUser | null | undefined): string | null {
  const id: unknown = user?.id;
  if (typeof id === 'number' && Number.isFinite(id)) {
    return String(id);
  }
  return typeof id === 'string' && id !== '' ? id : null;
}

/**
 * Local snapshot of the session for a cold start without network.
 *
 * - written each time the server confirms a signed-in session (sign-in, the
 *   first read of a page load, a refresh); never for a session whose second
 *   factor is pending or whose account is blocked;
 * - read only when the boot call failed on the NETWORK, and only while it is
 *   younger than 7 days (the maximum age of the whole local copy); an expired
 *   or unreadable snapshot is deleted;
 * - deleted at sign-out, when another account signs in, and by the "clear the
 *   local copy" button.
 *
 * Every method resolves (never rejects): without IndexedDB there is simply no
 * snapshot.
 */
@Injectable({ providedIn: 'root' })
export class SessionSnapshotService {
  private readonly store = inject(OfflineStore);
  private readonly clock = inject(ServerClock);
  private queue: Promise<void> = Promise.resolve();
  /** Raised by every discard: a save asked before it is dropped. */
  private epoch = 0;

  /** Trusted clock (the server's, see `ServerClock`), overridable in tests: a device clock set back does not extend the 7 days. */
  protected now(): number {
    return this.clock.now();
  }

  /** Resolves when the pending writes are done (tests, sign-out). */
  idle(): Promise<void> {
    return this.queue;
  }

  /** Keeps the minimum of a signed-in session; ignores the others. */
  save(session: AuthSession): Promise<void> {
    const userId = userIdText(session.user);
    if (userId === null || session.mfaPending || session.user.is_blocked === true) {
      return this.queue;
    }
    const snapshot: SessionSnapshot = {
      version: SNAPSHOT_VERSION,
      userId,
      savedAt: this.now(),
      user: pruneUser(session.user),
      aal: session.aal,
      nextLevel: session.nextLevel
    };
    const epoch = this.epoch;
    return this.enqueue(async () => {
      if (epoch === this.epoch) {
        await this.store.setMeta('session', JSON.stringify(snapshot));
      }
    });
  }

  /** The snapshot as a session, or null (none, expired, unreadable, wrong version). */
  async load(): Promise<AuthSession | null> {
    await this.queue;
    // The last trusted reading, so that a cold start without network measures the 7 days with it.
    await this.clock.ready();
    try {
      const raw = await this.store.getMeta('session');
      if (raw === undefined) {
        return null;
      }
      const snapshot = JSON.parse(raw) as Partial<SessionSnapshot>;
      const valid =
        snapshot.version === SNAPSHOT_VERSION &&
        typeof snapshot.savedAt === 'number' &&
        typeof snapshot.userId === 'string' &&
        typeof snapshot.user === 'object' &&
        snapshot.user !== null &&
        userIdText(snapshot.user) === snapshot.userId;
      if (!valid || this.now() - (snapshot.savedAt as number) > OFFLINE_MAX_AGE_MS) {
        await this.clear();
        return null;
      }
      return {
        user: snapshot.user as AuthUser,
        aal: snapshot.aal === 'aal2' ? 'aal2' : 'aal1',
        nextLevel: snapshot.nextLevel === 'aal2' ? 'aal2' : 'aal1',
        mfaPending: false,
        otpId: null,
        // The last time the server said so, not now: the banner shows it.
        checkedAt: snapshot.savedAt as number
      };
    } catch {
      return null;
    }
  }

  /** Deletes the snapshot and drops the saves still waiting. */
  clear(): Promise<void> {
    this.discardPending();
    return this.enqueue(async () => {
      await this.store.removeMeta('session');
    });
  }

  /** Drops the saves still waiting, without touching what is stored (the whole store is being wiped). */
  discardPending(): void {
    this.epoch++;
  }

  private enqueue(job: () => Promise<void>): Promise<void> {
    const next = this.queue.then(job).catch(() => undefined);
    this.queue = next;
    return next;
  }
}
