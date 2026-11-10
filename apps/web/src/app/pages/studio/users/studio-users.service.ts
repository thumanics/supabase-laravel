import { Injectable, inject } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { firstValueFrom } from 'rxjs';
import {
  AdminDeviceSession,
  AuthClient,
  AuthError,
  AuthResult,
  BanState,
  InviteUserOptions,
  InvitedUser,
  toAuthError
} from 'src/app/core/auth-client';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { ReauthDialogComponent } from './reauth-dialog/reauth-dialog.component';

/** The account as GET /api/users/{slug} (UsersResource) describes it. */
export interface StudioUser {
  id: number;
  slug: string;
  first_name?: string;
  last_name?: string;
  email: string;
  is_blocked?: boolean;
  otp_enabled?: boolean;
  /** ISO date of the end of a ban still running, else null. */
  banned_until?: string | null;
  invited_at?: string | null;
  invitation_status?: 'invited' | 'accepted' | null;
}

export type BanUnit = 'm' | 'h' | 'd';

/** Durations offered by the ban form (Supabase `ban_duration` strings). */
export const BAN_PRESETS = ['1h', '24h', '7d'] as const;

/** "90" + "m" → "90m"; null when the amount is not a positive whole number. */
export function customBanDuration(amount: number | string | null, unit: BanUnit): string | null {
  const value = Number(amount);
  return Number.isInteger(value) && value > 0 ? `${value}${unit}` : null;
}

/** End of the ban when it is still running at `now`, else null. */
export function activeBanEnd(user: Pick<StudioUser, 'banned_until'> | null, now: number = Date.now()): Date | null {
  if (!user?.banned_until) {
    return null;
  }
  const end = new Date(user.banned_until);
  return Number.isNaN(end.getTime()) || end.getTime() <= now ? null : end;
}

/** "Chrome · Windows" from a user agent; the device name wins when set. */
export function deviceLabel(session: Pick<AdminDeviceSession, 'device_name' | 'user_agent' | 'kind'>): string {
  if (session.device_name) {
    return session.device_name;
  }
  const agent = session.user_agent ?? '';
  const browser = /Edg\//.test(agent)
    ? 'Edge'
    : /Firefox\//.test(agent)
      ? 'Firefox'
      : /Chrome\//.test(agent)
        ? 'Chrome'
        : /Safari\//.test(agent)
          ? 'Safari'
          : null;
  const system = /Windows/.test(agent)
    ? 'Windows'
    : /Android/.test(agent)
      ? 'Android'
      : /iPhone|iPad/.test(agent)
        ? 'iOS'
        : /Mac OS X/.test(agent)
          ? 'macOS'
          : /Linux/.test(agent)
            ? 'Linux'
            : null;
  const parts = [browser, system].filter((part): part is string => part !== null);
  return parts.length > 0 ? parts.join(' · ') : agent || session.kind;
}

/**
 * Administration of the accounts for the studio "users" screens, on top of
 * `AuthClient.admin` (packages/auth /auth/v1/admin/*). Every write needs a
 * recent authentication: when the API answers `reauthentication_required`
 * the password is asked once and the action is retried.
 */
@Injectable({ providedIn: 'root' })
export class StudioUsersService {
  private readonly auth = inject(AuthClient);
  private readonly api = inject(GenericApiService);
  private readonly dialog = inject(MatDialog);

  async loadUser(slug: string): Promise<AuthResult<StudioUser>> {
    try {
      const response = await firstValueFrom(this.api.getOne<StudioUser>('users', slug));
      const data = Array.isArray(response.data) ? response.data[0] : response.data;
      return data ? { data, error: null } : { data: null, error: new AuthError('User not found.', 404, 'not_found') };
    } catch (error) {
      return { data: null, error: toAuthError(error) };
    }
  }

  invite(email: string, options: InviteUserOptions = {}): Promise<AuthResult<InvitedUser>> {
    return this.sensitive(() => this.auth.admin.inviteUserByEmail(email, options));
  }

  listSessions(userId: number): Promise<AuthResult<AdminDeviceSession[]>> {
    return this.auth.admin.listUserSessions(userId);
  }

  revokeSession(userId: number, sessionId: string): Promise<AuthResult<{ id: string }>> {
    return this.sensitive(() => this.auth.admin.revokeUserSession(userId, sessionId));
  }

  revokeAllSessions(userId: number): Promise<AuthResult<{ revoked: number }>> {
    return this.sensitive(() => this.auth.admin.revokeAllUserSessions(userId));
  }

  resetMfa(userId: number): Promise<AuthResult<{ message: string }>> {
    return this.sensitive(() => this.auth.admin.resetUserFactors(userId));
  }

  ban(userId: number, duration: string): Promise<AuthResult<BanState>> {
    return this.sensitive(() => this.auth.admin.banUser(userId, duration));
  }

  unban(userId: number): Promise<AuthResult<BanState>> {
    return this.sensitive(() => this.auth.admin.unbanUser(userId));
  }

  /** Run the action; on `reauthentication_required`, ask the password and retry once. */
  private async sensitive<T>(action: () => Promise<AuthResult<T>>): Promise<AuthResult<T>> {
    const first = await action();
    if (first.error?.code !== 'reauthentication_required') {
      return first;
    }
    const ref = this.dialog.open<ReauthDialogComponent, void, boolean>(ReauthDialogComponent, {
      width: '420px',
      maxWidth: '95vw'
    });
    if ((await firstValueFrom(ref.afterClosed())) !== true) {
      return first;
    }
    return action();
  }
}
