import { CommonModule } from '@angular/common';
import { Component, ViewChild } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { TableColumn } from '@vex/interfaces/table-column.interface';

import { GenericApiService } from 'src/app/services/generic-api.service';
import { AuthService } from 'src/app/services/auth-service';
import { ActionEvent } from 'src/app/shared/dynamic-data-table/Dynamic-Table-Interface';
import { GenericResourceListComponent } from 'src/app/shared/generic-resource-list/generic-resource-list.component';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';
import { Authority } from 'src/static-data/authority.constants';

import { createAssetsDataService } from '../assets-api.service';
import { Portfolio, PortfolioWriteModel } from '../assets.models';
import { formatNumber } from '../assets.utils';
import { ConfirmDeleteDialogComponent } from '../shared/confirm-delete-dialog.component';
import {
  PortfolioCreateUpdateComponent,
  PortfolioDialogData
} from './portfolio-create-update/portfolio-create-update.component';

const SNACKBAR_DURATION = 3000;

@Component({
  selector: 'vex-portfolios',
  standalone: true,
  imports: [CommonModule, GenericResourceListComponent, TranslateModule],
  templateUrl: './portfolios.component.html'
})
export class PortfoliosComponent {
  readonly type = 'portfolios';
  readonly dataService: ResourceService<Portfolio>;
  readonly canManage: boolean;

  @ViewChild(GenericResourceListComponent)
  resourceList!: GenericResourceListComponent<Portfolio>;

  readonly columns: TableColumn<Portfolio>[] = [];

  constructor(
    private readonly genericApi: GenericApiService,
    private readonly dialog: MatDialog,
    private readonly snackbar: MatSnackBar,
    private readonly translate: TranslateService,
    private readonly router: Router,
    private readonly authService: AuthService
  ) {
    this.dataService = createAssetsDataService<Portfolio>(
      this.type,
      this.genericApi
    );
    this.canManage = this.authService
      .getRolesNames()
      .includes(Authority.ADMIN);
    this.columns = this.buildColumns();
  }

  private buildColumns(): TableColumn<Portfolio>[] {
    const columns: TableColumn<Portfolio>[] = [];

    if (this.canManage) {
      columns.push({
        label: 'Checkbox',
        property: 'checkbox',
        type: 'checkbox',
        visible: true
      });
    }

    columns.push(
      {
        label: 'assets.portfolios.columns.name',
        property: 'name',
        type: 'text',
        visible: true,
        sortable: true
      },
      {
        label: 'assets.portfolios.columns.manager',
        property: 'manager',
        type: 'text',
        visible: true,
        sortable: true,
        formatter: (value) => (value ? `${value}` : '—')
      },
      {
        label: 'assets.portfolios.columns.currency',
        property: 'currency',
        type: 'text',
        visible: true,
        sortable: false,
        formatter: (value) => (value ? `${value}` : '—')
      },
      {
        label: 'assets.portfolios.columns.assets_count',
        property: 'assets_count',
        type: 'text',
        visible: true,
        sortable: false,
        formatter: (value) =>
          value === null || value === undefined
            ? '0'
            : formatNumber(Number(value))
      },
      {
        label: 'assets.portfolios.columns.is_active',
        property: 'is_active',
        type: 'disable',
        visible: true,
        sortable: false
      },
      {
        label: 'table.actions',
        property: 'actions',
        type: 'button',
        visible: true,
        sortable: false
      }
    );

    return columns;
  }

  handleAction(event: ActionEvent<Portfolio>): void {
    switch (event.action) {
      case 'show':
        if (event.row) {
          this.openDetail(event.row);
        }
        break;
      case 'create':
        this.openDialog({ mode: 'create' });
        break;
      case 'edit':
        if (event.row) {
          this.openDialog({ mode: 'update', portfolio: event.row });
        }
        break;
      case 'delete':
        if (event.row) {
          this.confirmDelete([event.row]);
        }
        break;
      case 'deleteAll':
        if (event.rows?.length) {
          this.confirmDelete(event.rows);
        }
        break;
    }
  }

  private openDetail(portfolio: Portfolio): void {
    const key = portfolio.slug || `${portfolio.id}`;
    void this.router.navigate(['/index/portfolios', key]);
  }

  private openDialog(data: PortfolioDialogData): void {
    if (!this.canManage) {
      return;
    }

    this.dialog
      .open(PortfolioCreateUpdateComponent, { data, width: '650px' })
      .afterClosed()
      .subscribe((payload: PortfolioWriteModel | undefined) => {
        if (!payload) {
          return;
        }
        if (data.mode === 'create') {
          this.create(payload);
        } else if (data.portfolio) {
          this.update(data.portfolio, payload);
        }
      });
  }

  private create(payload: PortfolioWriteModel): void {
    this.genericApi.createJson<Portfolio>(this.type, payload).subscribe({
      next: (res) => {
        this.notify(res?.message, 'assets.messages.portfolio_created');
        this.resourceList?.refresh();
      },
      error: (err) => this.notifyError(err, 'assets.messages.portfolio_error')
    });
  }

  private update(portfolio: Portfolio, payload: PortfolioWriteModel): void {
    this.genericApi
      .patchJson<Portfolio>(this.type, `${portfolio.id}`, payload)
      .subscribe({
        next: (res) => {
          this.notify(res?.message, 'assets.messages.portfolio_updated');
          this.resourceList?.refresh();
        },
        error: (err) => this.notifyError(err, 'assets.messages.portfolio_error')
      });
  }

  private confirmDelete(portfolios: Portfolio[]): void {
    if (!this.canManage) {
      return;
    }

    this.dialog
      .open(ConfirmDeleteDialogComponent, {
        width: '520px',
        data: {
          titleKey: 'assets.confirm.delete_portfolio',
          names: portfolios.map((portfolio) => portfolio.name)
        }
      })
      .afterClosed()
      .subscribe((confirmed) => {
        if (!confirmed) {
          return;
        }

        const ids = portfolios.map((portfolio) => `${portfolio.id}`);
        const request =
          ids.length === 1
            ? this.genericApi.delete(this.type, ids[0])
            : this.genericApi.deleteAll(this.type, ids);

        request.subscribe({
          next: (res) => {
            this.notify(res?.message, 'assets.messages.portfolio_deleted');
            this.resourceList?.clearSelection();
            this.resourceList?.refresh();
          },
          error: (err) =>
            this.notifyError(err, 'assets.messages.portfolio_delete_error')
        });
      });
  }

  private notify(message: string | undefined, fallbackKey: string): void {
    this.snackbar.open(
      message || this.translate.instant(fallbackKey),
      this.translate.instant('global.close'),
      { duration: SNACKBAR_DURATION }
    );
  }

  private notifyError(err: unknown, fallbackKey: string): void {
    const apiMessage = (err as { error?: { message?: string } })?.error?.message;
    this.snackbar.open(
      apiMessage || this.translate.instant(fallbackKey),
      this.translate.instant('global.close'),
      { duration: SNACKBAR_DURATION }
    );
  }
}
