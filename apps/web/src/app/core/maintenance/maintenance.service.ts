import { HttpClient, HttpContext } from '@angular/common/http';
import { SILENT_REQUEST } from 'src/app/core/loading/request-loading.interceptor';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { Authority } from 'src/static-data/authority.constants';
import { environment } from 'src/environments/environment';
import { Setting } from 'src/app/interfaces/setting';
import { AuthService } from 'src/app/services/auth-service';
import { SettingsService } from 'src/app/services/settings.service';

/**
 * What `GET /api/settings` says about the maintenance of the platform
 * (App\Services\Studio\MaintenanceMode): on now, or announced for later.
 */
export interface MaintenanceInfo {
  active: boolean;
  message: string | null;
  /** Planned end (ISO 8601). */
  until: string | null;
  /** Announced start (ISO 8601). */
  scheduled_at: string | null;
}

/** The 503 body of every refused request: `{maintenance: true, message, until}`. */
export interface MaintenanceRefusal {
  maintenance: true;
  message?: string | null;
  until?: string | null;
}

export const NO_MAINTENANCE: MaintenanceInfo = { active: false, message: null, until: null, scheduled_at: null };

/** Where the front stays put while a maintenance is on: administrators sign in there. */
const KEEP_ROUTES = ['/maintenance', '/admin', '/otp', '/mfa'];

/** Is this body the 503 of a maintenance (and not a gateway that is down)? */
export function isMaintenanceRefusal(status: number, body: unknown): body is MaintenanceRefusal {
  return status === 503 && typeof body === 'object' && body !== null && (body as { maintenance?: unknown }).maintenance === true;
}

/**
 * The maintenance of the platform, as the front lives it: the state learnt
 * from the settings or from a 503, the full-page `/maintenance` screen for
 * the people who are refused, the banner for the administrators and for the
 * announced window. The API decides everything; this only follows.
 */
@Injectable({ providedIn: 'root' })
export class MaintenanceService {
  private readonly http = inject(HttpClient);
  private readonly router = inject(Router);
  private readonly auth = inject(AuthService);
  private readonly settings = inject(SettingsService);

  readonly state = signal<MaintenanceInfo>(NO_MAINTENANCE);
  readonly active = computed(() => this.state().active);
  /** Announced and not started. */
  readonly announced = computed(() => !this.state().active && this.state().scheduled_at !== null);

  /** The route to go back to when the maintenance is over. */
  returnUrl: string | null = null;

  /** Did the last `refresh()` fail to reach the settings? The banner slows its pace down on it. */
  refreshFailed = false;

  constructor() {
    this.settings.settings$.subscribe((setting) => {
      if (setting?.maintenance) {
        this.adopt(setting.maintenance);
      }
    });
  }

  isAdministrator(): boolean {
    return !!this.auth.user?.roles?.some((role) => role.name === Authority.ADMIN);
  }

  /** Takes the state of the settings; a signed-in person who is not an administrator is sent to the maintenance screen. */
  adopt(info: MaintenanceInfo): void {
    this.state.set({ ...NO_MAINTENANCE, ...info });
    if (info.active && this.auth.user !== null && !this.isAdministrator()) {
      this.leaveFor();
    }
  }

  /** A request was refused with a maintenance 503. */
  enter(refusal: MaintenanceRefusal): void {
    this.state.update((current) => ({
      ...current,
      active: true,
      message: refusal.message ?? current.message,
      until: refusal.until ?? null
    }));
    if (!this.isAdministrator()) {
      this.leaveFor();
    }
  }

  /** Asks the settings again (public, never refused). Resolves to the new state. */
  async refresh(): Promise<MaintenanceInfo> {
    try {
      const setting = await firstValueFrom(this.http.get<Setting>(`${environment.apiUrl}/settings`, { context: new HttpContext().set(SILENT_REQUEST, true) }));
      this.refreshFailed = false;
      this.adopt(setting.maintenance ?? NO_MAINTENANCE);
    } catch {
      // The server cannot be reached: the state stays as it was.
      this.refreshFailed = true;
    }
    return this.state();
  }

  /** Goes back where the person was, once the maintenance is over. */
  async leave(): Promise<void> {
    const target = this.returnUrl && !this.returnUrl.startsWith('/maintenance') ? this.returnUrl : '/index';
    this.returnUrl = null;
    await this.router.navigateByUrl(target);
  }

  private leaveFor(): void {
    const url = this.router.url;
    if (KEEP_ROUTES.some((prefix) => url === prefix || url.startsWith(prefix + '/') || url.startsWith(prefix + '?'))) {
      return;
    }
    this.returnUrl = url;
    void this.router.navigate(['/maintenance']);
  }
}
