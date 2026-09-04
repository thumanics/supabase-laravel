import { CommonModule } from '@angular/common';
import { Component, Inject, OnInit } from '@angular/core';
import { FormGroup, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { FormlyFieldConfig, FormlyModule } from '@ngx-formly/core';
import { FormlyMaterialModule } from '@ngx-formly/material';
import { TranslateModule } from '@ngx-translate/core';
import { forkJoin, of } from 'rxjs';
import { catchError, map } from 'rxjs/operators';

import { Country } from 'src/app/models/country.model';
import { AuthService } from 'src/app/services/auth-service';

import { AssetsApiService } from '../assets-api.service';
import { assetFormlyFields } from '../assets.forms';
import { Asset, AssetFormModel, AssetWriteModel, Portfolio } from '../assets.models';
import { nullIfBlank, toNumberOrNull, toYmd } from '../assets.utils';

export interface AssetDialogData {
  mode: 'create' | 'update';
  asset?: Asset;
  lockedPortfolioId?: number | null;
}

@Component({
  selector: 'vex-asset-create-update',
  standalone: true,
  imports: [
    CommonModule,
    ReactiveFormsModule,
    MatDialogModule,
    MatButtonModule,
    MatIconModule,
    MatInputModule,
    MatProgressSpinnerModule,
    FormlyModule,
    FormlyMaterialModule,
    TranslateModule
  ],
  templateUrl: './asset-create-update.component.html'
})
export class AssetCreateUpdateComponent implements OnInit {
  form = new FormGroup({});
  fields: FormlyFieldConfig[] = [];
  model: Record<string, unknown> = {};
  mode: 'create' | 'update' = 'create';
  loading = true;

  constructor(
    @Inject(MAT_DIALOG_DATA) public readonly data: AssetDialogData,
    private readonly dialogRef: MatDialogRef<AssetCreateUpdateComponent>,
    private readonly assetsApi: AssetsApiService,
    private readonly authService: AuthService
  ) {}

  ngOnInit(): void {
    this.mode = this.data?.mode ?? 'create';
    this.model = this.buildModel();

    const countries$ = this.authService.getAllCountry().pipe(
      map((res) => (res?.data as Country[] | undefined) ?? []),
      catchError(() => of<Country[]>([]))
    );

    forkJoin({
      portfolios: this.assetsApi.listPortfolios(),
      countries: countries$
    }).subscribe(({ portfolios, countries }) => {
      this.fields = assetFormlyFields(
        this.scopePortfolios(portfolios),
        countries
      );
      this.loading = false;
    });
  }

  private scopePortfolios(portfolios: Portfolio[]): Portfolio[] {
    const locked = this.data?.lockedPortfolioId ?? null;
    if (locked === null) {
      return portfolios;
    }
    const scoped = portfolios.filter((portfolio) => portfolio.id === locked);
    return scoped.length ? scoped : portfolios;
  }

  private buildModel(): Record<string, unknown> {
    const asset = this.data?.asset;

    if (!asset) {
      return {
        portfolio_id: this.data?.lockedPortfolioId ?? null,
        name: '',
        reference: '',
        type: 'solar',
        status: 'planned',
        operator: '',
        country_id: null,
        site: '',
        latitude: null,
        longitude: null,
        capacity_value: null,
        capacity_unit: '',
        capacity_unit_inherited: true,
        commissioned_at: null,
        expected_annual_production: null,
        expected_annual_revenue: null,
        currency: null,
        currency_inherited: true,
        notes: ''
      };
    }

    // `*_inherited` = the asset does NOT store its own value; the form keeps
    // the resolved value visible only when the asset overrides it.
    const capacityInherited = asset.capacity_unit_inherited !== false;
    const currencyInherited = asset.currency_inherited !== false;

    return {
      portfolio_id: asset.portfolio_id ?? null,
      name: asset.name ?? '',
      reference: asset.reference ?? '',
      type: asset.type ?? 'solar',
      status: asset.status ?? 'planned',
      operator: asset.operator ?? '',
      country_id: asset.country_id ?? null,
      site: asset.site ?? '',
      latitude: asset.latitude ?? null,
      longitude: asset.longitude ?? null,
      capacity_value: asset.capacity_value ?? null,
      capacity_unit: capacityInherited ? '' : (asset.capacity_unit ?? ''),
      capacity_unit_inherited: capacityInherited,
      commissioned_at: asset.commissioned_at
        ? new Date(asset.commissioned_at)
        : null,
      expected_annual_production: asset.expected_annual_production ?? null,
      expected_annual_revenue: asset.expected_annual_revenue ?? null,
      currency: currencyInherited ? null : (asset.currency ?? null),
      currency_inherited: currencyInherited,
      notes: asset.notes ?? ''
    };
  }

  get titleKey(): string {
    return this.mode === 'create'
      ? 'assets.list.create_title'
      : 'assets.list.edit_title';
  }

  submit(): void {
    if (this.form.invalid) {
      return;
    }

    const model = this.model as unknown as AssetFormModel;

    const payload: AssetWriteModel = {
      portfolio_id: toNumberOrNull(model.portfolio_id),
      name: `${model.name ?? ''}`.trim(),
      reference: nullIfBlank(model.reference),
      type: `${model.type ?? ''}`,
      status: `${model.status ?? ''}`,
      operator: nullIfBlank(model.operator),
      country_id: toNumberOrNull(model.country_id),
      site: nullIfBlank(model.site),
      latitude: toNumberOrNull(model.latitude),
      longitude: toNumberOrNull(model.longitude),
      capacity_value: toNumberOrNull(model.capacity_value),
      // `null` keeps inheriting the portfolio value.
      capacity_unit: model.capacity_unit_inherited
        ? null
        : nullIfBlank(model.capacity_unit),
      commissioned_at: toYmd(model.commissioned_at),
      expected_annual_production: toNumberOrNull(
        model.expected_annual_production
      ),
      expected_annual_revenue: toNumberOrNull(model.expected_annual_revenue),
      currency: model.currency_inherited ? null : nullIfBlank(model.currency),
      notes: nullIfBlank(model.notes)
    };

    this.dialogRef.close(payload);
  }
}
