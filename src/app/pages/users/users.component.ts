import { Component, ViewChild, OnInit, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatIconModule } from '@angular/material/icon';

import { GenericResourceListComponent } from 'src/app/shared/generic-resource-list/generic-resource-list.component';
import { ActionEvent } from 'src/app/shared/dynamic-data-table/Dynamic-Table-Interface';

import { User, userFormlyFields } from 'src/app/models/user.model';
import { UserCreateUpdateComponent } from './user-create-update/user-create-update.component';
import { UserShowComponent } from './user-show/user-show.component';
import { DeleteElementComponent } from './delete-element/delete-element.component';
import { WebsocketService } from 'src/app/services/websocket.service';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { UserCreateUpdateModel, UserUpdateModel } from 'src/app/interfaces/User';
import { Utils } from 'src/app/classes/Utils';
import { ConfirmBlockDialogComponent } from './confirm-block-dialog/confirm-block-dialog.component';
import { ConfirmApproveDialogComponent } from './confirm-approve-dialog/confirm-approve-dialog.component';
import { FormDataBuilderService } from 'src/app/services/form-data-builder.service';

// Constants
const SNACKBAR_DURATION = 3000;

export interface UserStats {
  inscrits: number;
  actifs: number;
  supprimes: number;
  bloques: number;
}

export type UserTabType = 'inscrits' | 'actifs' | 'supprimes' | 'bloques';

export interface UserTab {
  id: UserTabType;
  icon: string;
  labelKey: string;
  colorClass: string;
}

@Component({
  selector: 'vex-users',
  standalone: true,
  imports: [CommonModule, GenericResourceListComponent, TranslateModule, MatIconModule],
  templateUrl: './users.component.html',
  styleUrl: './users.component.scss'
})
export class UsersComponent implements OnInit {
  type = 'users';
  dataService: ResourceService<User>;
  formlyFields = userFormlyFields;

  // User Statistics
  userStats: UserStats = {
    inscrits: 0,
    actifs: 0,
    supprimes: 0,
    bloques: 0
  };
  isLoadingStats = signal<boolean>(false);
  showTable = signal<boolean>(true);

  // Tab configuration
  activeTab: UserTabType = 'actifs';
  externalFilters: { [key: string]: string | number | boolean | null } = {};

  tabs: UserTab[] = [
    { id: 'inscrits', icon: 'mat:person_add', labelKey: 'user.stats.inscrits', colorClass: 'inscrits' },
    { id: 'actifs', icon: 'mat:verified_user', labelKey: 'user.stats.actifs', colorClass: 'actifs' },
    { id: 'supprimes', icon: 'mat:person_remove', labelKey: 'user.stats.supprimes', colorClass: 'supprimes' },
    { id: 'bloques', icon: 'mat:block', labelKey: 'user.stats.bloques', colorClass: 'bloques' }
  ];

  // On récupère une référence au composant générique pour pouvoir le rafraîchir
  @ViewChild(GenericResourceListComponent)
  resourceList!: GenericResourceListComponent<User>;

