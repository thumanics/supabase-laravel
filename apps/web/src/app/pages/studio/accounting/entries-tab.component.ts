import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, LOCALE_ID, OnInit, computed, inject, input, signal } from '@angular/core';
import { FormControl, FormGroup, FormsModule, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDatepickerModule } from '@angular/material/datepicker';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { formatAmount, toIsoDay } from '../payments/payments.service';
import {
  AccountingMeta,
  AccountingService,
  EMPTY_ENTRY_FILTERS,
  EntriesPage,
  EntryDetail,
  EntryFilters,
  EntryLineRow,
  describeError,
  entryTone,
} from './accounting.service';

/**
 * Entries: filters, the list, and a drawer with the lines of one entry. A draft
 * is validated (piece number, immutable) or deleted; a validated entry is
 * corrected by its reversing entry (contre-passation). Validate and reverse ask
 * for a recent authentication.
 */
@Component({
  selector: 'vex-accounting-entries',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'sp-tabpanel' },
  imports: [
    DatePipe,
    FormsModule,
    MatButtonModule,
    MatDatepickerModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatSelectModule,
    ReactiveFormsModule,
    RouterLink,
    TranslateModule
  ],
  styles: `
    .ac-num {
      font-variant-numeric: tabular-nums;
      text-align: right;
      white-space: nowrap;
    }

    .ac-drawer {
      background: var(--vex-background-card, #fff);
      border-left: 1px solid var(--vex-foreground-divider);
      bottom: 0;
      display: flex;
      flex-direction: column;
      gap: 12px;
      max-width: 100vw;
      overflow-y: auto;
      padding: 20px;
      position: fixed;
      right: 0;
      top: 0;
      width: 560px;
      z-index: 20;
    }

    .ac-bar {
      gap: 8px 12px;

      .ac-field {
        min-width: 150px;
      }

      .ac-field--range {
        min-width: 260px;
      }

      .ac-field--search {
        flex: 1 1 180px;
        max-width: 300px;
      }
    }

    .ac-field {
      min-width: 150px;
    }

    .ac-pager {
      border-bottom: 0;
      justify-content: flex-end;
    }

    .ac-empty {
      align-items: center;
      color: var(--vex-foreground-secondary-text);
      display: flex;
      flex-direction: column;
      gap: 8px;
      padding: 48px 24px;
      text-align: center;

      mat-icon {
        font-size: 48px;
        height: 48px;
        opacity: 0.5;
        width: 48px;
      }

      .ac-empty__title {
        color: var(--vex-foreground-text);
        font-weight: 500;
        margin: 0;
      }

      .ac-empty__text {
        margin: 0;
        max-width: 480px;
      }

      .ac-empty__links {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        justify-content: center;
        margin-top: 8px;
      }
    }

    tfoot td {
      border-top: 1px solid var(--vex-foreground-divider);
      font-weight: 600;
    }
  `,
  template: `
    <div class="sp-card">
    <div class="sp-bar ac-bar" data-testid="entries-filters">
      <mat-form-field subscriptSizing="dynamic" class="ac-field">
        <mat-label>{{ 'studio_ops.common.status' | translate }}</mat-label>
        <mat-select data-testid="entries-filter-status" [value]="filters().status" (selectionChange)="setFilter({ status: $event.value })">
          <mat-option value="">{{ 'studio_ops.common.all' | translate }}</mat-option>
          <mat-option value="draft">{{ 'studio_accounting.status.draft' | translate }}</mat-option>
          <mat-option value="validated">{{ 'studio_accounting.status.validated' | translate }}</mat-option>
        </mat-select>
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" class="ac-field">
        <mat-label>{{ 'studio_accounting.fields.journal' | translate }}</mat-label>
        <mat-select data-testid="entries-filter-journal" [value]="filters().journal" (selectionChange)="setFilter({ journal: $event.value })">
          <mat-option value="">{{ 'studio_ops.common.all' | translate }}</mat-option>
          @for (journal of meta().journals; track journal.id) {
            <mat-option [value]="journal.code">{{ journal.code }} — {{ journal.label }}</mat-option>
          }
        </mat-select>
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" class="ac-field ac-field--range">
        <mat-label>{{ 'studio_ops.common.period' | translate }}</mat-label>
        <mat-date-range-input [rangePicker]="picker" [formGroup]="range">
          <input matStartDate formControlName="start" data-testid="entries-filter-from" [placeholder]="'studio_ops.common.from' | translate" (dateChange)="applyRange()" />
          <input matEndDate formControlName="end" data-testid="entries-filter-to" [placeholder]="'studio_ops.common.to' | translate" (dateChange)="applyRange()" />
        </mat-date-range-input>
        <mat-datepicker-toggle matIconSuffix [for]="picker" />
        <mat-date-range-picker #picker />
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" class="ac-field ac-field--search">
        <mat-label>{{ 'studio_ops.common.search' | translate }}</mat-label>
        <input matInput data-testid="entries-filter-q" [ngModel]="filters().q" (ngModelChange)="setFilter({ q: $event })" />
      </mat-form-field>
      <button mat-button type="button" class="sp-compact" data-testid="entries-more-filters" [attr.aria-expanded]="moreFilters()" (click)="moreFilters.set(!moreFilters())">
        {{ 'studio_accounting.entries.more_filters' | translate }}
        <mat-icon iconPositionEnd>{{ moreFilters() ? 'expand_less' : 'expand_more' }}</mat-icon>
      </button>
      <span class="sp-grow"></span>
      <button mat-button type="button" class="sp-compact" data-testid="entries-reset" (click)="reset()">{{ 'studio_ops.common.reset' | translate }}</button>
    </div>
    @if (moreFilters()) {
      <div class="sp-bar ac-bar" data-testid="entries-more">
        <mat-form-field subscriptSizing="dynamic" class="ac-field">
          <mat-label>{{ 'studio_accounting.fields.account' | translate }}</mat-label>
          <input matInput inputmode="numeric" data-testid="entries-filter-account" [ngModel]="filters().account" (ngModelChange)="setFilter({ account: $event })" />
        </mat-form-field>
      </div>
    }

    @if (error(); as failure) {
      <p role="alert" class="sp-alert" data-testid="entries-error">{{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}</p>
    }

    @if (page(); as list) {
      @if (list.items.length === 0) {
        @if (filtered()) {
          <div class="ac-empty" data-testid="entries-empty">
            <mat-icon>filter_alt_off</mat-icon>
            <p class="ac-empty__title">{{ 'studio_accounting.entries.empty' | translate }}</p>
            <button mat-stroked-button type="button" data-testid="entries-empty-reset" (click)="reset()">{{ 'studio_ops.common.reset' | translate }}</button>
          </div>
        } @else {
          <div class="ac-empty" data-testid="entries-empty">
            <mat-icon>menu_book</mat-icon>
            <p class="ac-empty__title">{{ 'studio_accounting.entries.none_title' | translate }}</p>
            <p class="ac-empty__text sp-muted sp-small">{{ 'studio_accounting.entries.none_text' | translate }}</p>
            <div class="ac-empty__links">
              <a mat-stroked-button routerLink="." [queryParams]="{ tab: 'rules' }" queryParamsHandling="merge" data-testid="entries-empty-rules">
                {{ 'studio_accounting.entries.go_rules' | translate }}
              </a>
              <a mat-stroked-button routerLink="/index/studio/payments" data-testid="entries-empty-payments">
                {{ 'studio_accounting.entries.go_payments' | translate }}
              </a>
            </div>
          </div>
        }
      } @else {
        <div class="sp-scroll">
          <table class="sp-table" data-testid="entries-table" [attr.aria-label]="'studio_accounting.tabs.entries' | translate">
            <thead>
              <tr>
                <th>{{ 'studio_ops.common.date' | translate }}</th>
                <th>{{ 'studio_accounting.fields.piece' | translate }}</th>
                <th>{{ 'studio_accounting.fields.journal' | translate }}</th>
                <th>{{ 'studio_accounting.fields.label' | translate }}</th>
                <th class="ac-num">{{ 'studio_accounting.fields.amount' | translate }}</th>
                <th>{{ 'studio_ops.common.status' | translate }}</th>
              </tr>
            </thead>
            <tbody>
              @for (entry of list.items; track entry.id) {
                <tr class="cursor-pointer" tabindex="0" [attr.data-testid]="'entry-' + entry.id" (click)="open(entry.id)" (keydown.enter)="open(entry.id)">
                  <td class="whitespace-nowrap">{{ entry.entry_date | date: 'shortDate' }}</td>
                  <td class="whitespace-nowrap">{{ entry.reference || '—' }}</td>
                  <td>{{ entry.journal.code }}</td>
                  <td>{{ entry.label }}</td>
                  <td class="ac-num" data-testid="entry-amount">{{ entry.total === null ? '' : money(entry.total, entry.currency) }}</td>
                  <td>
                    <span class="sp-pill" [class]="tone(entry.status)">{{ 'studio_accounting.status.' + entry.status | translate }}</span>
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
        <div class="sp-bar ac-pager">
          <button mat-button type="button" class="sp-compact" data-testid="entries-previous" [disabled]="list.meta.page <= 1" (click)="goTo(list.meta.page - 1)">
            {{ 'studio_accounting.previous' | translate }}
          </button>
          <span class="sp-muted sp-small">{{ 'studio_accounting.page' | translate: { page: list.meta.page, last: list.meta.last_page, total: list.meta.total } }}</span>
          <button mat-button type="button" class="sp-compact" data-testid="entries-next" [disabled]="list.meta.page >= list.meta.last_page" (click)="goTo(list.meta.page + 1)">
            {{ 'studio_accounting.next' | translate }}
          </button>
        </div>
      }
    }

    </div>
    @if (selected(); as entry) {
      <aside class="ac-drawer" role="dialog" data-testid="entry-drawer" [attr.aria-label]="'studio_accounting.entries.detail' | translate">
        <div class="flex items-center">
          <h2 class="sp-section__title m-0">{{ entry.reference || ('studio_accounting.status.draft' | translate) }}</h2>
          <span class="sp-grow"></span>
          <button mat-icon-button type="button" data-testid="entry-close" [attr.aria-label]="'studio_ops.common.close' | translate" (click)="selected.set(null)">
            <mat-icon>close</mat-icon>
          </button>
        </div>
        <div>
          <span class="sp-pill" [class]="tone(entry.status)" data-testid="entry-status">{{ 'studio_accounting.status.' + entry.status | translate }}</span>
          @if (entry.reverses_entry_id) {
            <span class="sp-pill ml-2" data-testid="entry-is-reversal">{{ 'studio_accounting.entries.is_reversal' | translate }}</span>
          }
          @if (entry.reversed_by) {
            <span class="sp-pill ml-2" data-testid="entry-reversed">{{ 'studio_accounting.entries.reversed' | translate }}</span>
          }
        </div>
        <dl class="sp-small m-0">
          <dt class="sp-muted">{{ 'studio_ops.common.date' | translate }}</dt>
          <dd>{{ entry.entry_date }} · {{ entry.journal.code }} — {{ entry.journal.label }}</dd>
          <dt class="sp-muted">{{ 'studio_accounting.fields.label' | translate }}</dt>
          <dd>{{ entry.label }}</dd>
          @if (entry.piece_ref) {
            <dt class="sp-muted">{{ 'studio_accounting.fields.reference' | translate }}</dt>
            <dd>{{ entry.piece_ref }}</dd>
          }
          @if (entry.source_type) {
            <dt class="sp-muted">{{ 'studio_accounting.entries.source' | translate }}</dt>
            <dd>{{ entry.source_type }} · {{ entry.source_kind }}</dd>
          }
        </dl>
        <div class="sp-scroll">
          <table class="sp-table" data-testid="entry-lines">
            <thead>
              <tr>
                <th>{{ 'studio_accounting.fields.account' | translate }}</th>
                <th>{{ 'studio_accounting.fields.label' | translate }}</th>
                <th class="ac-num">{{ 'studio_accounting.fields.debit' | translate }}</th>
                <th class="ac-num">{{ 'studio_accounting.fields.credit' | translate }}</th>
              </tr>
            </thead>
            <tbody>
              @for (line of entry.lines; track line.line_no) {
                <tr>
                  <td>
                    <strong>{{ line.account }}</strong>
                    <div class="sp-muted sp-small">{{ line.account_label }}</div>
                  </td>
                  <td>{{ line.label }}</td>
                  <td class="ac-num">{{ line.debit ? money(line.debit, line.currency) : '' }}</td>
                  <td class="ac-num">{{ line.credit ? money(line.credit, line.currency) : '' }}</td>
                </tr>
              }
            </tbody>
            <tfoot>
              <tr data-testid="entry-totals">
                <td colspan="2">{{ 'studio_accounting.entries.total' | translate }}</td>
                <td class="ac-num">{{ money(sum(entry.lines, 'debit'), entry.currency) }}</td>
                <td class="ac-num">{{ money(sum(entry.lines, 'credit'), entry.currency) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
        <div class="flex flex-wrap gap-2 items-center">
          @if (entry.status === 'draft') {
            <button mat-flat-button color="primary" type="button" data-testid="entry-validate" [disabled]="busy()" (click)="validate(entry)">
              {{ 'studio_accounting.entries.validate' | translate }}
            </button>
            <button mat-stroked-button color="warn" type="button" data-testid="entry-delete" [disabled]="busy()" (click)="remove(entry)">
              {{ 'studio_ops.common.delete' | translate }}
            </button>
          } @else if (!entry.reversed_by && !entry.reverses_entry_id) {
            <mat-form-field subscriptSizing="dynamic" class="ac-field">
              <mat-label>{{ 'studio_accounting.entries.reverse_date' | translate }}</mat-label>
              <input matInput [matDatepicker]="reversePicker" data-testid="entry-reverse-date" (dateChange)="reverseDate.set(isoDay($event.value))" />
              <mat-datepicker-toggle matIconSuffix [for]="reversePicker" />
              <mat-datepicker #reversePicker />
            </mat-form-field>
            <button mat-flat-button color="warn" type="button" data-testid="entry-reverse" [disabled]="busy()" (click)="reverse(entry)">
              {{ 'studio_accounting.entries.reverse' | translate }}
            </button>
          }
        </div>
        <p class="sp-muted sp-small m-0">{{ 'studio_accounting.entries.immutable' | translate }}</p>
      </aside>
    }
  `
})
export class EntriesTabComponent implements OnInit {
  readonly meta = input.required<AccountingMeta>();

