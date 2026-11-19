import {
  Component,
  DestroyRef,
  HostBinding,
  inject,
  OnInit,
  ChangeDetectionStrategy
} from '@angular/core';
import { VexLayoutService } from '@vex/services/vex-layout.service';
import { VexConfigService } from '@vex/config/vex-config.service';
import { filter, map, startWith } from 'rxjs/operators';
import { NavigationService } from '../../../core/navigation/navigation.service';
import { Observable } from 'rxjs';
import { NavigationComponent } from '../navigation/navigation.component';
import { ToolbarUserComponent } from './toolbar-user/toolbar-user.component';
import { NgxPermissionsModule } from 'ngx-permissions';
import { ToolbarNotificationsComponent } from './toolbar-notifications/toolbar-notifications.component';
import { NavigationItemComponent } from '../navigation/navigation-item/navigation-item.component';
import { NavigationEnd, Router, RouterLink } from '@angular/router';
import { AsyncPipe } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { NavigationItem } from '../../../core/navigation/navigation-item.interface';
import { checkRouterChildsData } from '@vex/utils/check-router-childs-data';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { ChangeLanguagueComponent } from 'src/app/shared/change-languague/change-languague.component';
import { Notifications } from 'src/app/interfaces/Notifications';
import { WebsocketService } from 'src/app/services/websocket.service';
import { AuthService } from 'src/app/services/auth-service';
import { User } from 'src/app/interfaces/User';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatDialog } from '@angular/material/dialog';
import { MatMenuModule } from '@angular/material/menu';
import { SearchModalComponent } from '../sidenav/search-modal/search-modal.component';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { FeatureFlagsService } from 'src/app/core/features/feature-flags.service';

@Component({
  selector: 'vex-toolbar',
  templateUrl: './toolbar.component.html',
  styleUrls: ['./toolbar.component.scss'],
  changeDetection: ChangeDetectionStrategy.Eager,
  imports: [
    MatButtonModule,
    MatIconModule,
    RouterLink,
    NavigationItemComponent,
    ToolbarNotificationsComponent,
    ToolbarUserComponent,
    MatMenuModule,
    NgxPermissionsModule,
    NavigationComponent,
    AsyncPipe,
    ChangeLanguagueComponent,
    TranslateModule
  ]
})
export class ToolbarComponent implements OnInit {
  private readonly layoutService = inject(VexLayoutService);
  private readonly configService = inject(VexConfigService);
  private readonly navigationService = inject(NavigationService);
  private readonly router = inject(Router);
  private websocketService = inject(WebsocketService);
  private authService = inject(AuthService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly dialog = inject(MatDialog);
  private readonly translate = inject(TranslateService);
  private readonly featureFlags = inject(FeatureFlagsService);

  @HostBinding('class.shadow-b')
  showShadow: boolean = false;

  navigationItems$: Observable<NavigationItem[]> =
    this.navigationService.items$;

  isHorizontalLayout$: Observable<boolean> = this.configService.config$.pipe(
    map((config) => config.layout === 'horizontal')
  );
  isVerticalLayout$: Observable<boolean> = this.configService.config$.pipe(
    map((config) => config.layout === 'vertical')
  );
  isNavbarInToolbar$: Observable<boolean> = this.configService.config$.pipe(
    map((config) => config.navbar.position === 'in-toolbar')
  );
  isNavbarBelowToolbar$: Observable<boolean> = this.configService.config$.pipe(
    map((config) => config.navbar.position === 'below-toolbar')
  );
  userVisible$: Observable<boolean> = this.configService.config$.pipe(
    map((config) => config.toolbar.user.visible)
  );
  title$: Observable<string> = this.configService.select(
    (config) => config.sidenav.title
  );

  searchVisible$ = this.configService.config$.pipe(
    map((config) => config.toolbar.search.visible)
  );

  isDesktop$: Observable<boolean> = this.layoutService.isDesktop$;
  private readonly destroyRef: DestroyRef = inject(DestroyRef);

  /** The side menu is folded to its icons (desktop only). */
  readonly sidenavCollapsed = toSignal(this.layoutService.sidenavCollapsed$, {
    initialValue: false
  });

  user: User | null = null;
  public unreadnotificationcount$ =
    this.websocketService.unreadCountNotificationSubject;

  recent_unread_list?: Notifications[] = [];

  ngOnInit() {
    this.getUserNtofication();
    this.router.events
      .pipe(
        filter((event) => event instanceof NavigationEnd),
        startWith(null),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe(() => {
        this.showShadow = checkRouterChildsData(
          this.router.routerState.root.snapshot,
          (data) => data.toolbarShadowEnabled ?? false
        );
      });
  }

  openSidenav(): void {
    this.layoutService.openSidenav();
  }

  toggleSidenavCollapse(): void {
    if (this.sidenavCollapsed()) {
      this.layoutService.expandSidenav();
    } else {
      this.layoutService.collapseSidenav();
    }
  }

  /** Quick search of the pages of the menu (the same as in the sidenav). */
  openSearch(): void {
    this.dialog.open(SearchModalComponent, {
      panelClass: 'vex-dialog-glossy',
      width: '100%',
      maxWidth: '600px'
    });
  }

  /** Shortcuts of the "Add" button: the screens where each thing is created. */
  private readonly allAddShortcuts: { labelKey: string; icon: string; route: string; feature?: string }[] = [
    { labelKey: 'toolbar.add.user', icon: 'mat:person_add', route: '/index/users' },
    { labelKey: 'toolbar.add.row', icon: 'mat:table_rows', route: '/index/studio/tables' },
    { labelKey: 'toolbar.add.file', icon: 'mat:upload_file', route: '/index/studio/storage', feature: 'storage' },
    { labelKey: 'toolbar.add.cron', icon: 'mat:schedule', route: '/index/studio/ops/cron', feature: 'cron' },
    { labelKey: 'toolbar.add.webhook', icon: 'mat:link', route: '/index/studio/ops/webhooks', feature: 'webhooks' }
  ];

  /** The shortcuts whose platform brick is on (Studio › Modules de la plateforme). */
  get addShortcuts(): { labelKey: string; icon: string; route: string; feature?: string }[] {
    return this.allAddShortcuts.filter((shortcut) => !shortcut.feature || this.featureFlags.isEnabled(shortcut.feature));
  }

  getUserNtofication() {
    this.user = this.authService.user;

    this.recent_unread_list = this.user?.recent_unread_list as Notifications[];
    this.websocketService.addNotificationToList(this.recent_unread_list);

    // Initialiser le compteur de notifications non lues au chargement
    if (this.user?.unreadnotificationcount !== undefined) {
      this.websocketService.unreadCountNotificationSubject.next(
        this.user.unreadnotificationcount
      );
    }

    // Le compteur et la liste de la cloche sont mis à jour par WebsocketService
    // (canal privé user.{id}, quitté à la déconnexion) ; ici on signale
    // seulement l'arrivée en direct.
    this.websocketService.newNotification$
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(({ recent_unread_list }) => {
        const message =
          recent_unread_list?.[0]?.data?.message ||
          this.translate.instant('notifications.new_notification_one');
        this.snackbar.open(message, this.translate.instant('global.close'), {
          duration: 6000
        });
      });
  }
}
