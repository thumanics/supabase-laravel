import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { AbstractControl, FormBuilder, ReactiveFormsModule, ValidatorFn, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import {
  AlertChannel,
  AlertChannelChanges,
  AlertChannelInput,
  AlertChannelSettings,
  AlertChannelType,
  AlertsService,
  CHANNEL_TYPES,
  WEBHOOK_PRESETS,
  WebhookPreset
} from './alerts.service';

export interface AlertChannelDialogData {
  /** The channel to change; null to add one. */
  channel: AlertChannel | null;
}

const filled = [Validators.required, Validators.pattern(/\S/)];
const URL_PATTERN = /^https?:\/\/\S+$/i;
const PHONE_PATTERN = /^\+[1-9][0-9]{6,14}$/;

/** One value per line (or comma): the list a textarea holds. */
export function splitList(text: string): string[] {
  return [...new Set(text.split(/[\s,;]+/).map((item) => item.trim()).filter((item) => item !== ''))];
}

/**
 * One notification channel. The webhook address and its header value are
 * secrets: only ever written, the API never returns them (a stored one shows
 * as "configured" and an empty field keeps it). The dialog saves by itself.
 */
@Component({
  selector: 'vex-alert-channel-dialog',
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
  templateUrl: './alert-channel-dialog.component.html'
})
export class AlertChannelDialogComponent {
  private readonly api = inject(AlertsService);
  private readonly dialogRef = inject<MatDialogRef<AlertChannelDialogComponent, AlertChannel>>(MatDialogRef);
  private readonly fb = inject(FormBuilder);
  protected readonly channel = inject<AlertChannelDialogData>(MAT_DIALOG_DATA).channel;

  protected readonly editing = this.channel !== null;
  protected readonly types = CHANNEL_TYPES;
  protected readonly presets = WEBHOOK_PRESETS;

  readonly saving = signal(false);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  readonly formError = signal<string | null>(null);
  readonly type = signal<AlertChannelType>(this.channel?.type ?? 'email');

  readonly form = this.fb.nonNullable.group({
    name: [this.channel?.name ?? '', [...filled, Validators.maxLength(80)]],
    type: [this.channel?.type ?? ('email' as AlertChannelType)],
    enabled: [this.channel?.enabled ?? true],
    recipients: [(this.channel?.settings.recipients ?? []).join('\n')],
    phones: [(this.channel?.settings.phones ?? []).join('\n')],
    preset: [this.channel?.settings.preset ?? ('generic' as WebhookPreset)],
    header_name: [this.channel?.settings.header_name ?? ''],
    url: [''],
    header_value: ['']
  });

  constructor() {
    if (this.editing) {
      this.form.controls.type.disable();
    }
    this.refresh();
  }

  /** The type changed: the fields shown and needed change with it. */
  refresh(): void {
    const type = this.form.controls.type.value;
    this.type.set(type);
    const c = this.form.controls;
    const stored = (name: string): boolean => this.channel?.secrets_configured.includes(name) ?? false;
    const need = (control: AbstractControl, rules: ValidatorFn[]): void => {
      control.setValidators(rules);
      control.updateValueAndValidity({ emitEvent: false });
    };
    const list = (pattern: RegExp): ValidatorFn => (control) =>
      splitList(String(control.value ?? '')).length > 0 && splitList(String(control.value ?? '')).every((item) => pattern.test(item))
        ? null
        : { list: true };

    need(c.recipients, type === 'email' ? [list(/^[^\s@]+@[^\s@]+\.[^\s@]+$/)] : []);
    need(c.phones, type === 'sms' ? [list(PHONE_PATTERN)] : []);
    need(c.url, type === 'webhook' ? (stored('url') ? [Validators.pattern(/^$|^https?:\/\/\S+$/i)] : [...filled, Validators.pattern(URL_PATTERN)]) : []);
    need(c.header_name, type === 'webhook' ? [Validators.pattern(/^$|^[A-Za-z0-9-]+$/), Validators.maxLength(100)] : []);
  }

  protected configured(name: string): boolean {
    return this.channel?.secrets_configured.includes(name) ?? false;
  }

  async save(): Promise<void> {
    if (this.form.invalid || this.saving()) {
      this.form.markAllAsTouched();
      return;
    }

    this.saving.set(true);
    this.fieldErrors.set({});
    this.formError.set(null);
    const { data, error } = this.channel
      ? await this.api.updateChannel(this.channel.id, this.changes(this.channel))
      : await this.api.createChannel(this.input());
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
      // What was typed leaves the page with the form.
      this.form.controls.url.reset('');
      this.form.controls.header_value.reset('');
      this.dialogRef.close(data);
    }
  }

  /** First message of the API for a field (`settings.phones`, `secrets.url`, `name`...). */
  protected errorOf(key: string): string | null {
    const errors = this.fieldErrors();
    const found = (name: string): string | null => errors[name]?.[0] ?? errors[`${name}.0`]?.[0] ?? null;
    return found(key) ?? found(`settings.${key}`) ?? found(`secrets.${key}`) ?? null;
  }

  private settings(type: AlertChannelType): AlertChannelSettings {
    const v = this.form.getRawValue();
    switch (type) {
      case 'email':
        return { recipients: splitList(v.recipients) };
      case 'sms':
        return { phones: splitList(v.phones) };
      case 'webhook':
        return { preset: v.preset, header_name: v.header_name.trim() };
      default:
        return {};
    }
  }

  private secrets(type: AlertChannelType): Record<string, string> {
    const v = this.form.getRawValue();
    if (type !== 'webhook') {
      return {};
    }
    return Object.fromEntries(
      Object.entries({ url: v.url.trim(), header_value: v.header_value }).filter(([, value]) => value !== '')
    );
  }

  private input(): AlertChannelInput {
    const v = this.form.getRawValue();
    return { name: v.name.trim(), type: v.type, enabled: v.enabled, settings: this.settings(v.type), secrets: this.secrets(v.type) };
  }

  /** The same for a stored channel: the type stays, an empty secret keeps the stored one. */
  private changes(channel: AlertChannel): AlertChannelChanges {
    const input = this.input();
    const changes: AlertChannelChanges = { name: input.name, enabled: input.enabled, settings: input.settings, secrets: input.secrets };
    if (channel.type === 'webhook' && this.form.controls.header_name.value.trim() === '' && this.configured('header_value')) {
      changes.clear_secrets = ['header_value'];
    }
    return changes;
  }
}
