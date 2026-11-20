import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { AccountingService, FiscalYearRow, PeriodRow, describeError } from './accounting.service';

/**
 * Fiscal years and their monthly periods. Closing a period validates its
 * drafts and forbids any new entry dated in it; it is not reopened, so the
 * button asks twice, then for a recent authentication.
 */
@Component({
  selector: 'vex-accounting-periods',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'sp-tabpanel' },
  imports: [MatButtonModule, TranslateModule],
  template: `
    <div class="sp-settings">
    @if (error(); as failure) {
      <p role="alert" class="sp-alert" data-testid="periods-error">{{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}</p>
    }
    <p class="sp-muted sp-small m-0">{{ 'studio_accounting.periods.help' | translate }}</p>
    @for (year of years(); track year.id) {
      <section class="sp-section" [attr.aria-label]="'studio_accounting.periods.year' | translate: { year: year.year }">
        <h2 class="sp-section__title">{{ 'studio_accounting.periods.year' | translate: { year: year.year } }} · {{ year.starts_on }} → {{ year.ends_on }}</h2>
        <div class="sp-scroll">
          <table class="sp-table" [attr.data-testid]="'periods-table-' + year.year">
            <thead>
              <tr>
                <th>#</th>
                <th>{{ 'studio_ops.common.from' | translate }}</th>
                <th>{{ 'studio_ops.common.to' | translate }}</th>
                <th>{{ 'studio_accounting.periods.drafts' | translate }}</th>
                <th>{{ 'studio_ops.common.status' | translate }}</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              @for (period of year.periods; track period.id) {
                <tr [attr.data-testid]="'period-' + period.id">
                  <td>{{ period.number }}</td>
                  <td>{{ period.starts_on }}</td>
                  <td>{{ period.ends_on }}</td>
                  <td>{{ period.drafts }}</td>
                  <td>
                    <span class="sp-pill" [class]="period.closed ? 'sp-pill--ok' : 'sp-pill--warn'">
                      {{ (period.closed ? 'studio_accounting.periods.closed' : 'studio_accounting.periods.open') | translate }}
                    </span>
                  </td>
                  <td class="text-right">
                    @if (!period.closed) {
                      @if (confirming() === period.id) {
                        <button mat-flat-button color="warn" type="button" class="sp-compact" [attr.data-testid]="'period-confirm-' + period.id" [disabled]="busy()" (click)="close(period)">
                          {{ 'studio_accounting.periods.confirm' | translate: { drafts: period.drafts } }}
                        </button>
                        <button mat-button type="button" class="sp-compact" (click)="confirming.set(null)">{{ 'studio_ops.common.cancel' | translate }}</button>
                      } @else {
                        <button mat-stroked-button type="button" class="sp-compact" [attr.data-testid]="'period-close-' + period.id" (click)="confirming.set(period.id)">
                          {{ 'studio_accounting.periods.close' | translate }}
                        </button>
                      }
                    }
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
      </section>
    }    </div>

  `
})
export class PeriodsTabComponent implements OnInit {
  private readonly api = inject(AccountingService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly years = signal<FiscalYearRow[]>([]);
  readonly error = signal<OpsError | null>(null);
  readonly confirming = signal<number | null>(null);
  readonly busy = signal(false);

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    const { data, error } = await this.api.periods();
    this.error.set(error);
    if (data) {
      this.years.set(data);
    }
  }

  async close(period: PeriodRow): Promise<void> {
    this.busy.set(true);
    const { data, error } = await this.api.closePeriod(period.id);
    this.busy.set(false);
    this.confirming.set(null);
    this.snackbar.open(
      error ? describeError(this.translate, error) : this.translate.instant('studio_accounting.periods.closed_done', { validated: data?.validated ?? 0 }),
      undefined,
      { duration: 4000 }
    );
    await this.load();
  }
}
