import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatTabsModule } from '@angular/material/tabs';
import { TranslateModule } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { AccountingMeta, AccountingService } from './accounting.service';
import { AccountsTabComponent } from './accounts-tab.component';
import { EntriesTabComponent } from './entries-tab.component';
import { ExportsTabComponent } from './exports-tab.component';
import { JournalsTabComponent } from './journals-tab.component';
import { PeriodsTabComponent } from './periods-tab.component';
import { RulesTabComponent } from './rules-tab.component';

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
        <mat-tab-group class="sp-tab-group" animationDuration="0ms" mat-stretch-tabs="false" mat-align-tabs="start" data-testid="accounting-tabs" [(selectedIndex)]="tab">
          <mat-tab>
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.entries' | translate }}</ng-template>
            <vex-accounting-entries [meta]="data" />
          </mat-tab>
          <mat-tab>
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.accounts' | translate }}</ng-template>
            <vex-accounting-accounts />
          </mat-tab>
          <mat-tab>
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.journals' | translate }}</ng-template>
            <vex-accounting-journals [meta]="data" (changed)="load()" />
          </mat-tab>
          <mat-tab>
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.rules' | translate }}</ng-template>
            <vex-accounting-rules [meta]="data" (changed)="load()" />
          </mat-tab>
          <mat-tab>
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.periods' | translate }}</ng-template>
            <vex-accounting-periods />
          </mat-tab>
          <mat-tab>
            <ng-template mat-tab-label>{{ 'studio_accounting.tabs.exports' | translate }}</ng-template>
            <vex-accounting-exports [meta]="data" />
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
  tab = 0;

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
