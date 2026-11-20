import { ChangeDetectionStrategy, Component, inject, input, output } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AccountingJournal, AccountingMeta } from './accounting.service';
import { JournalDialogComponent, JournalDialogData } from './journal-dialog.component';

/**
 * The journals (VT sales, AC purchases, BQ bank, MM mobile money, CA cash, OD
 * miscellaneous). A journal is added with a code, edited (label, type, active)
 * in a dialog; its code never changes.
 */
@Component({
  selector: 'vex-accounting-journals',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'sp-tabpanel' },
  imports: [MatButtonModule, MatIconModule, TranslateModule],
  template: `
    <div class="sp-card">
    <div class="sp-bar" data-testid="journals-bar">
      <span class="sp-grow"></span>
      <button mat-flat-button color="primary" type="button" class="sp-compact" data-testid="journal-new" (click)="openDialog(null)">
        <mat-icon>add</mat-icon>
        {{ 'studio_accounting.journals.add' | translate }}
      </button>
    </div>

    <div class="sp-scroll">
      <table class="sp-table" data-testid="journals-table" [attr.aria-label]="'studio_accounting.tabs.journals' | translate">
        <thead>
          <tr>
            <th>{{ 'studio_accounting.fields.code' | translate }}</th>
            <th>{{ 'studio_accounting.fields.label' | translate }}</th>
            <th>{{ 'studio_accounting.fields.type' | translate }}</th>
            <th>{{ 'studio_ops.common.status' | translate }}</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @for (journal of meta().journals; track journal.id) {
            <tr [attr.data-testid]="'journal-' + journal.code">
              <td class="font-semibold">{{ journal.code }}</td>
              <td>{{ journal.label }}</td>
              <td>{{ 'studio_accounting.journal_types.' + journal.type | translate }}</td>
              <td>
                <span class="sp-pill" [class.sp-pill--ok]="journal.active" [attr.data-testid]="'journal-active-' + journal.code">
                  {{ (journal.active ? 'studio_accounting.accounts.active' : 'studio_accounting.accounts.inactive') | translate }}
                </span>
              </td>
              <td class="text-right whitespace-nowrap">
                <button
                  mat-icon-button
                  type="button"
                  [attr.data-testid]="'journal-edit-' + journal.code"
                  [attr.aria-label]="'studio_ops.common.edit' | translate"
                  (click)="openDialog(journal)">
                  <mat-icon>edit</mat-icon>
                </button>
              </td>
            </tr>
          }
        </tbody>
      </table>
    </div>    </div>

  `
})
export class JournalsTabComponent {
  readonly meta = input.required<AccountingMeta>();
  readonly changed = output<void>();

  private readonly dialog = inject(MatDialog);

  /** The dialog adds (null) or edits a journal; the shell reloads the journals once it saved. */
  async openDialog(journal: AccountingJournal | null): Promise<void> {
    const saved = await firstValueFrom(
      this.dialog
        .open<JournalDialogComponent, JournalDialogData, boolean>(JournalDialogComponent, {
          width: '480px',
          maxWidth: '95vw',
          disableClose: true,
          data: { journal, journalTypes: this.meta().journal_types }
        })
        .afterClosed()
    );
    if (saved) {
      this.changed.emit();
    }
  }
}
