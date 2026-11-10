import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { AbstractControl, FormBuilder, ReactiveFormsModule, ValidationErrors, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { debounceTime, distinctUntilChanged, map, startWith } from 'rxjs';
import {
  CronAllowList,
  CronJob,
  CronJobInput,
  CronJobType,
  CronService,
  formatInTimezone,
  looksLikeCronExpression
} from './cron.service';

export interface CronJobDialogData {
  /** The job to edit; absent to create one. */
  job?: CronJob;
  allowList: CronAllowList;
}

export const CRON_NAME_PATTERN = /^[a-z0-9][a-z0-9_.:-]*$/i;

/** Five fields or a macro: the shape only, the API validates the values. */
export function cronExpressionValidator(control: AbstractControl): ValidationErrors | null {
  const value = String(control.value ?? '').trim();
  return value === '' || looksLikeCronExpression(value) ? null : { cron: true };
}

/** Empty, or a JSON object (`{"--days": 7}`): the arguments of the command or job. */
export function jsonObjectValidator(control: AbstractControl): ValidationErrors | null {
  return parseArguments(String(control.value ?? '')) === undefined ? { json: true } : null;
}

/** `null` when empty, the object when valid, `undefined` when not a JSON object. */
export function parseArguments(text: string): Record<string, unknown> | null | undefined {
  if (text.trim() === '') {
    return null;
  }
  try {
    const parsed: unknown = JSON.parse(text);
    return typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed)
      ? (parsed as Record<string, unknown>)
      : undefined;
  } catch {
    return undefined;
  }
}

/**
 * Create / edit a scheduled job. The expression is checked on the client
 * (shape) and explained by the API: POST /api/cron/preview answers the next
 * runs in the timezone of the job, or why the expression is refused.
 */
@Component({
  selector: 'vex-cron-job-dialog',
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
  templateUrl: './cron-job-dialog.component.html'
})
export class CronJobDialogComponent implements OnInit {
  private readonly cron = inject(CronService);
  private readonly dialogRef = inject<MatDialogRef<CronJobDialogComponent, CronJob>>(MatDialogRef);
  private readonly destroyRef = inject(DestroyRef);
  private readonly fb = inject(FormBuilder);
  private readonly translate = inject(TranslateService);
  protected readonly data = inject<CronJobDialogData>(MAT_DIALOG_DATA);

  readonly saving = signal(false);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  readonly formError = signal<string | null>(null);

  /** Next runs answered by the API for the current expression. */
  readonly nextRuns = signal<string[]>([]);
  readonly previewTimezone = signal<string | null>(null);
  readonly previewError = signal<string | null>(null);
  readonly previewing = signal(false);

  readonly form = this.fb.nonNullable.group({
    name: [this.data.job?.name ?? '', [Validators.required, Validators.maxLength(100), Validators.pattern(CRON_NAME_PATTERN)]],
    description: [this.data.job?.description ?? '', [Validators.maxLength(255)]],
    schedule: [this.data.job?.schedule ?? '', [Validators.required, Validators.maxLength(100), cronExpressionValidator]],
    timezone: [this.data.job?.timezone ?? '', [Validators.maxLength(64)]],
    type: [(this.data.job?.type ?? 'command') as CronJobType, [Validators.required]],
    target: [this.data.job?.target ?? '', [Validators.required]],
    arguments: [this.initialArguments(), [jsonObjectValidator]],
    active: [this.data.job?.active ?? true]
  });

  private readonly type = toSignal(
    this.form.controls.type.valueChanges.pipe(startWith(this.form.controls.type.value)),
    { initialValue: this.form.controls.type.value }
  );

  /** Commands or job classes of the allow list, for the chosen type. */
  readonly targets = computed(() => {
    const allowed = this.type() === 'job' ? this.data.allowList.jobs : this.data.allowList.commands;
    const current = this.data.job?.type === this.type() ? this.data.job.target : null;
    // A job saved before its target left the allow list still shows it.
    return current && !allowed.includes(current) ? [current, ...allowed] : allowed;
  });

  ngOnInit(): void {
    const { schedule, timezone } = this.form.controls;

    this.form.valueChanges
      .pipe(
        startWith(null),
        debounceTime(300),
        map(() => `${schedule.value.trim()}|${timezone.value.trim()}`),
        distinctUntilChanged(),
        takeUntilDestroyed(this.destroyRef)
      )
      .subscribe(() => void this.preview());
  }

  async preview(): Promise<void> {
    const schedule = this.form.controls.schedule.value.trim();
    this.nextRuns.set([]);
    this.previewError.set(null);

    if (schedule === '' || !looksLikeCronExpression(schedule)) {
      return;
    }

    this.previewing.set(true);
    const { data, error } = await this.cron.preview(schedule, this.form.controls.timezone.value.trim() || null);
    this.previewing.set(false);

    // The answer of an expression the user already replaced is dropped.
    if (schedule !== this.form.controls.schedule.value.trim()) {
      return;
    }
    if (error) {
      this.previewError.set(error.details?.['schedule']?.[0] ?? error.details?.['timezone']?.[0] ?? error.message);
      return;
    }
    this.nextRuns.set(data?.next_runs ?? []);
    this.previewTimezone.set(data?.timezone ?? null);
  }

  async save(): Promise<void> {
    if (this.form.invalid || this.saving()) {
      this.form.markAllAsTouched();
      return;
    }
    const value = this.form.getRawValue();
    const input: CronJobInput = {
      name: value.name.trim(),
      description: value.description.trim() || null,
      schedule: value.schedule.trim(),
      timezone: value.timezone.trim() || null,
      type: value.type,
      target: value.target,
      arguments: parseArguments(value.arguments) ?? null,
      active: value.active
    };

    this.saving.set(true);
    this.fieldErrors.set({});
    this.formError.set(null);

    const job = this.data.job;
    const { data, error } = job ? await this.cron.update(job.id, input) : await this.cron.create(input);
    this.saving.set(false);

    if (error) {
      this.fieldErrors.set(error.details ?? {});
      this.formError.set(error.details ? null : error.message);
      return;
    }
    if (data) {
      this.dialogRef.close(data);
    }
  }

  /** A next run in the timezone the API evaluated the expression in. */
  protected formatRun(iso: string): string {
    return formatInTimezone(iso, this.previewTimezone(), this.translate.currentLang);
  }

  protected onTypeChange(): void {
    this.form.controls.target.setValue('');
  }

  protected errorOf(key: string): string | null {
    const errors = this.fieldErrors();
    const first = Object.keys(errors).find((name) => name === key || name.startsWith(`${key}.`));
    return first ? (errors[first]?.[0] ?? null) : null;
  }

  private initialArguments(): string {
    const args = this.data.job?.arguments;
    const empty = !args || (Array.isArray(args) ? args.length === 0 : Object.keys(args).length === 0);
    return empty ? '' : JSON.stringify(args, null, 2);
  }
}
