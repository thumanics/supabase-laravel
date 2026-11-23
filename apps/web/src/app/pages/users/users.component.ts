import {
  Component,
  OnInit,
  signal,
  inject,
  ChangeDetectionStrategy,
  viewChild,
  effect,
  untracked
} from '@angular/core';
import { ConnectivityService } from 'src/app/core/offline/connectivity.service';
import { isOfflineFailure } from 'src/app/core/offline/offline-errors';

import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { ActivatedRoute, Router } from '@angular/router';
import { TableColumn } from '@vex/interfaces/table-column.interface';

import { GenericResourceListComponent } from 'src/app/shared/generic-resource-list/generic-resource-list.component';
import {
  ActionEvent,
  RowAction
} from 'src/app/shared/dynamic-data-table/Dynamic-Table-Interface';
import { InviteUserDialogComponent } from 'src/app/pages/studio/users/invite-user-dialog/invite-user-dialog.component';
import { StudioUserComponent } from 'src/app/pages/studio/users/studio-user/studio-user.component';
import { InvitedUser } from 'src/app/core/auth-client';

import { User, userFormlyFields } from 'src/app/models/user.model';
import { UserCreateUpdateComponent } from './user-create-update/user-create-update.component';
import {
  ImpersonationDialogComponent,
  ImpersonationDialogData
} from 'src/app/pages/studio/impersonation/impersonation-dialog.component';
import { UserShowComponent } from './user-show/user-show.component';
import { DeleteElementComponent } from './delete-element/delete-element.component';
import { WebsocketService } from 'src/app/services/websocket.service';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import {
  UserCreateUpdateModel,
  UserUpdateModel
} from 'src/app/interfaces/User';
import { Utils } from 'src/app/classes/Utils';
import { ConfirmBlockDialogComponent } from './confirm-block-dialog/confirm-block-dialog.component';
import { FormDataBuilderService } from 'src/app/services/form-data-builder.service';
import { PageToolbarComponent } from '../../shared/page-toolbar/page-toolbar.component';

// Constants
const SNACKBAR_DURATION = 3000;

export interface UserStats {
  actifs: number;
  supprimes: number;
  bloques: number;
}

export type UserTabType = 'actifs' | 'supprimes' | 'bloques';

export interface UserTab {
  id: UserTabType;
  icon: string;
  labelKey: string;
  colorClass: string;
}

