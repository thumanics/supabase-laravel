import { CommonModule } from '@angular/common';
import { Component, Input, OnInit, ViewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { TableColumn } from '@vex/interfaces/table-column.interface';

import { AuthService } from 'src/app/services/auth-service';
import { GenericApiService } from 'src/app/services/generic-api.service';
import { ActionEvent } from 'src/app/shared/dynamic-data-table/Dynamic-Table-Interface';
import { ResourceService } from 'src/app/shared/generic-resource-list/generic-method-interface';
import { GenericResourceListComponent } from 'src/app/shared/generic-resource-list/generic-resource-list.component';
import { Authority } from 'src/static-data/authority.constants';

import { AssetsApiService, createAssetsDataService } from '../assets-api.service';
import {
  ASSET_STATUSES,
  ASSET_TYPES,
  assetStatusLabel,
  assetTypeLabel,
  statusBadgeClasses,
  statusBadgeLabels
} from '../assets.constants';
import { Asset, AssetWriteModel, Portfolio } from '../assets.models';
import { formatNumber } from '../assets.utils';
import {
  AssetCreateUpdateComponent,
  AssetDialogData
} from '../asset-create-update/asset-create-update.component';
import { ConfirmDeleteDialogComponent } from '../shared/confirm-delete-dialog.component';

const SNACKBAR_DURATION = 3000;

type ExternalFilters = { [key: string]: string | number | boolean | null };

@Component({
  selector: 'vex-assets-list',
  standalone: true,
  imports: [
    CommonModule,
    FormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatSelectModule,
    TranslateModule,
    GenericResourceListComponent
  ],
  templateUrl: './assets-list.component.html'
})
export class AssetsListComponent implements OnInit {
  /** When set, the list is locked to one portfolio (portfolio detail page). */
  @Input() lockedPortfolioId: number | null = null;

  readonly type = 'assets';
  readonly dataService: ResourceService<Asset>;
  readonly canManage: boolean;
  readonly types = ASSET_TYPES;
  readonly statuses = ASSET_STATUSES;
  readonly typeLabel = assetTypeLabel;
  readonly statusLabel = assetStatusLabel;

  portfolios: Portfolio[] = [];
  columns: TableColumn<Asset>[] = [];
  externalFilters: ExternalFilters = {};

  selectedPortfolioId: number | null = null;
  selectedType: string | null = null;
  selectedStatus: string | null = null;

  @ViewChild(GenericResourceListComponent)
  resourceList!: GenericResourceListComponent<Asset>;

  constructor(
    private readonly genericApi: GenericApiService,
    private readonly assetsApi: AssetsApiService,
    private readonly dialog: MatDialog,
    private readonly snackbar: MatSnackBar,
    private readonly translate: TranslateService,
    private readonly router: Router,
    private readonly authService: AuthService
  ) {
    this.dataService = createAssetsDataService<Asset>(
      this.type,
      this.genericApi
    );
    this.canManage = this.authService.getRolesNames().includes(Authority.ADMIN);
  }

  ngOnInit(): void {
    this.columns = this.buildColumns();
    this.applyFilters();

    if (!this.lockedPortfolioId) {
      this.assetsApi.listPortfolios().subscribe((portfolios) => {
        this.portfolios = portfolios;
      });
    }
  }

  get hasActiveFilters(): boolean {
    return (
      this.selectedPortfolioId !== null ||
      this.selectedType !== null ||
      this.selectedStatus !== null
    );
  }

  applyFilters(): void {
    const filters: ExternalFilters = {};

    const portfolioId = this.lockedPortfolioId ?? this.selectedPortfolioId;
    if (portfolioId !== null && portfolioId !== undefined) {
      filters['portfolio_id'] = portfolioId;
    }
    if (this.selectedType) {
      filters['type'] = this.selectedType;
    }
    if (this.selectedStatus) {
      filters['status'] = this.selectedStatus;
    }

    // A new object reference is required: the shared list reacts in ngOnChanges.
    this.externalFilters = filters;
  }

  clearFilters(): void {
    this.selectedPortfolioId = null;
    this.selectedType = null;
    this.selectedStatus = null;
    this.applyFilters();
  }

  private buildColumns(): TableColumn<Asset>[] {
    const columns: TableColumn<Asset>[] = [];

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
        label: 'assets.list.columns.name',
        property: 'name',
        type: 'text',
        visible: true,
        sortable: true
      },
      {
        label: 'assets.list.columns.reference',
        property: 'reference',
        type: 'text',
        visible: true,
        sortable: false,
        formatter: (value) => (value ? `${value}` : '—')
      },
      {
        label: 'assets.list.columns.portfolio',
        // `portfolio_name` is a flat sub-select the API sends on every row.
        // The `portfolio` relation is only present when explicitly included,
        // because Orion strips relations the caller did not ask for.
        property: 'portfolio_name',
        type: 'text',
        visible: !this.lockedPortfolioId,
        sortable: false,
        formatter: (value, row) =>
          (typeof value === 'string' && value) || row?.portfolio?.name || '—'
      },
      {
        label: 'assets.list.columns.type',
        property: 'type',
        type: 'text',
        visible: true,
        sortable: true,
        formatter: (value) =>
          value ? this.translate.instant(assetTypeLabel(`${value}`)) : '—'
      },
      {
        // Rendered as a coloured pill: the operational state of a site is what a
        // fund scans this list for, so it has to read at a glance.
        label: 'assets.list.columns.status',
        property: 'status',
        type: 'badge',
        visible: true,
        sortable: true,
        badgeClasses: statusBadgeClasses(),
        badgeLabels: statusBadgeLabels()
      },
      {
        label: 'assets.list.columns.capacity',
        property: 'capacity_value',
        type: 'text',
        visible: true,
        sortable: false,
        formatter: (_value, row) => {
          if (
            !row ||
            row.capacity_value === null ||
            row.capacity_value === undefined
          ) {
            return '—';
          }
          const unit = row.capacity_unit ? ` ${row.capacity_unit}` : '';
          return `${formatNumber(row.capacity_value)}${unit}`;
        }
      },
      {
        label: 'assets.list.columns.commissioned_at',
        property: 'commissioned_at',
        type: 'date',
        visible: true,
        sortable: true,
        formatter: (value) => this.formatDate(value)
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

  private formatDate(value: unknown): string {
    if (!value) {
      return '—';
    }
    const date = new Date(`${value}`);
    if (Number.isNaN(date.getTime())) {
      return `${value}`;
    }
    const day = `${date.getDate()}`.padStart(2, '0');
    const month = `${date.getMonth() + 1}`.padStart(2, '0');
    return `${day}/${month}/${date.getFullYear()}`;
  }

  handleAction(event: ActionEvent<Asset>): void {
    switch (event.action) {
      case 'show':
        if (event.row) {
          void this.router.navigate(['/index/assets', event.row.id]);
        }
        break;
      case 'create':
        this.openDialog({
          mode: 'create',
          lockedPortfolioId: this.lockedPortfolioId
        });
        break;
      case 'edit':
        if (event.row) {
          this.openDialog({ mode: 'update', asset: event.row });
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

  private openDialog(data: AssetDialogData): void {
    if (!this.canManage) {
      return;
    }

    this.dialog
      .open(AssetCreateUpdateComponent, { data, width: '760px' })
      .afterClosed()
      .subscribe((payload: AssetWriteModel | undefined) => {
        if (!payload) {
          return;
        }
        if (data.mode === 'create') {
          this.create(payload);
        } else if (data.asset) {
          this.update(data.asset, payload);
        }
      });
  }

  private create(payload: AssetWriteModel): void {
    this.genericApi.createJson<Asset>(this.type, payload).subscribe({
      next: (res) => {
        this.notify(res?.message, 'assets.messages.asset_created');
        this.resourceList?.refresh();
      },
      error: (err) => this.notifyError(err, 'assets.messages.asset_error')
    });
  }

  private update(asset: Asset, payload: AssetWriteModel): void {
    this.genericApi
      .patchJson<Asset>(this.type, `${asset.id}`, payload)
      .subscribe({
        next: (res) => {
          this.notify(res?.message, 'assets.messages.asset_updated');
          this.resourceList?.refresh();
        },
        error: (err) => this.notifyError(err, 'assets.messages.asset_error')
      });
  }

  private confirmDelete(assets: Asset[]): void {
    if (!this.canManage) {
      return;
    }

    this.dialog
      .open(ConfirmDeleteDialogComponent, {
        width: '520px',
        data: {
          titleKey: 'assets.confirm.delete_asset',
          names: assets.map((asset) => asset.name)
        }
      })
      .afterClosed()
      .subscribe((confirmed) => {
        if (!confirmed) {
          return;
        }

        const ids = assets.map((asset) => `${asset.id}`);
        const request =
          ids.length === 1
            ? this.genericApi.delete(this.type, ids[0])
            : this.genericApi.deleteAll(this.type, ids);

        request.subscribe({
          next: (res) => {
            this.notify(res?.message, 'assets.messages.asset_deleted');
            this.resourceList?.clearSelection();
            this.resourceList?.refresh();
          },
          error: (err) =>
            this.notifyError(err, 'assets.messages.asset_delete_error')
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
