import { Injectable, NgZone, inject } from '@angular/core';
import { Observable, Subject, Subscription, debounceTime, filter, map } from 'rxjs';
import { WebsocketService } from './websocket.service';
import { AuthService } from './auth-service';
import { NavigationLoaderService } from '../core/navigation/navigation-loader.service';
import { AuthClient } from '../core/auth-client/auth-client.service';
import { RealtimeClient } from '../core/realtime-client/realtime-client.service';

/** Payload of App\Events\MenuTreeChanged on the private `menus` channel. */
interface MenuTreeChangedPayload {
  action?: string;
  exclude_user_id?: number;
  timestamp?: string;
}

/** A change of the menu tree, pushed on the private `menus` channel. */
export interface MenuChange {
  action: string;
}

/**
 * Reloads the sidebar when the menu tree changes.
 *
 * The `menus.updated` event carries no menu (one broadcast shared by every
 * role): each change triggers a reload of GET /api/user-menus, which returns
 * the reader's own menus. A burst of changes (a multi-row write, a module and
 * its menu entry) is collapsed into one reload, after the last one, so the
 * sidebar never stays on an intermediate state.
 *
 * The channel is read through the RealtimeClient: joined once the session is
 * open, left on sign-out, joined again at the next sign-in. The author of
 * the change (`exclude_user_id`) already reloaded its own sidebar.
 */
@Injectable({
  providedIn: 'root'
})
export class MenuRealtimeService {
  private readonly websocketService = inject(WebsocketService);
  private readonly authService = inject(AuthService);
  private readonly authClient = inject(AuthClient);
  private readonly realtime = inject(RealtimeClient);
  private readonly navigationLoader = inject(NavigationLoaderService);
  private readonly zone = inject(NgZone);

  private static readonly RELOAD_DELAY_MS = 300;

  private readonly _menuUpdated = new Subject<MenuChange>();
  readonly menuUpdated$ = this._menuUpdated.asObservable();

  private wsSubscription: Subscription | null = null;

  constructor() {
    this.initMenuUpdatesListener();
  }

  private initMenuUpdatesListener(): void {
    this.wsSubscription = this.realtime
      .channel('menus', { kind: 'private' })
      .on<MenuTreeChangedPayload>('broadcast', { event: 'menus.updated' })
      .pipe(
        filter((message) => {
          const userId = this.authClient.user()?.id;
          return !(userId && message.payload?.exclude_user_id === userId);
        }),
        map((message): MenuChange => ({ action: message.payload?.action || 'updated' })),
        debounceTime(MenuRealtimeService.RELOAD_DELAY_MS)
      )
      .subscribe({
        next: (change) => {
          this.zone.run(() => {
            this.reloadMenus();
            this._menuUpdated.next(change);
          });
        },
        error: (error) => {
          console.error('Error in menu realtime updates:', error);
        }
      });
  }

  /** Reads the sidebar again (GET /api/user-menus). */
  public reloadMenus(): void {
    const userRoles = this.authService.getRolesNames();
    if (userRoles && userRoles.length > 0) {
      const unreadCount$ = this.websocketService.unreadCountNotificationSubject;
      this.navigationLoader.reloadMenusOnly(userRoles, unreadCount$);
    }
  }

  public getMenuUpdates(): Observable<MenuChange> {
    return this.menuUpdated$;
  }

  public destroy(): void {
    if (this.wsSubscription) {
      this.wsSubscription.unsubscribe();
      this.wsSubscription = null;
    }
  }
}
