import { CommonModule } from '@angular/common';
import { Component, OnInit } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';

import { AssetsApiService } from '../../assets-api.service';
import {
  assetStatusLabel,
  assetTypeLabel,
  statusChipClass
} from '../../assets.constants';
import { PortfolioOverview } from '../../assets.models';
import {
  breakdownEntries,
  formatAmount,
  formatNumber
} from '../../assets.utils';
import { AssetsListComponent } from '../../assets-list/assets-list.component';

@Component({
  selector: 'vex-portfolio-detail',
  standalone: true,
  imports: [
    CommonModule,
    RouterLink,
    MatButtonModule,
    MatIconModule,
    MatProgressSpinnerModule,
    TranslateModule,
    AssetsListComponent
  ],
  templateUrl: './portfolio-detail.component.html',
  styleUrl: './portfolio-detail.component.scss'
})
export class PortfolioDetailComponent implements OnInit {
  slug = '';
  overview: PortfolioOverview | null = null;
  loading = true;
  loadFailed = false;

  readonly formatNumber = formatNumber;
  readonly statusChipClass = statusChipClass;
  readonly assetStatusLabel = assetStatusLabel;
  readonly assetTypeLabel = assetTypeLabel;

  constructor(
    private readonly route: ActivatedRoute,
    private readonly assetsApi: AssetsApiService
  ) {}

  ngOnInit(): void {
    this.route.paramMap.subscribe((params) => {
      this.slug = params.get('slug') ?? '';
      this.load();
    });
  }

  private load(): void {
    if (!this.slug) {
      return;
    }
    this.loading = true;
    this.loadFailed = false;

    this.assetsApi.getPortfolioOverview(this.slug).subscribe({
      next: (res) => {
        this.overview = res?.data ?? null;
        this.loading = false;
      },
      error: () => {
        this.overview = null;
        this.loadFailed = true;
        this.loading = false;
      }
    });
  }

  reload(): void {
    this.load();
  }

  get portfolioId(): number | null {
    return this.overview?.portfolio?.id ?? null;
  }

  get statusEntries(): { key: string; value: number }[] {
    return breakdownEntries(this.overview?.assets_by_status);
  }

  get typeEntries(): { key: string; value: number }[] {
    return breakdownEntries(this.overview?.assets_by_type);
  }

  get capacityEntries(): { key: string; value: number }[] {
    return breakdownEntries(this.overview?.capacity_by_unit);
  }

  get expectedProduction(): string {
    return formatNumber(this.overview?.expected_annual_production);
  }

  get expectedRevenue(): string {
    return formatAmount(
      this.overview?.expected_annual_revenue,
      this.overview?.currency
    );
  }
}