  constructor(
    private readonly genericApi: GenericApiService,
    private readonly dialog: MatDialog,
    private readonly snackbar: MatSnackBar,
    private readonly formDataBuilder: FormDataBuilderService,
    private readonly translate: TranslateService,
    public readonly websocketService: WebsocketService
  ) {
    this.dataService = Utils.createDataService<User>(
      this.type,
      this.genericApi
    );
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
          this.isLoadingStats.set(false);
        },
        error: (error) => {
          console.error('Error loading user statistics:', error);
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
      inscrits: 'compte-inscriptions',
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
      case 'approve':
        if (event.row) {
          this.confirmApproveInscription(event.row);
        }
        break;
    }
  }

  /**
   * Ask for confirmation before approving: approval creates the account and
   * e-mails the credentials, it must not happen on a single click.
   */
  confirmApproveInscription(inscription: User): void {
    const name = [inscription.first_name, inscription.last_name].filter(Boolean).join(' ');
    this.dialog
      .open(ConfirmApproveDialogComponent, {
        data: { name, email: inscription.email ?? '' },
        width: '480px',
        disableClose: true
      })
      .afterClosed()
      .subscribe((confirmed) => {
        if (confirmed === true) {
          this.approveInscription(inscription);
        }
      });
  }

  /**
   * Approve an inscription and create a user account
   */
  approveInscription(inscription: User): void {
    // Utilise l'id de l'inscription (CompteInscription)
    const inscriptionId = inscription.id;

    this.genericApi.post<{ success: boolean; message?: string; data?: { user: User } }>(`compte-inscriptions/${inscriptionId}/approve`, {}).subscribe({
      next: (res) => {
        if (res && res.success) {
          this.snackbar.open(
            res.message ?? this.translate.instant('user.messages.approve_success'),
            'OK',
            { duration: SNACKBAR_DURATION }
          );
          // Refresh stats and switch to 'actifs' tab to show the new user
          this.loadUserStatistics();
          this.selectTab('actifs');
        }
      },
      error: (err) => {
        this.snackbar.open(
          err.error?.message ?? this.translate.instant('user.messages.approve_error'),
          'OK',
          { duration: SNACKBAR_DURATION }
        );
      }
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
          const formData = this.formDataBuilder.createUserFormData(result.model);

          this.genericApi.create<User>(this.type, formData).subscribe({
            next: (res) => {
              if (res) {
                this.snackbar.open(
                  res.message ?? this.translate.instant('user.messages.create_success'),
                  'OK',
                  { duration: SNACKBAR_DURATION }
                );
                this.resourceList.refresh();
              }
            },
            error: (err) => {
              this.snackbar.open(
                err.error?.message ?? this.translate.instant('user.messages.create_error'),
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
          const userIndex = this.resourceList.data.findIndex(
            (u) => u.slug === user.slug
          );
          if (userIndex === -1) {
            return;
          }

          const originalUser = this.resourceList.data[userIndex];
          const optimisticUser = {
            ...originalUser,
            ...updatedCustomer.model
          } as User;

          let optimisticBlobUrl: string | null = null;
          if (updatedCustomer.model.photo instanceof File) {
            optimisticBlobUrl = URL.createObjectURL(updatedCustomer.model.photo);
            optimisticUser.photo = optimisticBlobUrl;
          }
          if (updatedCustomer.model.birthday) {
            optimisticUser.birthday = this.formDataBuilder.formatDateForLaravel(
              updatedCustomer.model.birthday
            );
          }

          const currentData = [...this.resourceList.data];
          currentData[userIndex] = optimisticUser;
          this.resourceList.data = currentData;

          const formData = this.formDataBuilder.createUserFormData(updatedCustomer.model);
          this.genericApi
            .update<User>(this.type, user.slug, formData)
            .subscribe({
              next: (res) => {
                if (res && res.data && !Array.isArray(res.data)) {
                  const updatedUserFromServer = res.data as User;
                  if (updatedCustomer.model.photo instanceof File) {
                    updatedUserFromServer.photo = optimisticUser.photo;
                  }
                  const currentData = [...this.resourceList.data];
                  currentData[userIndex] = updatedUserFromServer;
                  this.resourceList.data = currentData;
                  this.snackbar.open(
                    res.message ?? this.translate.instant('user.messages.update_success'),
                    'OK',
                    { duration: SNACKBAR_DURATION }
                  );
                } else {
                  if (optimisticBlobUrl) {
                    URL.revokeObjectURL(optimisticBlobUrl);
                  }
                  const currentData = [...this.resourceList.data];
                  currentData[userIndex] = originalUser;
                  this.resourceList.data = currentData;
                  this.snackbar.open(this.translate.instant('user.messages.unexpected_error'), 'OK', {
                    duration: SNACKBAR_DURATION
                  });
                }
              },
              error: (err) => {
                if (optimisticBlobUrl) {
                  URL.revokeObjectURL(optimisticBlobUrl);
                }
                const currentData = [...this.resourceList.data];
                currentData[userIndex] = originalUser;
                this.resourceList.data = currentData;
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
          const originalData = [...this.resourceList.data]; // Save original data for rollback
          this.resourceList.data = this.resourceList.data.filter(
            (u) => u.slug !== user.slug
          );

          this.genericApi.delete(this.type, user.slug).subscribe({
            next: (res) => {
              if (res) {
                this.snackbar.open(res.message ?? this.translate.instant('user.messages.delete_success'), 'OK', { duration: SNACKBAR_DURATION });
              }
            },
            error: (err) => {
              this.resourceList.data = originalData;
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
                this.snackbar.open(res.message ?? '', 'OK', { duration: SNACKBAR_DURATION });
                this.resourceList.refresh();
              }
            },
            error: (err) => {
              this.resourceList.refresh();
              this.snackbar.open(
                err.error?.message ?? this.translate.instant('user.messages.delete_error'),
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
    const userIndex = this.resourceList.data.findIndex(
      (u) => u.slug === user.slug
    );

    if (userIndex !== -1) {
      const currentData = [...this.resourceList.data];
      const currentUser = currentData[userIndex];

      // Create a new User instance to preserve the name getter
      currentData[userIndex] = new User({
        ...currentUser,
        is_blocked: isBlocked
      });

      this.resourceList.data = currentData;
    }
  }

  blockUser(user: User): void {
    if (user.is_blocked) {
      this.snackbar.open(this.translate.instant('user.messages.already_blocked'), 'OK', { duration: SNACKBAR_DURATION });
      return;
    }

    this.genericApi.post<{ success: boolean; message?: string; data?: User }>(`users/${user.slug}/block`, {}).subscribe({
      next: (res) => {
        if (res && res.success) {
          this.updateUserBlockStatus(user, true);
          this.snackbar.open(
            res.message ?? this.translate.instant('user.messages.block_success'),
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
      this.snackbar.open(this.translate.instant('user.messages.not_blocked'), 'OK', { duration: SNACKBAR_DURATION });
      return;
    }

    this.genericApi.post<{ success: boolean; message?: string; data?: User }>(`users/${user.slug}/unblock`, {}).subscribe({
      next: (res) => {
        if (res && res.success) {
          this.updateUserBlockStatus(user, false);
          this.snackbar.open(
            res.message ?? this.translate.instant('user.messages.unblock_success'),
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

    this.genericApi.post<{ success: boolean; message?: string; data?: User }>(`users/${user.slug}/toggle-block`, {}).subscribe({
      next: (res) => {
        if (res && res.success) {
          this.updateUserBlockStatus(user, newBlockStatus);
          this.snackbar.open(
            this.translate.instant(
              newBlockStatus ? 'user.messages.block_success' : 'user.messages.unblock_success'
            ),
            'OK',
            { duration: SNACKBAR_DURATION }
          );
          // The user leaves the "actifs" / "bloqués" tab it was listed in:
          // refresh the counters and the current list.
          this.loadUserStatistics();
          this.resourceList?.refresh();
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
