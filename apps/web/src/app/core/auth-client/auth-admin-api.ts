import { HttpClient } from '@angular/common/http';
import { runAuthRequest } from './auth-http';
import {
  AdminDeviceSession,
  AuthResult,
  BanDuration,
  BanState,
  InviteUserOptions,
  InvitedUser
} from './auth-client.types';

type UserId = number | string;

/**
 * `auth.admin` of supabase-js against packages/auth `/auth/v1/admin/*`
 * (role admin; every write also needs a recent authentication, error code
 * `reauthentication_required` → `AuthClient.reauthenticate()` then retry):
 *
 *   await auth.admin.inviteUserByEmail('ada@example.com', { role: 'user' });
 *   await auth.admin.banUser(userId, '24h');
 *
 * Sources: https://supabase.com/docs/reference/javascript/auth-admin-inviteuserbyemail,
 * https://supabase.com/docs/reference/javascript/auth-admin-updateuserbyid (ban_duration),
 * https://supabase.com/docs/reference/javascript/auth-admin-mfa-deletefactor.
 */
export class AuthAdminApi {
  constructor(
    private readonly http: HttpClient,
    private readonly url: string
  ) {}

  /** Create the unconfirmed account (or re-invite a pending one) and e-mail its single-use link. */
  inviteUserByEmail(email: string, options: InviteUserOptions = {}): Promise<AuthResult<InvitedUser>> {
    return runAuthRequest(
      this.http.post<InvitedUser>(`${this.url}/admin/invite`, {
        email,
        role: options.role ?? null,
        first_name: options.firstName ?? null,
        last_name: options.lastName ?? null
      }),
      (res) => ({ user: res.user, reinvited: res.reinvited === true })
    );
  }

  /** Devices of the account. */
  listUserSessions(userId: UserId): Promise<AuthResult<AdminDeviceSession[]>> {
    return runAuthRequest(
      this.http.get<{ sessions: AdminDeviceSession[] }>(`${this.user(userId)}/sessions`),
      (res) => res.sessions
    );
  }

  /** Revoke one device: its cookie or tokens stop working at once. */
  revokeUserSession(userId: UserId, sessionId: string): Promise<AuthResult<{ id: string }>> {
    return runAuthRequest(this.http.delete(`${this.user(userId)}/sessions/${encodeURIComponent(sessionId)}`), () => ({
      id: sessionId
    }));
  }

  /** Revoke every device of the account. */
  revokeAllUserSessions(userId: UserId): Promise<AuthResult<{ revoked: number }>> {
    return runAuthRequest(this.http.delete<{ revoked?: number }>(`${this.user(userId)}/sessions`), (res) => ({
      revoked: res.revoked ?? 0
    }));
  }

  /** Remove every second factor of the account (lost phone). */
  resetUserFactors(userId: UserId): Promise<AuthResult<{ message: string }>> {
    return runAuthRequest(this.http.delete<{ message?: string }>(`${this.user(userId)}/factors`), (res) => ({
      message: res.message ?? ''
    }));
  }

  /** Temporary ban: refused at login and refresh until the date, sessions closed. */
  banUser(userId: UserId, duration: BanDuration): Promise<AuthResult<BanState>> {
    return runAuthRequest(this.http.post<BanState>(`${this.user(userId)}/ban`, { duration }), (res) => ({
      banned_until: res.banned_until ?? null
    }));
  }

  unbanUser(userId: UserId): Promise<AuthResult<BanState>> {
    return runAuthRequest(this.http.post<BanState>(`${this.user(userId)}/unban`, {}), () => ({ banned_until: null }));
  }

  private user(userId: UserId): string {
    return `${this.url}/admin/users/${encodeURIComponent(String(userId))}`;
  }
}
