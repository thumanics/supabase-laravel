import { Component, OnInit, OnDestroy, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { UntypedFormControl } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { Router, ActivatedRoute } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { VexBreadcrumbsComponent } from '@vex/components/vex-breadcrumbs/vex-breadcrumbs.component';
import { VexSecondaryToolbarComponent } from '@vex/components/vex-secondary-toolbar/vex-secondary-toolbar.component';
import { NgxPermissionsModule, NgxPermissionsService } from 'ngx-permissions';
import { User } from 'src/app/interfaces/User';
import { AuthService } from 'src/app/services/auth-service';
import { SharedModule } from 'src/app/shared/shared.module';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { stagger40ms } from '@vex/animations/stagger.animation';
import { Menu } from 'src/app/interfaces/Menu';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { MenuUserComponent } from '../menu-user/menu-user.component';
import { MenuCardComponent } from '../menu-card/menu-card.component';
import { LoadingSpinnerComponent } from 'src/app/auth/components/loading-spinner/loading-spinner.component';
import { tap, Subscription, forkJoin } from 'rxjs';
import { MenuRealtimeService } from 'src/app/services/menu-realtime.service';
import { NavigationLoaderService } from 'src/app/core/navigation/navigation-loader.service';
import { WebsocketService } from 'src/app/services/websocket.service';


export type DashboardStats = Record<string, never>;

export interface UserStats {
  inscrits: number;
  actifs: number;
  supprimes: number;
  bloques: number;
}

@Component({
    selector: 'vex-dashboard',
    templateUrl: './dashboard.component.html',
    styleUrl: './dashboard.component.scss',
    animations: [fadeInUp400ms, stagger40ms],
    imports: [
        CommonModule,
        VexSecondaryToolbarComponent,
        VexBreadcrumbsComponent,
        MatButtonModule,
        MatIconModule,
        NgxPermissionsModule,
        SharedModule,
        TranslateModule,
        MenuUserComponent,
        MenuCardComponent,
        LoadingSpinnerComponent
    ]
})
export class DashboardComponent implements OnInit, OnDestroy {
  private authService = inject(AuthService);
  router = inject(Router);
  private genericApi = inject(GenericApiService);
  private route = inject(ActivatedRoute);
  private menuRealtimeService = inject(MenuRealtimeService);
  private navigationLoader = inject(NavigationLoaderService);
  private websocketService = inject(WebsocketService);
  private permissionsService = inject(NgxPermissionsService);

  layoutCtrl = new UntypedFormControl('fullwidth');

  user: User | null = null;
  permissionsUser: string[] = [];
  rolesUser: string[] = [];

  public filteredApps: Menu[] = [];
  isLoading = signal<boolean>(false);
  isLoadingStats = signal<boolean>(false);
  public openApps: string[] = ['finder', 'safari'];

  // Statistics
  stats: DashboardStats = {
  };

  // User Statistics
  userStats: UserStats = {
    inscrits: 0,
    actifs: 0,
    supprimes: 0,
    bloques: 0
  };
  isLoadingUserStats = signal<boolean>(false);

  private menuUpdateSub!: Subscription;
  public ADMIN = 'admin';

  // The tagline under the welcome title is the site subtitle the admin sets
  // in the application settings, the same one the login screen shows. It used
  // to be a translation key frozen to the original project's branding.
  readonly siteSubtitle$ = inject(AuthService).site_subtitle$;

  get isAdmin(): boolean {
    return this.rolesUser.includes(this.ADMIN);
  }
  ngOnInit(): void {
    this.getUserInfo();
    this.loadMenusFromResolver();
    this.initMenuUpdatesListener();

    // Only load user statistics for admin users
    if (this.isAdmin) {
      this.loadUserStatistics();
    }
  }

  ngOnDestroy(): void {
    if (this.menuUpdateSub) {
      this.menuUpdateSub.unsubscribe();
    }
  }

  getUserInfo() {
    this.user = this.authService.user;
    this.permissionsUser = this.authService.getAllPermission();
    this.rolesUser = this.authService.getRolesNames();
  }

  users() {
    this.router.navigate(['/index/users']);
  }

  loadMenusFromResolver(): void {
    const menusData = this.route.snapshot.data['menusData'];

    if (menusData && menusData.data && Array.isArray(menusData.data)) {
      const menus = menusData.data as Menu[];
      this.filterAppsByRole(menus);

      // Also update navigation with resolver data using reloadMenusOnly to preserve badges
      const unreadCount$ = this.websocketService.unreadCountNotificationSubject;
      this.navigationLoader.reloadMenusOnly(this.rolesUser, unreadCount$);
    } else {
      console.warn('Aucune donnée de menu trouvée dans le resolver');
      this.filteredApps = [];
    }
  }

  loadMenusByRole(): void {
    // this.isLoading.set(true);
    this.genericApi
      .getAlls<Menu>('user-menus')
      .pipe(
        tap((response) => {
          if (response && response.data && Array.isArray(response.data)) {
            this.filterAppsByRole(response.data as Menu[]);
          } else {
            console.warn('Format de réponse inattendu:', response);
            this.filteredApps = [];
          }
        })
      )
      .subscribe({
        error: (error) => {
          console.error('Erreur lors du chargement des menus:', error);
          this.filteredApps = [];
        }
      });
  }
  // Traite les menus reçus (déjà filtrés par rôle côté backend)
  filterAppsByRole(menus: Menu[]): void {
    this.filteredApps = menus.map((menu) => ({
      ...menu,
      icon: menu.icon.startsWith('mat:') ? menu.icon : 'mat:' + menu.icon,
      disable: menu.disable
    }));
  }

  appClick(menu: Menu): void {
    this.router.navigate([menu.route], { queryParams: menu.queryParams });
  }

  private initMenuUpdatesListener(): void {
    this.menuUpdateSub = this.menuRealtimeService.getMenuUpdates().subscribe({
      next: () => {
        this.loadMenusByRole();
      },
      error: (error) => {
        console.error('Error listening for menu updates in dashboard:', error);
      }
    });
  }

  get userRoleDisplayName(): string {
    if (this.user?.roles && this.user.roles.length > 0) {
      return this.user.roles[0].display_name || this.user.roles[0].name || '';
    }
    return '';
  }



  private loadUserStatistics(): void {
    this.isLoadingUserStats.set(true);

    this.genericApi
      .getAllSimple<{ data: UserStats }>('users/user-stats')
      .subscribe({
        next: (response) => {
          if (response?.data) {
            this.userStats = response.data;
          }
          this.isLoadingUserStats.set(false);
        },
        error: (error) => {
          console.error('Error loading user statistics:', error);
          this.isLoadingUserStats.set(false);
        }
      });
  }

  get totalUsers(): number {
    return this.userStats.actifs + this.userStats.bloques;
  }
}
