import { Injectable, NgZone } from '@angular/core';
import { Observable, Subject, Subscription, debounceTime, map } from 'rxjs';
import { WebsocketService } from './websocket.service';
import { AuthService } from './auth-service';
import { NavigationLoaderService } from '../core/navigation/navigation-loader.service';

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
 */
@Injectable({
  providedIn: 'root'
})
export class MenuRealtimeService {
  private static readonly RELOAD_DELAY_MS = 300;

  private readonly _menuUpdated = new Subject<MenuChange>();
  readonly menuUpdated$ = this._menuUpdated.asObservable();

  private wsSubscription: Subscription | null = null;

  constructor(
    private readonly websocketService: WebsocketService,
    private readonly authService: AuthService,
    private readonly navigationLoader: NavigationLoaderService,
    private readonly zone: NgZone
  ) {
    this.initMenuUpdatesListener();
  }

  private initMenuUpdatesListener(): void {
    this.wsSubscription = this.websocketService
      .listenForMenuUpdates()
      .pipe(
        map((event): MenuChange => ({ action: event.action || 'updated' })),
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

  private reloadMenus(): void {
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
