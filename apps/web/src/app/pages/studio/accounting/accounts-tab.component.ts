import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { OpsError } from '../ops/ops-http';
import { AccountDialogComponent, AccountDialogData } from './account-dialog.component';
import { AccountFilters, AccountingAccount, AccountingService } from './accounting.service';

/**
 * The chart of accounts (SYSCOHADA révisé). The list is the screen: an account
 * is added or edited (labels, active flag; the number never changes) in a
 * dialog. A deactivated account stays in the past entries, no new entry takes it.
 */
@Component({
  selector: 'vex-accounting-accounts',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'sp-tabpanel' },
  imports: [FormsModule, MatButtonModule, MatFormFieldModule, MatIconModule, MatInputModule, MatSelectModule, TranslateModule],
  styles: `
    .ac-bar {
      gap: 8px 12px;

      .ac-field {
        min-width: 150px;
      }

      .ac-field--search {
        flex: 1 1 200px;
        max-width: 320px;
      }
    }
  `,
  template: `
    <div class="sp-card">
    <div class="sp-bar ac-bar" data-testid="accounts-filters">
      <mat-form-field subscriptSizing="dynamic" class="ac-field">
        <mat-label>{{ 'studio_accounting.fields.class' | translate }}</mat-label>
        <mat-select data-testid="accounts-filter-class" [value]="filters().class" (selectionChange)="setFilter({ class: $event.value })">
          <mat-option value="">{{ 'studio_ops.common.all' | translate }}</mat-option>
          @for (digit of classes; track digit) {
            <mat-option [value]="digit">{{ 'studio_accounting.classes.' + digit | translate }}</mat-option>
          }
        </mat-select>
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" class="ac-field">
        <mat-label>{{ 'studio_ops.common.status' | translate }}</mat-label>
        <mat-select data-testid="accounts-filter-active" [value]="filters().active" (selectionChange)="setFilter({ active: $event.value })">
          <mat-option value="">{{ 'studio_ops.common.all' | translate }}</mat-option>
          <mat-option value="1">{{ 'studio_accounting.accounts.active' | translate }}</mat-option>
          <mat-option value="0">{{ 'studio_accounting.accounts.inactive' | translate }}</mat-option>
        </mat-select>
      </mat-form-field>
      <mat-form-field subscriptSizing="dynamic" class="ac-field ac-field--search">
        <mat-label>{{ 'studio_ops.common.search' | translate }}</mat-label>
        <input matInput data-testid="accounts-filter-q" [ngModel]="filters().q" (ngModelChange)="setFilter({ q: $event })" />
      </mat-form-field>
      <span class="sp-grow"></span>
      <button mat-flat-button color="primary" type="button" class="sp-compact" data-testid="account-new" (click)="openDialog(null)">
        <mat-icon>add</mat-icon>
        {{ 'studio_accounting.accounts.add' | translate }}
      </button>
    </div>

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
            <th>{{ 'studio_ops.common.status' | translate }}</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @for (account of accounts(); track account.id) {
            <tr [attr.data-testid]="'account-' + account.number">
              <td class="whitespace-nowrap font-semibold">{{ account.number }}</td>
              <td>
                {{ account.label }}
                @if (account.label_en) {
                  <div class="sp-muted sp-small">{{ account.label_en }}</div>
                }
              </td>
              <td>{{ account.class }}</td>
              <td>{{ 'studio_accounting.account_types.' + account.type | translate }}</td>
              <td>
                <span class="sp-pill" [class.sp-pill--ok]="account.active" [attr.data-testid]="'account-active-' + account.number">
                  {{ (account.active ? 'studio_accounting.accounts.active' : 'studio_accounting.accounts.inactive') | translate }}
                </span>
              </td>
              <td class="text-right whitespace-nowrap">
                <button
                  mat-icon-button
                  type="button"
                  [attr.data-testid]="'account-edit-' + account.number"
                  [attr.aria-label]="'studio_ops.common.edit' | translate"
                  (click)="openDialog(account)">
                  <mat-icon>edit</mat-icon>
                </button>
              </td>
            </tr>
          } @empty {
            <tr>
              <td colspan="6" class="sp-muted" data-testid="accounts-empty">{{ 'studio_accounting.accounts.empty' | translate }}</td>
            </tr>
          }
        </tbody>
      </table>
    </div>
    </div>
  `
})
export class AccountsTabComponent implements OnInit {
  private readonly api = inject(AccountingService);
  private readonly dialog = inject(MatDialog);

  protected readonly classes = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];

  readonly filters = signal<AccountFilters>({ class: '', q: '', active: '' });
  readonly accounts = signal<AccountingAccount[]>([]);
  readonly error = signal<OpsError | null>(null);

  ngOnInit(): void {
    void this.load();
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

  /** The dialog adds (null) or edits an account; the list reloads once it saved. */
  async openDialog(account: AccountingAccount | null): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<AccountDialogComponent, AccountDialogData, boolean>(AccountDialogComponent, {
          width: '520px',
          maxWidth: '95vw',
          disableClose: true,
          data: { account }
        })
        .afterClosed()
    );
    if (saved) {
      await this.load();
    }
  }
}
