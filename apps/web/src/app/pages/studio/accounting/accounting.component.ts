import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MAT_DATE_FORMATS } from '@angular/material/core';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { TranslateModule } from '@ngx-translate/core';
import { PageTab, PageTabsComponent } from 'src/app/shared/page-tabs/page-tabs.component';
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
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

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
    PageToolbarComponent,
    AccountsTabComponent,
    EntriesTabComponent,
    ExportsTabComponent,
    JournalsTabComponent,
    MatButtonModule,
    MatProgressBarModule,
    PageTabsComponent,
    PeriodsTabComponent,
    RulesTabComponent,
    TranslateModule
  ],
  providers: [{ provide: MAT_DATE_FORMATS, useFactory: paymentDateFormats }],
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'studio_accounting.title' | translate">
        <button mat-stroked-button type="button" data-testid="accounting-refresh" [disabled]="loading()" (click)="load()">
          {{ 'studio_ops.common.refresh' | translate }}
        </button>
      </vex-page-toolbar>
      <header class="sp-header sp-header--tabs">
        <div class="sp-tabbar">
          <vex-page-tabs data-testid="accounting-tabs" [tabs]="pageTabs" [active]="tabs.active()" [param]="tabs.key" />
        </div>
      </header>

      @if (loading()) {
        <mat-progress-bar mode="indeterminate" />
      }
      @if (error(); as failure) {
        <p role="alert" class="sp-alert" data-testid="accounting-error">{{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}</p>
      }

      @if (meta(); as data) {
        @switch (tabs.active()) {
          @case ('entries') {
            <vex-accounting-entries [meta]="data" />
          }
          @case ('accounts') {
            <vex-accounting-accounts />
          }
          @case ('journals') {
            <vex-accounting-journals [meta]="data" (changed)="load()" />
          }
          @case ('rules') {
            <vex-accounting-rules [meta]="data" (changed)="load()" />
          }
          @case ('periods') {
            <vex-accounting-periods />
          }
          @case ('exports') {
            <vex-accounting-exports [meta]="data" />
          }
        }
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
  protected readonly pageTabs: PageTab[] = ACCOUNTING_TABS.map((key) => ({ key, label: 'studio_accounting.tabs.' + key }));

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
