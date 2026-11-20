import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { toIsoDay } from '../payments/payments.service';
import { AccountingMeta, AccountingService, ExportFormat, ExportRequest, REPORTS, ReportId, describeError } from './accounting.service';

/**
 * Exports: journal général, grand livre, balance générale (CSV or PDF) and the
 * "écritures" file for accounting software (CSV, FEC-like layout). The API
 * answers a signed link that lives one minute and works once: it is opened at
 * once, never kept. The CSV options (separator, decimal, date format) are
 * settings of the Rules tab: shown here read-only, with a link to change them.
 */
@Component({
  selector: 'vex-accounting-exports',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'sp-tabpanel' },
  imports: [
    MatButtonModule,
    MatButtonToggleModule,
    MatDatepickerModule,
    MatFormFieldModule,
    MatIconModule,
    MatSelectModule,
    MatSlideToggleModule,
    ReactiveFormsModule,
    RouterLink,
    TranslateModule
  ],
  styles: `
    .ac-option {
      display: flex;
      flex-direction: column;
      line-height: 1.3;
      padding: 4px 0;
    }

    .ac-option small {
      color: var(--vex-foreground-secondary-text);
      white-space: normal;
    }

    .ac-csv {
      display: flex;
      flex-wrap: wrap;
      gap: 8px 32px;
    }

    .ac-csv dt {
      color: var(--vex-foreground-secondary-text);
      font-size: 12px;
    }

    .ac-csv dd {
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      margin: 0;
    }
  `,
  template: `
    <div class="sp-settings">
      <section class="sp-section" aria-labelledby="ex-title">
        <div>
          <h2 id="ex-title" class="sp-section__title">{{ 'studio_accounting.exports.title' | translate }}</h2>
          <div class="sp-row__help">{{ 'studio_accounting.exports.help' | translate }}</div>
        </div>
        <div class="sp-fields">
          <mat-form-field class="sp-field--full">
            <mat-label>{{ 'studio_accounting.exports.report' | translate }}</mat-label>
            <mat-select data-testid="export-report" [value]="request().report" (selectionChange)="pickReport($event.value)">
              <mat-select-trigger>{{ 'studio_accounting.reports.' + request().report | translate }}</mat-select-trigger>
              @for (report of reports; track report) {
                <mat-option [value]="report" [attr.data-testid]="'export-report-' + report">
                  <span class="ac-option">
                    <span>{{ 'studio_accounting.reports.' + report | translate }}</span>
                    <small>{{ 'studio_accounting.exports.' + report + '_short' | translate }}</small>
                  </span>
                </mat-option>
              }
            </mat-select>
            <mat-hint data-testid="export-report-help">{{ 'studio_accounting.exports.' + request().report + '_help' | translate }}</mat-hint>
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_ops.common.period' | translate }}</mat-label>
            <mat-date-range-input [rangePicker]="picker" [formGroup]="range">
              <input matStartDate formControlName="start" data-testid="export-from" [placeholder]="'studio_ops.common.from' | translate" (dateChange)="applyRange()" />
              <input matEndDate formControlName="end" data-testid="export-to" [placeholder]="'studio_ops.common.to' | translate" (dateChange)="applyRange()" />
            </mat-date-range-input>
            <mat-datepicker-toggle matIconSuffix [for]="picker" />
            <mat-date-range-picker #picker />
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.fields.journal' | translate }}</mat-label>
            <mat-select data-testid="export-journal" [value]="request().journal" (selectionChange)="patch({ journal: $event.value })">
              <mat-option value="">{{ 'studio_ops.common.all' | translate }}</mat-option>
              @for (journal of meta().journals; track journal.id) {
                <mat-option [value]="journal.code">{{ journal.code }} — {{ journal.label }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
          <mat-form-field>
            <mat-label>{{ 'studio_accounting.fields.currency' | translate }}</mat-label>
            <mat-select data-testid="export-currency" [value]="request().currency || meta().settings.default_currency" (selectionChange)="patch({ currency: $event.value })">
              @for (currency of currencies(); track currency) {
                <mat-option [value]="currency">{{ currency }}</mat-option>
              }
            </mat-select>
          </mat-form-field>
        </div>
        <div class="sp-row">
          <div>
            <div class="sp-row__label" id="ex-format">{{ 'studio_accounting.exports.format' | translate }}</div>
          </div>
          <mat-button-toggle-group
            data-testid="export-format"
            aria-labelledby="ex-format"
            [value]="request().format"
            (change)="patch({ format: $event.value })">
            <mat-button-toggle value="csv" data-testid="export-format-csv">CSV</mat-button-toggle>
            <mat-button-toggle value="pdf" data-testid="export-format-pdf" [disabled]="request().report === 'entries'">PDF</mat-button-toggle>
          </mat-button-toggle-group>
        </div>
        <div class="sp-row">
          <div>
            <div class="sp-row__label">{{ 'studio_accounting.exports.drafts' | translate }}</div>
            <div class="sp-row__help">{{ 'studio_accounting.exports.drafts_help' | translate }}</div>
          </div>
          <mat-slide-toggle data-testid="export-drafts" [checked]="request().include_drafts" [aria-label]="'studio_accounting.exports.drafts' | translate" (change)="patch({ include_drafts: $event.checked })" />
        </div>
        <div>
          <button mat-flat-button color="primary" type="button" data-testid="export-download" [disabled]="busy()" (click)="download()">
            <mat-icon>download</mat-icon>
            {{ 'studio_accounting.exports.download' | translate }}
          </button>
        </div>
      </section>

      <section class="sp-section" aria-labelledby="ex-csv" data-testid="export-csv-options">
        <div>
          <h2 id="ex-csv" class="sp-section__title">{{ 'studio_accounting.exports.csv_title' | translate }}</h2>
          <div class="sp-row__help">{{ 'studio_accounting.exports.csv_help' | translate }}</div>
        </div>
        <dl class="ac-csv m-0">
          <div>
            <dt>{{ 'studio_accounting.rules.separator' | translate }}</dt>
            <dd data-testid="export-csv-separator">{{ meta().settings.csv_separator === '\t' ? ('studio_accounting.rules.tab' | translate) : meta().settings.csv_separator }}</dd>
          </div>
          <div>
            <dt>{{ 'studio_accounting.rules.decimal' | translate }}</dt>
            <dd data-testid="export-csv-decimal">{{ meta().settings.csv_decimal }}</dd>
          </div>
          <div>
            <dt>{{ 'studio_accounting.rules.date_format' | translate }}</dt>
            <dd data-testid="export-csv-date">{{ meta().settings.csv_date_format }}</dd>
          </div>
        </dl>
        <div>
          <a mat-stroked-button class="sp-compact" routerLink="." [queryParams]="{ tab: 'rules' }" queryParamsHandling="merge" data-testid="export-csv-settings">
            {{ 'studio_accounting.exports.csv_change' | translate }}
          </a>
        </div>
      </section>
    </div>
  `
})
export class ExportsTabComponent {
  readonly meta = input.required<AccountingMeta>();

