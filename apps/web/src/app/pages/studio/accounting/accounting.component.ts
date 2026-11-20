import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MAT_DATE_FORMATS } from '@angular/material/core';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatTabsModule } from '@angular/material/tabs';
import { TranslateModule } from '@ngx-translate/core';
import { tabQuery } from 'src/app/shared/tab-query/tab-query';
import { OpsError } from '../ops/ops-http';
import { paymentDateFormats } from '../payments/payments.component';
import { AccountingMeta, AccountingService } from './accounting.service';
import { AccountsTabComponent } from './accounts-tab.component';
import { EntriesTabComponent } from './entries-tab.component';
import { ExportsTabComponent } from './exports-tab.component';
import { JournalsTabComponent } from './journals-tab.component';
import { PeriodsTabComponent } from './periods-tab.component';
import { RulesTabComponent } from './rules-tab.component';

/** Keys of the tabs, as written in `?tab=`. */
export const ACCOUNTING_TABS = ['entries', 'accounts', 'journals', 'rules', 'periods', 'exports'] as const;

/**
 * Studio › Comptabilité (SYSCOHADA), administrators: entries, chart of
 * accounts, journals, rules (payments mapping, module mappings), periods
 * (closing) and exports. The shell loads the settings and the journals once
 * (`/studio/accounting/meta`) and hands them to the tabs.
 */
@Component({
  selector: 'vex-studio-accounting',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    AccountsTabComponent,
    EntriesTabComponent,
    ExportsTabComponent,
    JournalsTabComponent,
    MatButtonModule,
    MatProgressBarModule,
    MatTabsModule,
    PeriodsTabComponent,
    RulesTabComponent,
    TranslateModule
  ],
  providers: [{ provide: MAT_DATE_FORMATS, useFactory: paymentDateFormats }],
  template: `
    <div class="sp-page">
      <header class="sp-header">
        <h1 class="sp-title">{{ 'studio_accounting.title' | translate }}</h1>
        <span class="sp-grow"></span>
        <button mat-stroked-button type="button" data-testid="accounting-refresh" [disabled]="loading()" (click)="load()">
          {{ 'studio_ops.common.refresh' | translate }}
        </button>
      </header>

      @if (loading()) {
        <mat-progress-bar mode="indeterminate" />
      }
      @if (error(); as failure) {
        <p role="alert" class="sp-alert" data-testid="accounting-error">{{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}</p>
      }

      @if (meta(); as data) {
        <mat-tab-group class="sp-tab-group" animationDuration="0ms" mat-stretch-tabs="false" mat-align-tabs="start" data-testid="accounting-tabs" [selectedIndex]="tabs.index()" (selectedIndexChange)="tabs.select($event)">
          <mat-tab data-testid="tab-entries">
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.entries' | translate }}</ng-template>
            <ng-template matTabContent>
              <vex-accounting-entries [meta]="data" />
            </ng-template>
          </mat-tab>
          <mat-tab data-testid="tab-accounts">
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.accounts' | translate }}</ng-template>
            <ng-template matTabContent>
              <vex-accounting-accounts />
            </ng-template>
          </mat-tab>
          <mat-tab data-testid="tab-journals">
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.journals' | translate }}</ng-template>
            <ng-template matTabContent>
              <vex-accounting-journals [meta]="data" (changed)="load()" />
            </ng-template>
          </mat-tab>
          <mat-tab data-testid="tab-rules">
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.rules' | translate }}</ng-template>
            <ng-template matTabContent>
              <vex-accounting-rules [meta]="data" (changed)="load()" />
            </ng-template>
          </mat-tab>
          <mat-tab data-testid="tab-periods">
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.periods' | translate }}</ng-template>
            <ng-template matTabContent>
              <vex-accounting-periods />
            </ng-template>
          </mat-tab>
          <mat-tab data-testid="tab-exports">
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.exports' | translate }}</ng-template>
            <ng-template matTabContent>
              <vex-accounting-exports [meta]="data" />
            </ng-template>
          </mat-tab>
        </mat-tab-group>
      }
    </div>
  `
})
export class AccountingComponent implements OnInit {
  private readonly api = inject(AccountingService);

  readonly meta = signal<AccountingMeta | null>(null);
  readonly loading = signal(false);
  readonly error = signal<OpsError | null>(null);
  /** The tabs, by stable key; the active one lives in the URL (`?tab=`). */
  readonly tabs = tabQuery(() => ACCOUNTING_TABS);

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.meta();
    this.error.set(error);
    if (data) {
      this.meta.set(data);
    }
    this.loading.set(false);
  }
}