@Component({
  selector: 'vex-users',
  imports: [
    PageToolbarComponent,
    GenericResourceListComponent,
    TranslateModule,
    MatIconModule,
    MatButtonModule,
    StudioUserComponent
  ],
  templateUrl: './users.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './users.component.scss'
})
export class UsersComponent implements OnInit {
  private readonly genericApi = inject(GenericApiService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly formDataBuilder = inject(FormDataBuilderService);
  private readonly translate = inject(TranslateService);
  readonly websocketService = inject(WebsocketService);
  private readonly router = inject(Router);

  private readonly route = inject(ActivatedRoute);

  /**
   * Account administered in the right panel (sessions, security). The
   * `/index/studio/users/:slug` route opens the list with it.
   */
  readonly managed = signal<string | null>(
    this.route.snapshot.paramMap.get('slug')
  );
  /** The route is reused from one `:slug` to another: the panel follows. */
  private readonly slugChanges = this.route.paramMap
    .pipe(takeUntilDestroyed())
    .subscribe((params) => this.managed.set(params.get('slug')));

  /** One written state per account: blocked, banned, invited or active. */
  readonly extraColumns: TableColumn<User>[] = [
    {
      label: 'studio_users.columns.state',
      property: 'invitation_status',
      type: 'badge',
      visible: true,
      sortable: false,
      formatter: (_value, row) => accountState(row),
      badgeLabels: {
        active: 'studio_users.state.active',
        invited: 'studio_users.state.invited',
        banned: 'studio_users.state.banned',
        blocked: 'studio_users.state.blocked'
      },
      badgeClasses: {
        active: 'sp-pill--ok',
        invited: 'sp-pill--info',
        banned: 'sp-pill--danger',
        blocked: 'sp-pill--danger'
      }
    }
  ];

  /** Row menu: sessions, MFA reset and ban of the account (studio page). */
  readonly extraRowActions: RowAction[] = [
    {
      action: 'manage',
      icon: 'mat:admin_panel_settings',
      label: 'studio_users.manage'
    },
    {
      action: 'impersonate',
      icon: 'mat:visibility',
      label: 'impersonation.action'
    }
  ];

  type = 'users';
  dataService: ResourceService<User>;
  formlyFields = userFormlyFields;

  // User Statistics
  userStats: UserStats = {
    actifs: 0,
    supprimes: 0,
    bloques: 0
  };
  isLoadingStats = signal<boolean>(false);
  /** The counts could not be read (server unreachable): shown as "—", never as 0. */
  statsUnavailable = signal<boolean>(false);
  showTable = signal<boolean>(true);

  // Tab configuration
  activeTab: UserTabType = 'actifs';
  externalFilters: { [key: string]: string | number | boolean | null } = {};

  tabs: UserTab[] = [
    {
      id: 'actifs',
      icon: 'mat:verified_user',
      labelKey: 'user.stats.actifs',
      colorClass: 'actifs'
    },
    {
      id: 'supprimes',
      icon: 'mat:person_remove',
      labelKey: 'user.stats.supprimes',
      colorClass: 'supprimes'
    },
    {
      id: 'bloques',
      icon: 'mat:block',
      labelKey: 'user.stats.bloques',
      colorClass: 'bloques'
    }
  ];

  // On récupère une référence au composant générique pour pouvoir le rafraîchir
  readonly resourceList = viewChild.required(GenericResourceListComponent);

  private readonly connectivity = inject(ConnectivityService);
  private wasUnreachable = false;

  constructor() {
    this.dataService = Utils.createDataService<User>(
      this.type,
      this.genericApi
    );
    // The server answers again: read the counts again (the list does its own).
    effect(() => {
      const online = this.connectivity.online();
      untracked(() => {
        if (!online) {
          this.wasUnreachable = true;
        } else if (this.wasUnreachable) {
          this.wasUnreachable = false;
          this.loadUserStatistics();
        }
      });
    });
  }

  ngOnInit(): void {
    this.loadUserStatistics();
    this.applyTabFilter(this.activeTab);
  }

  private loadUserStatistics(): void {
    this.isLoadingStats.set(true);

    this.genericApi
      .getAllSimple<{ data: UserStats }>('users/user-stats')
      .subscribe({
        next: (response) => {
          if (response?.data) {
            this.userStats = response.data;
          }
          this.statsUnavailable.set(false);
          this.isLoadingStats.set(false);
        },
        error: (error) => {
          if (isOfflineFailure(error)) {
            this.statsUnavailable.set(true);
          } else {
            console.error('Error loading user statistics:', error);
          }
          this.isLoadingStats.set(false);
        }
      });
  }

  getTabCount(tabId: UserTabType): number {
    return this.userStats[tabId] || 0;
  }

  selectTab(tabId: UserTabType): void {
    if (this.activeTab === tabId) return;

    this.activeTab = tabId;
    this.applyTabFilter(tabId);
  }

  private applyTabFilter(tabId: UserTabType): void {
    // Reset filters
    this.externalFilters = {};

    // Map tab to specific endpoint
    const endpointMap: Record<UserTabType, string> = {
      actifs: 'users/actifs',
      supprimes: 'users/trashed',
      bloques: 'users/bloques'
    };

    this.type = endpointMap[tabId];
    this.dataService = Utils.createDataService<User>(
      this.type,
      this.genericApi
    );

    // Force recreation of the table component by toggling showTable
    this.showTable.set(false);
    setTimeout(() => {
      this.showTable.set(true);
    }, 0);
  }

  // C'est ici que la magie opère : on gère toutes les actions spécifiques
  handleAction(event: ActionEvent<User>) {
    switch (event.action) {
      case 'create':
        this.openCreateUserDialog();
        break;
      case 'edit':
        if (event.row) {
          this.openUpdateUserDialog(event.row);
        }
        break;
      case 'delete':
        if (event.row) {
          this.openDeleteUserDialog(event.row);
        }
        break;
      case 'show':
        if (event.row) {
          this.openShowUserDialog(event.row);
        }
        break;
      case 'deleteAll':
        if (event.rows) {
          this.openDeleteAllUsersDialog(event.rows);
        }
        break;
      case 'block':
        if (event.row) {
          this.blockUser(event.row);
        }
        break;
      case 'unblock':
        if (event.row) {
          this.unblockUser(event.row);
        }
        break;
      case 'toggle-block':
        if (event.row) {
          this.confirmToggleBlockUser(event.row);
        }
        break;
      case 'manage':
        if (event.row) {
          this.managed.set(event.row.slug ?? null);
        }
        break;
      case 'impersonate':
        if (event.row) {
          this.openImpersonationDialog(event.row);
        }
        break;
    }
  }

  closePanel(): void {
    this.managed.set(null);
    if (this.route.snapshot.paramMap.has('slug')) {
      // Opened from the deep link: the list is the place to go back to.
      void this.router.navigate(['/index/users']);
    }
  }

  /**
   * Invitation (Supabase auth.admin.inviteUserByEmail): the dialog sends
   * it; the list then shows the account as "invited".
   */
  openInviteDialog(): void {
    this.dialog
      .open<InviteUserDialogComponent, void, InvitedUser>(
        InviteUserDialogComponent,
        { width: '520px', maxWidth: '95vw' }
      )
      .afterClosed()
      .subscribe((invited) => {
        if (!invited) {
          return;
        }
        this.snackbar.open(
          this.translate.instant(
            invited.reinvited
              ? 'studio_users.invite.sent_again'
              : 'studio_users.invite.sent',
            { email: invited.user.email ?? '' }
          ),
          'OK',
          { duration: SNACKBAR_DURATION }
        );
        this.loadUserStatistics();
        this.resourceList()?.refresh();
      });
  }

  openCreateUserDialog() {
    const dialogData = {
      mode: 'create'
    };

    this.dialog
      .open(UserCreateUpdateComponent, { data: dialogData, width: '650px' })
      .afterClosed()
      .subscribe((result) => {
        if (result && result.model) {
          const formData = this.formDataBuilder.createUserFormData(
            result.model
          );

          this.genericApi.create<User>(this.type, formData).subscribe({
            next: (res) => {
              if (res) {
                this.snackbar.open(
                  res.message ??
                    this.translate.instant('user.messages.create_success'),
                  'OK',
                  { duration: SNACKBAR_DURATION }
                );
                this.resourceList().refresh();
              }
            },
            error: (err) => {
              this.snackbar.open(
                err.error?.message ??
                  this.translate.instant('user.messages.create_error'),
                'OK',
                { duration: SNACKBAR_DURATION }
              );
            }
          });
        }
      });
  }

  openUpdateUserDialog(user: User) {
    const dialogData = {
      mode: 'update',
      user: user
    };

    this.dialog
      .open(UserCreateUpdateComponent, { data: dialogData, width: '650px' })
      .afterClosed()
      .subscribe((updatedCustomer: UserUpdateModel) => {
        if (updatedCustomer && updatedCustomer.model) {
          const userIndex = this.resourceList().data.findIndex(
            (u) => u.slug === user.slug
          );
          if (userIndex === -1) {
            return;
          }

          const originalUser = this.resourceList().data[userIndex];
          const optimisticUser = {
            ...originalUser,
            ...updatedCustomer.model
          } as User;

          let optimisticBlobUrl: string | null = null;
          if (updatedCustomer.model.photo instanceof File) {
            optimisticBlobUrl = URL.createObjectURL(
              updatedCustomer.model.photo
            );
            optimisticUser.photo = optimisticBlobUrl;
          }
          if (updatedCustomer.model.birthday) {
            optimisticUser.birthday = this.formDataBuilder.formatDateForLaravel(
              updatedCustomer.model.birthday
            );
          }

          const currentData = [...this.resourceList().data];
          currentData[userIndex] = optimisticUser;
          this.resourceList().data = currentData;

          const formData = this.formDataBuilder.createUserFormData(
            updatedCustomer.model
          );
          this.genericApi
            .update<User>(this.type, user.slug, formData)
            .subscribe({
              next: (res) => {
                if (res && res.data && !Array.isArray(res.data)) {
                  const updatedUserFromServer = res.data as User;
                  if (updatedCustomer.model.photo instanceof File) {
                    updatedUserFromServer.photo = optimisticUser.photo;
                  }
                  const currentData = [...this.resourceList().data];
                  currentData[userIndex] = updatedUserFromServer;
                  this.resourceList().data = currentData;
                  this.snackbar.open(
                    res.message ??
                      this.translate.instant('user.messages.update_success'),
                    'OK',
                    { duration: SNACKBAR_DURATION }
                  );
                } else {
                  if (optimisticBlobUrl) {
                    URL.revokeObjectURL(optimisticBlobUrl);
                  }
                  const currentData = [...this.resourceList().data];
                  currentData[userIndex] = originalUser;
                  this.resourceList().data = currentData;
                  this.snackbar.open(
                    this.translate.instant('user.messages.unexpected_error'),
                    'OK',
                    {
                      duration: SNACKBAR_DURATION
                    }
                  );
                }
              },
              error: (err) => {
                if (optimisticBlobUrl) {
                  URL.revokeObjectURL(optimisticBlobUrl);
                }
                const currentData = [...this.resourceList().data];
                currentData[userIndex] = originalUser;
                this.resourceList().data = currentData;
                this.snackbar.open(
                  this.translate.instant('user.messages.update_error'),
                  'OK',
                  { duration: SNACKBAR_DURATION }
                );
              }
            });
        }
      });
  }

  openDeleteUserDialog(user: User) {
    this.dialog
      .open(DeleteElementComponent, { data: user, width: '600px' })
      .afterClosed()
      .subscribe((confirmed) => {
        if (confirmed) {
          // Optimistic update: remove the user from the local list immediately
          const originalData = [...this.resourceList().data]; // Save original data for rollback
          this.resourceList().data = this.resourceList().data.filter(
            (u) => u.slug !== user.slug
          );

          this.genericApi.delete(this.type, user.slug).subscribe({
            next: (res) => {
              if (res) {
                this.snackbar.open(
                  res.message ??
                    this.translate.instant('user.messages.delete_success'),
                  'OK',
                  { duration: SNACKBAR_DURATION }
                );
              }
            },
            error: (err) => {
              this.resourceList().data = originalData;
              this.snackbar.open(
                this.translate.instant('user.messages.delete_error'),
                'OK',
                { duration: SNACKBAR_DURATION }
              );
            }
          });
        }
      });
  }

  /** "Voir en tant que": the dialog asks the reason and the duration; the API refuses an administrator or a blocked account. */
  openImpersonationDialog(user: User): void {
    if (user.id === undefined) {
      return;
    }
    this.dialog.open<ImpersonationDialogComponent, ImpersonationDialogData>(ImpersonationDialogComponent, {
      width: '520px',
      maxWidth: '95vw',
      data: { id: user.id, name: [user.first_name, user.last_name].filter(Boolean).join(' ') || user.email, email: user.email }
    });
  }

  openShowUserDialog(user: User) {
    this.dialog.open(UserShowComponent, { data: user, width: '650px' });
  }

  openDeleteAllUsersDialog(users: User[]) {
    this.dialog
      .open(DeleteElementComponent, { data: users, width: '600px' })
      .afterClosed()
      .subscribe((confirmed) => {
        if (confirmed) {
          const slugs = users.map((user) => user.slug);

          this.genericApi.deleteAll(this.type, slugs).subscribe({
            next: (res) => {
              if (res) {
                this.snackbar.open(res.message ?? '', 'OK', {
                  duration: SNACKBAR_DURATION
                });
                this.resourceList().refresh();
              }
            },
            error: (err) => {
              this.resourceList().refresh();
              this.snackbar.open(
                err.error?.message ??
                  this.translate.instant('user.messages.delete_error'),
                'OK',
                { duration: SNACKBAR_DURATION }
              );
            }
          });
        }
      });
  }

  /**
   * Helper method to update user block status in the list
   */
  private updateUserBlockStatus(user: User, isBlocked: boolean): void {
    const userIndex = this.resourceList().data.findIndex(
      (u) => u.slug === user.slug
    );

    if (userIndex !== -1) {
      const currentData = [...this.resourceList().data];
      const currentUser = currentData[userIndex];

      // Create a new User instance to preserve the name getter
      currentData[userIndex] = new User({
        ...currentUser,
        is_blocked: isBlocked
      });

      this.resourceList().data = currentData;
    }
  }

  blockUser(user: User): void {
    if (user.is_blocked) {
      this.snackbar.open(
        this.translate.instant('user.messages.already_blocked'),
        'OK',
        { duration: SNACKBAR_DURATION }
      );
      return;
    }

    this.genericApi
      .post<{
        success: boolean;
        message?: string;
        data?: User;
      }>(`users/${user.slug}/block`, {})
      .subscribe({
        next: (res) => {
          if (res && res.success) {
            this.updateUserBlockStatus(user, true);
            this.snackbar.open(
              res.message ??
                this.translate.instant('user.messages.block_success'),
              'OK',
              { duration: SNACKBAR_DURATION }
            );
          }
        },
        error: (err) => {
          this.snackbar.open(
            this.translate.instant('user.messages.block_error'),
            'OK',
            { duration: SNACKBAR_DURATION }
          );
        }
      });
  }

  unblockUser(user: User): void {
    if (!user.is_blocked) {
      this.snackbar.open(
        this.translate.instant('user.messages.not_blocked'),
        'OK',
        { duration: SNACKBAR_DURATION }
      );
      return;
    }

    this.genericApi
      .post<{
        success: boolean;
        message?: string;
        data?: User;
      }>(`users/${user.slug}/unblock`, {})
      .subscribe({
        next: (res) => {
          if (res && res.success) {
            this.updateUserBlockStatus(user, false);
            this.snackbar.open(
              res.message ??
                this.translate.instant('user.messages.unblock_success'),
              'OK',
              { duration: SNACKBAR_DURATION }
            );
          }
        },
        error: (err) => {
          this.snackbar.open(
            this.translate.instant('user.messages.unblock_error'),
            'OK',
            { duration: SNACKBAR_DURATION }
          );
        }
      });
  }

  toggleBlockUser(user: User): void {
    const newBlockStatus = !user.is_blocked;

    this.genericApi
      .post<{
        success: boolean;
        message?: string;
        data?: User;
      }>(`users/${user.slug}/toggle-block`, {})
      .subscribe({
        next: (res) => {
          if (res && res.success) {
            this.updateUserBlockStatus(user, newBlockStatus);
            this.snackbar.open(
              this.translate.instant(
                newBlockStatus
                  ? 'user.messages.block_success'
                  : 'user.messages.unblock_success'
              ),
              'OK',
              { duration: SNACKBAR_DURATION }
            );
            // The user leaves the "actifs" / "bloqués" tab it was listed in:
            // refresh the counters and the current list.
            this.loadUserStatistics();
            this.resourceList()?.refresh();
          }
        },
        error: (err) => {
          this.snackbar.open(
            this.translate.instant('user.messages.toggle_error'),
            'OK',
            { duration: SNACKBAR_DURATION }
          );
        }
      });
  }

  confirmToggleBlockUser(user: User): void {
    this.dialog
      .open(ConfirmBlockDialogComponent, {
        data: { isBlocked: user.is_blocked },
        width: '400px',
        disableClose: true
      })
      .afterClosed()
      .subscribe((confirmed) => {
        // Only an explicit confirmation blocks/unblocks; the switch itself is
        // driven by the data, so cancelling leaves it unchanged.
        if (confirmed === true) {
          this.toggleBlockUser(user);
        }
      });
  }
}

/** State shown in the list, the most restrictive first. */
export function accountState(
  user: Pick<User, 'is_blocked' | 'banned_until' | 'invitation_status'> | undefined
): 'active' | 'invited' | 'banned' | 'blocked' {
  if (user?.is_blocked) {
    return 'blocked';
  }
  if (user?.banned_until && new Date(user.banned_until).getTime() > Date.now()) {
    return 'banned';
  }
  return user?.invitation_status === 'invited' ? 'invited' : 'active';
}
