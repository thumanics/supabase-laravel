import { HttpClient } from '@angular/common/http';
import { Injectable, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { environment } from 'src/environments/environment';

/** localStorage key: the moment the browser signed out WITHOUT the server hearing of it. */
export const PENDING_SIGNOUT_KEY = 'pending_signout_at';

/**
 * A sign-out (or an idle lock) done while the server could not be reached
 * ends the session in this browser only: the server session, whose cookie the
 * browser still holds, stays valid. When the network came back the next
 * `/authenticate` would silently sign the person back in on a shared device.
 * This flag remembers that the server still has to be told. It survives a
 * reload and a tab close (localStorage) and holds no secret, only a date.
 *
 * While it is set nothing may establish a session: the snapshot is not
 * restored, `/authenticate` is not asked, a sign-in waits. Before any session
 * check the sign-out is replayed (`POST /logout` with the cookie); only an
 * answer of the server (2xx, 401, 419: the session is gone either way) clears
 * the flag. A network failure keeps it.
 */
@Injectable({ providedIn: 'root' })
export class PendingSignOutService {
  private readonly http = inject(HttpClient);
  private readonly url = `${environment.apiUrl.replace(/\/+$/, '')}/logout`;
  private readonly flag = signal(read());
  private inFlight: Promise<'done' | 'offline'> | null = null;

  /** Reactive view of the flag (the login page shows a notice while it is set). */
  readonly pending = this.flag.asReadonly();

  constructor() {
    // Another tab set or cleared it.
    window.addEventListener('storage', (event) => {
      if (event.key === PENDING_SIGNOUT_KEY || event.key === null) {
        this.flag.set(read());
      }
    });
  }

  /** Read from the storage each time: another tab may have changed it. */
  isPending(): boolean {
    const value = read();
    if (value !== this.flag()) {
      this.flag.set(value);
    }
    return value;
  }

  /** The session ended here without the server's confirmation. */
  mark(): void {
    try {
      localStorage.setItem(PENDING_SIGNOUT_KEY, String(Date.now()));
    } catch {
      // Storage blocked: nothing more can be done.
    }
    this.flag.set(true);
  }

  /** The server answered (or a new sign-in replaced the old session): nothing is owed any more. */
  clear(): void {
    try {
      localStorage.removeItem(PENDING_SIGNOUT_KEY);
    } catch {
      // Same.
    }
    this.flag.set(false);
  }

  /**
   * Tells the server to end the session. 'done': it answered with 2xx, 401 or
   * 419, the flag is cleared. 'offline': it could not be reached (or failed),
   * the flag stays. Concurrent callers share one request. Nothing pending: 'done'.
   */
  replay(): Promise<'done' | 'offline'> {
    if (!this.isPending()) {
      return Promise.resolve('done');
    }
    this.inFlight ??= firstValueFrom(this.http.post(this.url, {}))
      .then(() => 'done' as const)
      .catch((error: unknown) => {
        const status = (error as { status?: number } | null)?.status;
        return status === 401 || status === 419 ? ('done' as const) : ('offline' as const);
      })
      .then((outcome) => {
        if (outcome === 'done') {
          this.clear();
        }
        return outcome;
      })
      .finally(() => {
        this.inFlight = null;
      });
    return this.inFlight;
  }
}

function read(): boolean {
  try {
    return localStorage.getItem(PENDING_SIGNOUT_KEY) !== null;
  } catch {
    return false;
  }
}
