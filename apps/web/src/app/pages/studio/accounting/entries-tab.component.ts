import { ChangeDetectionStrategy, Component, OnInit, inject, input, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import {
  AccountingMeta,
  AccountingService,
  EMPTY_ENTRY_FILTERS,
  EntriesPage,
  EntryDetail,
  EntryFilters,
  describeError,
  entryTone,
  formatMinor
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
  imports: [FormsModule, MatButtonModule, MatFormFieldModule, MatIconModule, MatInputModule, MatSelectModule, TranslateModule],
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

    .ac-field {
      min-width: 150px;
    }
  `,
  template: `
    <div class="sp-bar" data-testid="entries-filters" style="flex-wrap: wrap; gap: 8px 12px">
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
      <mat-form-field subscriptSizing="dynamic" class="ac-field">
        <mat-label>{{ 'studio_ops.common.from' | translate }}</mat-label>
        <input matInput type="date" data-testid="entries-filter-from" [ngModel]="filters().from" (ngModelChange)="setFilter({ from: $event })" />
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" class="ac-field">
        <mat-label>{{ 'studio_ops.common.to' | translate }}</mat-label>
        <input matInput type="date" data-testid="entries-filter-to" [ngModel]="filters().to" (ngModelChange)="setFilter({ to: $event })" />
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" class="ac-field">
        <mat-label>{{ 'studio_accounting.fields.account' | translate }}</mat-label>
        <input matInput inputmode="numeric" data-testid="entries-filter-account" [ngModel]="filters().account" (ngModelChange)="setFilter({ account: $event })" />
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" class="ac-field">
        <mat-label>{{ 'studio_ops.common.search' | translate }}</mat-label>
        <input matInput data-testid="entries-filter-q" [ngModel]="filters().q" (ngModelChange)="setFilter({ q: $event })" />
      </mat-form-field>
      <span class="sp-grow"></span>
      <button mat-button type="button" class="sp-compact" data-testid="entries-reset" (click)="reset()">{{ 'studio_ops.common.reset' | translate }}</button>
    </div>

    @if (error(); as failure) {
      <p role="alert" class="sp-alert" data-testid="entries-error">{{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}</p>
    }

    @if (page(); as list) {
      @if (list.items.length === 0) {
        <p class="sp-muted p-6" data-testid="entries-empty">{{ 'studio_accounting.entries.empty' | translate }}</p>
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
                <tr class="cursor-pointer" [attr.data-testid]="'entry-' + entry.id" (click)="open(entry.id)">
                  <td class="whitespace-nowrap">{{ entry.entry_date }}</td>
                  <td class="whitespace-nowrap">{{ entry.reference || '—' }}</td>
                  <td>{{ entry.journal.code }}</td>
                  <td>{{ entry.label }}</td>
                  <td class="ac-num">{{ entry.total === null ? '' : money(entry.total, entry.currency) }}</td>
                  <td>
                    <span class="sp-pill" [class]="tone(entry.status)">{{ 'studio_accounting.status.' + entry.status | translate }}</span>
                  </td>
                </tr>
              }
            </tbody>
          </table>
        </div>
        <div class="sp-bar" style="justify-content: flex-end; border-bottom: 0">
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
              <input matInput type="date" data-testid="entry-reverse-date" [ngModel]="reverseDate()" (ngModelChange)="reverseDate.set($event)" />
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

  ngOnInit(): void {
    void this.load();
  }

  money(minor: number, currency: string): string {
    return formatMinor(minor, currency, this.meta().currencies);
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
