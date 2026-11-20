import { ChangeDetectionStrategy, Component, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { OpsError } from '../ops/ops-http';
import { AccountingJournal, AccountingMeta, AccountingService, describeError } from './accounting.service';

/**
 * The journals (VT sales, AC purchases, BQ bank, MM mobile money, CA cash, OD
 * miscellaneous). A journal is added with a code, renamed and deactivated.
 */
@Component({
  selector: 'vex-accounting-journals',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, MatButtonModule, MatFormFieldModule, MatInputModule, MatSelectModule, MatSlideToggleModule, TranslateModule],
  template: `
    <section class="sp-section" aria-labelledby="jr-new">
      <h2 id="jr-new" class="sp-section__title">{{ 'studio_accounting.journals.add' | translate }}</h2>
      <div class="sp-fields">
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.fields.code' | translate }}</mat-label>
          <input matInput maxlength="8" data-testid="journal-new-code" [ngModel]="draft().code" (ngModelChange)="patch({ code: $event.toUpperCase() })" />
          <mat-hint>{{ 'studio_accounting.journals.code_hint' | translate }}</mat-hint>
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.fields.label' | translate }}</mat-label>
          <input matInput data-testid="journal-new-label" [ngModel]="draft().label" (ngModelChange)="patch({ label: $event })" />
        </mat-form-field>
        <mat-form-field>
          <mat-label>{{ 'studio_accounting.fields.type' | translate }}</mat-label>
          <mat-select data-testid="journal-new-type" [value]="draft().type" (selectionChange)="patch({ type: $event.value })">
            @for (type of meta().journal_types; track type) {
              <mat-option [value]="type">{{ 'studio_accounting.journal_types.' + type | translate }}</mat-option>
            }
          </mat-select>
        </mat-form-field>
      </div>
      @if (formError(); as message) {
        <p role="alert" class="sp-alert" data-testid="journal-new-error">{{ message }}</p>
      }
      <button mat-flat-button color="primary" type="button" data-testid="journal-add" [disabled]="!canAdd()" (click)="add()">
        {{ 'studio_accounting.journals.add' | translate }}
      </button>
    </section>

    <div class="sp-scroll">
      <table class="sp-table" data-testid="journals-table" [attr.aria-label]="'studio_accounting.tabs.journals' | translate">
        <thead>
          <tr>
            <th>{{ 'studio_accounting.fields.code' | translate }}</th>
            <th>{{ 'studio_accounting.fields.label' | translate }}</th>
            <th>{{ 'studio_accounting.fields.type' | translate }}</th>
            <th>{{ 'studio_accounting.accounts.active' | translate }}</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @for (journal of meta().journals; track journal.id) {
            <tr [attr.data-testid]="'journal-' + journal.code">
              <td class="font-semibold">{{ journal.code }}</td>
              <td>
                @if (editing()?.id === journal.id) {
                  <mat-form-field subscriptSizing="dynamic" style="min-width: 260px">
                    <mat-label>{{ 'studio_accounting.fields.label' | translate }}</mat-label>
                    <input matInput data-testid="journal-edit-label" [ngModel]="editing()?.label" (ngModelChange)="editLabel($event)" />
                  </mat-form-field>
                } @else {
                  {{ journal.label }}
                }
              </td>
              <td>{{ 'studio_accounting.journal_types.' + journal.type | translate }}</td>
              <td>
                <mat-slide-toggle
                  [checked]="journal.active"
                  [attr.data-testid]="'journal-active-' + journal.code"
                  [aria-label]="'studio_accounting.accounts.active' | translate"
                  (change)="toggle(journal, $event.checked)" />
              </td>
              <td class="text-right whitespace-nowrap">
                @if (editing()?.id === journal.id) {
                  <button mat-button type="button" class="sp-compact" data-testid="journal-save" (click)="saveEdit()">{{ 'studio_ops.common.save' | translate }}</button>
                  <button mat-button type="button" class="sp-compact" (click)="editing.set(null)">{{ 'studio_ops.common.cancel' | translate }}</button>
                } @else {
                  <button mat-button type="button" class="sp-compact" (click)="editing.set({ id: journal.id, label: journal.label })">{{ 'studio_ops.common.edit' | translate }}</button>
                }
              </td>
            </tr>
          }
        </tbody>
      </table>
    </div>
  `
})
export class JournalsTabComponent {
  readonly meta = input.required<AccountingMeta>();
  readonly changed = output<void>();

  private readonly api = inject(AccountingService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly draft = signal({ code: '', label: '', type: 'misc' });
  readonly formError = signal<string | null>(null);
  readonly editing = signal<{ id: number; label: string } | null>(null);

  canAdd(): boolean {
    const draft = this.draft();
    return /^[A-Z0-9]{2,8}$/.test(draft.code) && draft.label.trim().length > 0;
  }

  patch(changes: Partial<ReturnType<typeof this.draft>>): void {
    this.draft.update((current) => ({ ...current, ...changes }));
  }

  async add(): Promise<void> {
    const draft = this.draft();
    const { error } = await this.api.createJournal({ code: draft.code, label: draft.label.trim(), type: draft.type });
    if (error) {
      this.formError.set(this.firstDetail(error));
      return;
    }
    this.formError.set(null);
    this.draft.set({ code: '', label: '', type: 'misc' });
    this.changed.emit();
  }

  editLabel(label: string): void {
    this.editing.update((current) => (current ? { ...current, label } : current));
  }

  async saveEdit(): Promise<void> {
    const current = this.editing();
    if (!current || !current.label.trim()) {
      return;
    }
    await this.update(current.id, { label: current.label.trim() });
    this.editing.set(null);
  }

  toggle(journal: AccountingJournal, active: boolean): Promise<void> {
    return this.update(journal.id, { active });
  }

  private async update(id: number, input: Partial<Pick<AccountingJournal, 'label' | 'active'>>): Promise<void> {
    const { error } = await this.api.updateJournal(id, input);
    if (error) {
      this.snackbar.open(describeError(this.translate, error), undefined, { duration: 4000 });
    }
    this.changed.emit();
  }

  private firstDetail(error: OpsError): string {
    const first = error.details ? Object.values(error.details)[0]?.[0] : undefined;
    return first ?? error.message;
  }
}