  private readonly api = inject(AccountingService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly document = inject(DOCUMENT);

  protected readonly reports = REPORTS;

  readonly request = signal<ExportRequest>({ report: 'journal', format: 'csv', from: '', to: '', journal: '', currency: '', include_drafts: false });
  readonly busy = signal(false);
  /** The period of the date range picker (a Date, or a Moment with the Moment adapter). */
  readonly range = new FormGroup({ start: new FormControl<unknown>(null), end: new FormControl<unknown>(null) });

  readonly currencies = computed(() => Object.keys(this.meta().currencies));

  patch(changes: Partial<ExportRequest>): void {
    this.request.update((current) => ({ ...current, ...changes }));
  }

  pickReport(report: ReportId): void {
    this.patch(report === 'entries' ? { report, format: 'csv' as ExportFormat } : { report });
  }

  /** Either end may stay empty (an open period). */
  applyRange(): void {
    const { start, end } = this.range.getRawValue();
    this.patch({ from: toIsoDay(start), to: toIsoDay(end) });
  }

  async download(): Promise<void> {
    this.busy.set(true);
    const request = this.request();
    const { data, error } = await this.api.exportLink({ ...request, currency: request.currency || this.meta().settings.default_currency });
    this.busy.set(false);
    if (error || !data) {
      this.snackbar.open(error ? describeError(this.translate, error) : this.translate.instant('studio_accounting.exports.error'), undefined, { duration: 4000 });
      return;
    }
    this.document.defaultView?.open(data.url, '_self');
  }
}