  private readonly api = inject(AccountingService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly tone = entryTone;

  readonly filters = signal<EntryFilters>({ ...EMPTY_ENTRY_FILTERS });
  readonly page = signal<EntriesPage | null>(null);
  readonly error = signal<OpsError | null>(null);
  readonly selected = signal<EntryDetail | null>(null);
  readonly busy = signal(false);
  readonly reverseDate = signal('');
  private readonly locale = inject(LOCALE_ID);

  /** The date range of the filter row (a Date, or a Moment with the Moment adapter). */
  readonly range = new FormGroup({ start: new FormControl<unknown>(null), end: new FormControl<unknown>(null) });
  /** The account filter sits under "more filters". */
  readonly moreFilters = signal(false);
  protected readonly isoDay = toIsoDay;

  /** Whether a filter is set: an empty list then means "no match", not "no entry yet". */
  readonly filtered = computed(() => {
    const f = this.filters();
    return Boolean(f.status || f.journal || f.from || f.to || f.q || f.account);
  });

  ngOnInit(): void {
    void this.load();
  }

  money(minor: number, currency: string): string {
    return formatAmount(minor, currency, this.meta().currencies, this.locale);
  }

  /** Sum of the debits or of the credits of the lines (minor units). */
  sum(lines: EntryLineRow[], side: 'debit' | 'credit'): number {
    return lines.reduce((total, line) => total + line[side], 0);
  }

  /** The range picker sent a start or an end: filter once both are set, or both cleared. */
  applyRange(): void {
    const { start, end } = this.range.getRawValue();
    const from = toIsoDay(start);
    const to = toIsoDay(end);
    if ((from && !to) || (!from && to)) {
      return;
    }
    this.setFilter({ from, to });
  }

  async load(): Promise<void> {
    const { data, error } = await this.api.entries(this.filters());
    this.error.set(error);
    if (data) {
      this.page.set(data);
    }
  }

  setFilter(changes: Partial<EntryFilters>): void {
    this.filters.update((current) => ({ ...current, ...changes, page: changes.page ?? 1 }));
    void this.load();
  }

  reset(): void {
    this.range.reset();
    this.filters.set({ ...EMPTY_ENTRY_FILTERS });
    void this.load();
  }

  goTo(page: number): void {
    this.setFilter({ page });
  }

  async open(id: number): Promise<void> {
    const { data, error } = await this.api.entry(id);
    if (data) {
      this.reverseDate.set('');
      this.selected.set(data);
    } else if (error) {
      this.notify(describeError(this.translate, error));
    }
  }

  async validate(entry: EntryDetail): Promise<void> {
    await this.act(this.api.validate(entry.id), 'studio_accounting.entries.validated');
  }

  async reverse(entry: EntryDetail): Promise<void> {
    await this.act(this.api.reverse(entry.id, this.reverseDate()), 'studio_accounting.entries.reversal_done');
  }

  async remove(entry: EntryDetail): Promise<void> {
    this.busy.set(true);
    const { error } = await this.api.deleteEntry(entry.id);
    this.busy.set(false);
    if (error) {
      this.notify(describeError(this.translate, error));
      return;
    }
    this.selected.set(null);
    await this.load();
  }

  private async act(request: Promise<{ data: EntryDetail | null; error: OpsError | null }>, doneKey: string): Promise<void> {
    this.busy.set(true);
    const { data, error } = await request;
    this.busy.set(false);
    if (error || !data) {
      this.notify(error ? describeError(this.translate, error) : '');
      return;
    }
    this.notify(this.translate.instant(doneKey));
    this.selected.set(null);
    await this.load();
  }

  private notify(message: string): void {
    if (message) {
      this.snackbar.open(message, undefined, { duration: 4000 });
    }
  }
}
