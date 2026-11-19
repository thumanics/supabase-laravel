import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import {
  ALERT_COMPARATORS,
  ALERT_SEVERITIES,
  AlertChannel,
  AlertComparator,
  AlertMetric,
  AlertRule,
  AlertRuleInput,
  AlertSeverity,
  AlertsService,
  MetricValue
} from './alerts.service';

export interface AlertRuleDialogData {
  /** The rule to change; null to add one. */
  rule: AlertRule | null;
  metrics: AlertMetric[];
  channels: AlertChannel[];
}

const filled = [Validators.required, Validators.pattern(/\S/)];

/**
 * One alert rule: the metric picker shows the unit and the current value of
 * each metric, the rest is the condition (comparator, threshold, window, "for"
 * evaluations), the severity, the channels and the repeat interval. The dialog
 * saves by itself and closes with the rule as the API stored it.
 */
@Component({
  selector: 'vex-alert-rule-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ReactiveFormsModule,
    MatButtonModule,
    MatDialogModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    MatSlideToggleModule,
    TranslateModule
  ],
  templateUrl: './alert-rule-dialog.component.html'
})
export class AlertRuleDialogComponent implements OnInit {
  private readonly api = inject(AlertsService);
  private readonly dialogRef = inject<MatDialogRef<AlertRuleDialogComponent, AlertRule>>(MatDialogRef);
  private readonly fb = inject(FormBuilder);
  protected readonly data = inject<AlertRuleDialogData>(MAT_DIALOG_DATA);
  protected readonly rule = this.data.rule;

  protected readonly editing = this.rule !== null;
  protected readonly comparators = ALERT_COMPARATORS;
  protected readonly severities = ALERT_SEVERITIES;

  readonly saving = signal(false);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  readonly formError = signal<string | null>(null);
  readonly values = signal<Record<string, MetricValue>>({});
  readonly metricKey = signal(this.rule?.metric ?? this.data.metrics[0]?.key ?? '');

  readonly form = this.fb.nonNullable.group({
    name: [this.rule?.name ?? '', [...filled, Validators.maxLength(120)]],
    enabled: [this.rule?.enabled ?? true],
    metric: [this.rule?.metric ?? this.data.metrics[0]?.key ?? '', Validators.required],
    comparator: [this.rule?.comparator ?? ('>' as AlertComparator)],
    threshold: [this.rule?.threshold ?? 0, [Validators.required]],
    window_minutes: [this.rule?.window_minutes ?? 5, [Validators.required, Validators.min(1), Validators.max(1440)]],
    for_minutes: [this.rule?.for_minutes ?? 0, [Validators.required, Validators.min(0), Validators.max(1440)]],
    severity: [this.rule?.severity ?? ('warning' as AlertSeverity)],
    channels: [this.rule?.channels ?? ([] as number[])],
    repeat_minutes: [this.rule?.repeat_minutes ?? 60, [Validators.required, Validators.min(0), Validators.max(10080)]],
    notes: [this.rule?.notes ?? '', Validators.maxLength(1000)]
  });

  readonly selected = computed(() => this.data.metrics.find((metric) => metric.key === this.metricKey()) ?? null);
  readonly current = computed(() => this.values()[this.metricKey()] ?? null);

  ngOnInit(): void {
    void this.api.metrics(this.form.controls.window_minutes.value).then(({ data }) => {
      if (data) {
        this.values.set(Object.fromEntries(data.map((value) => [value.key, value])));
      }
    });
  }

  metricChanged(): void {
    this.metricKey.set(this.form.controls.metric.value);
  }

  protected valueOf(key: string): MetricValue | null {
    return this.values()[key] ?? null;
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
    const input: AlertRuleInput = {
      name: v.name.trim(),
      enabled: v.enabled,
      metric: v.metric,
      comparator: v.comparator,
      threshold: Number(v.threshold),
      window_minutes: Number(v.window_minutes),
      for_minutes: Number(v.for_minutes),
      severity: v.severity,
      channels: v.channels,
      repeat_minutes: Number(v.repeat_minutes),
      notes: v.notes.trim() === '' ? null : v.notes.trim()
    };
    const { data, error } = this.rule ? await this.api.updateRule(this.rule.id, input) : await this.api.createRule(input);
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
