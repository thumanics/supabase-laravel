import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { AccountFilters, AccountingAccount, AccountingService, describeError } from './accounting.service';

/**
 * The chart of accounts (SYSCOHADA révisé). An account is added (digits only,
 * its class is the first digit), renamed (the number never changes) and
 * deactivated (it stays in the past entries, no new entry takes it).
 */
@Component({
  selector: 'vex-accounting-accounts',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatSlideToggleModule, TranslateModule],
  template: `
    <div class="sp-bar" data-testid="accounts-filters" style="flex-wrap: wrap; gap: 8px 12px">
      <mat-form-field subscriptSizing="dynamic" style="min-width: 150px">
        <mat-label>{{ 'studio_accounting.fields.class' | translate }}</mat-label>
        <mat-select data-testid="accounts-filter-class" [value]="filters().class" (selectionChange)="setFilter({ class: $event.value })">
          <mat-option value="">{{ 'studio_ops.common.all' | translate }}</mat-option>
          @for (digit of classes; track digit) {
            <mat-option [value]="digit">{{ 'studio_accounting.classes.' + digit | translate }}</mat-option>
          }
        </mat-select>
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" style="min-width: 150px">
        <mat-label>{{ 'studio_ops.common.status' | translate }}</mat-label>
        <mat-select data-testid="accounts-filter-active" [value]="filters().active" (selectionChange)="setFilter({ active: $event.value })">
          <mat-option value="">{{ 'studio_ops.common.all' | translate }}</mat-option>
          <mat-option value="1">{{ 'studio_accounting.accounts.active' | translate }}</mat-option>
          <mat-option value="0">{{ 'studio_accounting.accounts.inactive' | translate }}</mat-option>
        </mat-select>
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" style="min-width: 200px">
        <mat-label>{{ 'studio_ops.common.search' | translate }}</mat-label>
        <input matInput data-testid="accounts-filter-q" [ngModel]="filters().q" (ngModelChange)="setFilter({ q: $event })" />
      </mat-form-field>
    </div>

    <section class="sp-section" aria-labelledby="ac-new">
      <h2 id="ac-new" class="sp-section__title">{{ 'studio_accounting.accounts.add' | translate }}</h2>
      <div class="sp-fields">
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.fields.number' | translate }}</mat-label>
          <input matInput inputmode="numeric" maxlength="12" data-testid="account-new-number" [ngModel]="draft().number" (ngModelChange)="patch({ number: $event })" />
          <mat-hint>{{ 'studio_accounting.accounts.number_hint' | translate }}</mat-hint>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.accounts.label_fr' | translate }}</mat-label>
          <input matInput data-testid="account-new-label" [ngModel]="draft().label" (ngModelChange)="patch({ label: $event })" />
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.accounts.label_en' | translate }}</mat-label>
          <input matInput [ngModel]="draft().label_en" (ngModelChange)="patch({ label_en: $event })" />
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.accounts.label_pt' | translate }}</mat-label>
          <input matInput [ngModel]="draft().label_pt" (ngModelChange)="patch({ label_pt: $event })" />
        </mat-form-field>
      </div>
      @if (formError(); as message) {
        <p role="alert" class="sp-alert" data-testid="account-new-error">{{ message }}</p>
      }
      <button mat-flat-button color="primary" type="button" data-testid="account-add" [disabled]="!canAdd()" (click)="add()">
        {{ 'studio_accounting.accounts.add' | translate }}
      </button>
    </section>

    @if (error(); as failure) {
      <p role="alert" class="sp-alert" data-testid="accounts-error">{{ 'studio_ops.common.load_error' | translate }} {{ failure.message }}</p>
    }

    <div class="sp-scroll">
      <table class="sp-table" data-testid="accounts-table" [attr.aria-label]="'studio_accounting.tabs.accounts' | translate">
        <thead>
          <tr>
            <th>{{ 'studio_accounting.fields.number' | translate }}</th>
            <th>{{ 'studio_accounting.fields.label' | translate }}</th>
            <th>{{ 'studio_accounting.fields.class' | translate }}</th>
            <th>{{ 'studio_accounting.fields.type' | translate }}</th>
            <th>{{ 'studio_accounting.accounts.active' | translate }}</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @for (account of accounts(); track account.id) {
            <tr [attr.data-testid]="'account-' + account.number">
              <td class="whitespace-nowrap font-semibold">{{ account.number }}</td>
              <td>
                @if (editing()?.id === account.id) {
                  <mat-form-field subscriptSizing="dynamic" style="min-width: 260px">
                    <mat-label>{{ 'studio_accounting.accounts.label_fr' | translate }}</mat-label>
                    <input matInput data-testid="account-edit-label" [ngModel]="editing()?.label" (ngModelChange)="editLabel($event)" />
                  </mat-form-field>
                } @else {
                  {{ account.label }}
                  @if (account.label_en) {
                    <div class="sp-muted sp-small">{{ account.label_en }}</div>
                  }
                }
              </td>
              <td>{{ account.class }}</td>
              <td>{{ 'studio_accounting.account_types.' + account.type | translate }}</td>
              <td>
                <mat-slide-toggle
                  [checked]="account.active"
                  [attr.data-testid]="'account-active-' + account.number"
                  [aria-label]="'studio_accounting.accounts.active' | translate"
                  (change)="toggle(account, $event.checked)" />
              </td>
              <td class="text-right whitespace-nowrap">
                @if (editing()?.id === account.id) {
                  <button mat-button type="button" class="sp-compact" data-testid="account-save" (click)="saveEdit()">{{ 'studio_ops.common.save' | translate }}</button>
                  <button mat-button type="button" class="sp-compact" (click)="editing.set(null)">{{ 'studio_ops.common.cancel' | translate }}</button>
                } @else {
                  <button mat-button type="button" class="sp-compact" [attr.data-testid]="'account-edit-' + account.number" (click)="editing.set({ id: account.id, label: account.label })">
                    {{ 'studio_ops.common.edit' | translate }}
                  </button>
                }
              </td>
            </tr>
          }
        </tbody>
      </table>
    </div>
  `
})
export class AccountsTabComponent implements OnInit {
  private readonly api = inject(AccountingService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  protected readonly classes = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];

