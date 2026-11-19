import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { ReauthService } from 'src/app/auth/sign-in/reauth.service';
import { MaintenanceService } from 'src/app/core/maintenance/maintenance.service';
import { OpsError } from '../../studio/ops/ops-http';
import { FeaturesService, MaintenanceSettings, MaintenanceUpdate } from '../../studio/features/features.service';

/** An ISO instant as the value of an `<input type="datetime-local">` (local time, minutes). */
export function toLocalInput(iso: string | null): string {
  if (iso === null) {
    return '';
  }
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) {
    return '';
  }
  const pad = (value: number): string => String(value).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** The value of an `<input type="datetime-local">` as an ISO instant (null when empty or not a date). */
export function fromLocalInput(value: string | null | undefined): string | null {
  if (!value) {
    return null;
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

/**
 * Settings › Maintenance (administrators, `/index/settings/maintenance`): the switch of the
 * maintenance mode, its message (one text, or one per language), the planned
 * end and, optionally, an announced start (a banner for everybody before it,
 * and the maintenance turns on by itself at that time). The API refuses every
 * request of a non-administrator while it is on; administrators keep working.
 */
@Component({
  selector: 'vex-maintenance-card',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatFormFieldModule, MatInputModule, MatProgressBarModule, MatSlideToggleModule, ReactiveFormsModule, TranslateModule],
  templateUrl: './maintenance-card.component.html'
})
export class MaintenanceCardComponent implements OnInit {
  private readonly api = inject(FeaturesService);
  private readonly reauth = inject(ReauthService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly maintenance = inject(MaintenanceService);
  private readonly fb = inject(FormBuilder);

  readonly form = this.fb.group({
    enabled: [false],
    message: [''],
    fr: [''],
    en: [''],
    pt: [''],
    until: [''],
    scheduled_at: ['']
  });

  readonly loading = signal(true);
  readonly saving = signal(false);
  readonly loadError = signal<OpsError | null>(null);
  readonly saveError = signal<OpsError | null>(null);
  /** What the API says is in force (not the unsaved form). */
  readonly state = signal<MaintenanceSettings | null>(null);

  ngOnInit(): void {
    void this.load();
  }

  async load(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.api.loadMaintenance();
    this.loading.set(false);
    this.loadError.set(error);
    if (data) {
      this.adopt(data);
    }
  }

  async save(): Promise<void> {
    if (this.saving()) {
      return;
    }
    this.saving.set(true);
    this.saveError.set(null);
    const update = this.update();
    const { data, error } = await this.reauth.run(() => this.api.saveMaintenance(update));
    this.saving.set(false);

    if (error || !data) {
      this.saveError.set(error);
      this.snackbar.open(
        error?.code === 'reauthentication_required'
          ? this.translate.instant('studio_features.errors.reauthentication_required')
          : `${this.translate.instant('studio_ops.common.error')} ${firstDetail(error) ?? error?.message ?? ''}`.trim(),
        undefined,
        { duration: 6000 }
      );
      return;
    }

    this.adopt(data);
    // The banner and the screens of this browser follow at once.
    void this.maintenance.refresh();
    this.snackbar.open(this.translate.instant(data.active ? 'studio_features.maintenance.saved_on' : data.pending ? 'studio_features.maintenance.saved_planned' : 'studio_features.maintenance.saved_off'), undefined, { duration: 4000 });
  }

  /** The whole state, as the API takes it. */
  update(): MaintenanceUpdate {
    const value = this.form.getRawValue();
    const text = (input: string | null): string | null => (input && input.trim() !== '' ? input.trim() : null);

    return {
      enabled: !!value.enabled,
      message: text(value.message),
      messages: { fr: text(value.fr), en: text(value.en), pt: text(value.pt) },
      until: fromLocalInput(value.until),
      scheduled_at: fromLocalInput(value.scheduled_at)
    };
  }

  private adopt(state: MaintenanceSettings): void {
    this.state.set(state);
    this.form.reset({
      enabled: state.enabled,
      message: state.message ?? '',
      fr: state.messages.fr ?? '',
      en: state.messages.en ?? '',
      pt: state.messages.pt ?? '',
      until: toLocalInput(state.until),
      scheduled_at: toLocalInput(state.scheduled_at)
    });
  }
}

function firstDetail(error: OpsError | null): string | null {
  const details = error?.details;
  if (!details) {
    return null;
  }
  const first = Object.values(details)[0];
  return first?.[0] ?? null;
}
