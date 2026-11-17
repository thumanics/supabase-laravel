import { Injectable, inject } from '@angular/core';
import { SessionErrorHandler } from '../../interceptors/error.interceptor';
import { AuthClient } from '../auth-client/auth-client.service';

/**
 * What to do when the idle period of the session has elapsed.
 *
 * The server is the judge: while it answers that the session is valid the
 * user simply continues ('continue': a false alarm after an OS sleep). When it
 * cannot be reached the answer is NOT "continue": an unattended device without
 * network would never lock. The session is ended LOCALLY ('locked': in-memory
 * session, snapshot and offline copy dropped, login page, "session expired"
 * message) and the user signs in again when the network is back. When the
 * server refuses or fails, the normal sign-out applies ('logout').
 */
@Injectable({ providedIn: 'root' })
export class IdleTimeoutService {
  private readonly auth = inject(AuthClient);
  private readonly sessions = inject(SessionErrorHandler);

  async onIdleElapsed(): Promise<'continue' | 'logout' | 'locked'> {
    const outcome = await this.auth.verifyWithServer();
    if (outcome === 'confirmed') {
      return 'continue';
    }
    if (outcome === 'unreachable') {
      this.sessions.endSessionLocally();
      return 'locked';
    }
    return 'logout';
  }
}
