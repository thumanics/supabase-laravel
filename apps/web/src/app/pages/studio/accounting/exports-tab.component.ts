import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, input, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { AccountingMeta, AccountingService, ExportRequest, REPORTS, ReportId, describeError } from './accounting.service';

/**
 * Exports: journal général, grand livre, balance générale (CSV or PDF) and the
 * "écritures" file for accounting software (CSV, FEC-like layout). The API
 * answers a signed link that lives one minute and works once: it is opened at
 * once, never kept.
 */
@Component({
  selector: 'vex-accounting-exports',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatSlideToggleModule, TranslateModule],
  template: `
    <section class="sp-section" aria-labelledby="ex-title">
      <h2 id="ex-title" class="sp-section__title">{{ 'studio_accounting.exports.title' | translate }}</h2>
      <div class="sp-row__help">{{ 'studio_accounting.exports.help' | translate }}</div>
      <div class="sp-fields">
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.exports.report' | translate }}</mat-label>
          <mat-select data-testid="export-report" [value]="request().report" (selectionChange)="pickReport($event.value)">
            @for (report of reports; track report) {
              <mat-option [value]="report">{{ 'studio_accounting.reports.' + report | translate }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.exports.format' | translate }}</mat-label>
          <mat-select data-testid="export-format" [value]="request().format" (selectionChange)="patch({ format: $event.value })">
            <mat-option value="csv">CSV</mat-option>
            @if (request().report !== 'entries') {
              <mat-option value="pdf">PDF</mat-option>
            }
          </mat-select>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_ops.common.from' | translate }}</mat-label>
          <input matInput type="date" data-testid="export-from" [ngModel]="request().from" (ngModelChange)="patch({ from: $event })" />
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_ops.common.to' | translate }}</mat-label>
          <input matInput type="date" data-testid="export-to" [ngModel]="request().to" (ngModelChange)="patch({ to: $event })" />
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
          <mat-select data-testid="export-currency" [value]="request().currency" (selectionChange)="patch({ currency: $event.value })">
            @for (currency of currencies(); track currency) {
              <mat-option [value]="currency">{{ currency }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
      </div>
      <div class="sp-row">
        <div>
          <div class="sp-row__label">{{ 'studio_accounting.exports.drafts' | translate }}</div>
          <div class="sp-row__help">{{ 'studio_accounting.exports.drafts_help' | translate }}</div>
        </div>
        <mat-slide-toggle data-testid="export-drafts" [checked]="request().include_drafts" [aria-label]="'studio_accounting.exports.drafts' | translate" (change)="patch({ include_drafts: $event.checked })" />
      </div>
      <p class="sp-muted sp-small">{{ 'studio_accounting.exports.' + request().report + '_help' | translate }}</p>
      <button mat-flat-button color="primary" type="button" data-testid="export-download" [disabled]="busy()" (click)="download()">
        {{ 'studio_accounting.exports.download' | translate }}
      </button>
    </section>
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

  currencies(): string[] {
    return Object.keys(this.meta().currencies);
  }

  patch(changes: Partial<ExportRequest>): void {
    this.request.update((current) => ({ ...current, ...changes }));
  }

  pickReport(report: ReportId): void {
    this.patch(report === 'entries' ? { report, format: 'csv' } : { report });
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