  readonly filters = signal<AccountFilters>({ class: '', q: '', active: '' });
  readonly accounts = signal<AccountingAccount[]>([]);
  readonly error = signal<OpsError | null>(null);
  readonly formError = signal<string | null>(null);
  readonly draft = signal({ number: '', label: '', label_en: '', label_pt: '' });
  readonly editing = signal<{ id: number; label: string } | null>(null);

  ngOnInit(): void {
    void this.load();
  }

  canAdd(): boolean {
    const draft = this.draft();
    return /^[1-9][0-9]{0,11}$/.test(draft.number) && draft.label.trim().length > 0;
  }

  patch(changes: Partial<ReturnType<typeof this.draft>>): void {
    this.draft.update((current) => ({ ...current, ...changes }));
  }

  setFilter(changes: Partial<AccountFilters>): void {
    this.filters.update((current) => ({ ...current, ...changes }));
    void this.load();
  }

  async load(): Promise<void> {
    const { data, error } = await this.api.accounts(this.filters());
    this.error.set(error);
    if (data) {
      this.accounts.set(data);
    }
  }

  async add(): Promise<void> {
    const draft = this.draft();
    const { data, error } = await this.api.createAccount({
      number: draft.number,
      label: draft.label.trim(),
      label_en: draft.label_en.trim() || null,
      label_pt: draft.label_pt.trim() || null
    });
    if (error || !data) {
      this.formError.set(error ? this.firstDetail(error) : null);
      return;
    }
    this.formError.set(null);
    this.draft.set({ number: '', label: '', label_en: '', label_pt: '' });
    await this.load();
  }

  editLabel(label: string): void {
    this.editing.update((current) => (current ? { ...current, label } : current));
  }

  async saveEdit(): Promise<void> {
    const current = this.editing();
    if (!current || !current.label.trim()) {
      return;
    }
    const { error } = await this.api.updateAccount(current.id, { label: current.label.trim() });
    if (error) {
      this.snackbar.open(describeError(this.translate, error), undefined, { duration: 4000 });
      return;
    }
    this.editing.set(null);
    await this.load();
  }

  async toggle(account: AccountingAccount, active: boolean): Promise<void> {
    const { error } = await this.api.updateAccount(account.id, { active });
    if (error) {
      this.snackbar.open(describeError(this.translate, error), undefined, { duration: 4000 });
    }
    await this.load();
  }

  private firstDetail(error: OpsError): string {
    const first = error.details ? Object.values(error.details)[0]?.[0] : undefined;
    return first ?? error.message;
  }
}
