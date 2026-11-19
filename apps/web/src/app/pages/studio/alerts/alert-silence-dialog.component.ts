import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';
import { AlertRule, AlertSilence, AlertsService } from './alerts.service';

export interface AlertSilenceDialogData {
  rules: AlertRule[];
  /** The rule to silence; null for every rule. */
  ruleId: number | null;
}

/** `datetime-local` value (local time, no zone) for a date. */
export function localInputValue(date: Date): string {
  const pad = (n: number): string => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/**
 * Silence one rule, or all of them, until a date: the events are still
 * recorded, the notifications are not sent.
 */
@Component({
  selector: 'vex-alert-silence-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, MatSelectModule, TranslateModule],
  templateUrl: './alert-silence-dialog.component.html'
})
export class AlertSilenceDialogComponent {
  private readonly api = inject(AlertsService);
  private readonly dialogRef = inject<MatDialogRef<AlertSilenceDialogComponent, AlertSilence>>(MatDialogRef);
  private readonly fb = inject(FormBuilder);
  protected readonly data = inject<AlertSilenceDialogData>(MAT_DIALOG_DATA);

  readonly saving = signal(false);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  readonly formError = signal<string | null>(null);

  readonly form = this.fb.group({
    rule_id: this.fb.control<number | null>(this.data.ruleId),
    until: this.fb.nonNullable.control(localInputValue(new Date(Date.now() + 3600_000)), Validators.required),
    reason: this.fb.nonNullable.control('', [Validators.required, Validators.pattern(/\S/), Validators.maxLength(500)])
  });

  /** Quick durations, in hours. */
  protected readonly presets = [1, 4, 24, 72];

  protected setHours(hours: number): void {
    this.form.controls.until.setValue(localInputValue(new Date(Date.now() + hours * 3600_000)));
  }

  async save(): Promise<void> {
    if (this.form.invalid || this.saving()) {
      this.form.markAllAsTouched();
      return;
    }

    this.saving.set(true);
    this.fieldErrors.set({});
    this.formError.set(null);
    const v = this.form.getRawValue();
    const { data, error } = await this.api.createSilence({
      rule_id: v.rule_id,
      until: new Date(v.until).toISOString(),
      reason: v.reason.trim()
    });
    this.saving.set(false);

    if (error) {
      this.fieldErrors.set(error.details ?? {});
      this.formError.set(
        error.code === 'reauthentication_required'
          ? 'studio_alerts.errors.reauthentication_required'
          : error.details
            ? 'studio_alerts.errors.invalid'
            : error.message
      );
      return;
    }
    if (data) {
      this.dialogRef.close(data);
    }
  }

  protected errorOf(key: string): string | null {
    return this.fieldErrors()[key]?.[0] ?? null;
  }
}
