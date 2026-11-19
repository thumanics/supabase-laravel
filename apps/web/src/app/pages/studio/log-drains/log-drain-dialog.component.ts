import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { AbstractControl, FormBuilder, ReactiveFormsModule, ValidatorFn, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import {
  LOG_DRAIN_SOURCES,
  LOG_DRAIN_TYPES,
  LOG_LEVELS,
  LogDrain,
  LogDrainChanges,
  LogDrainInput,
  LogDrainSettings,
  LogDrainSource,
  LogDrainType,
  LogDrainsService,
  LokiAuth,
  LogLevel,
  SECRET_NAMES,
  SENTRY_LEVELS
} from './log-drains.service';

export interface LogDrainDialogData {
  /** The drain to change; null to add one. */
  drain: LogDrain | null;
}

/** A field with something else than spaces in it. */
const filled = [Validators.required, Validators.pattern(/\S/)];
const URL_PATTERN = /^https?:\/\/\S+$/i;
const HEADER_PATTERN = /^[A-Za-z0-9-]+$/;
const BUCKET_PATTERN = /^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/;

/**
 * One log drain: a new one, or one to change. The secrets (header value,
 * password, token, DSN, access keys) are only ever written: the API never
 * returns them, a stored one shows as "configured" and an empty field keeps
 * it. The dialog saves by itself and closes with the drain as the API
 * stored it; what the API refuses is shown under the field it names.
 */
@Component({
  selector: 'vex-log-drain-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ReactiveFormsModule,
    MatButtonModule,
    MatCheckboxModule,
    MatDialogModule,
    MatFormFieldModule,
    MatInputModule,
    MatSelectModule,
    MatSlideToggleModule,
    TranslateModule
  ],
  templateUrl: './log-drain-dialog.component.html'
})
export class LogDrainDialogComponent {
  private readonly api = inject(LogDrainsService);
  private readonly dialogRef = inject<MatDialogRef<LogDrainDialogComponent, LogDrain>>(MatDialogRef);
  private readonly fb = inject(FormBuilder);
  protected readonly drain = inject<LogDrainDialogData>(MAT_DIALOG_DATA).drain;

  protected readonly editing = this.drain !== null;
  protected readonly types = LOG_DRAIN_TYPES;
  protected readonly allSources = LOG_DRAIN_SOURCES;

  readonly saving = signal(false);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  readonly formError = signal<string | null>(null);
  readonly sources = signal<LogDrainSource[]>(this.drain?.sources ?? ['application']);
  readonly type = signal<LogDrainType>(this.drain?.type ?? 'http');
  readonly auth = signal<LokiAuth>(this.drain?.settings.auth ?? 'none');

  readonly form = this.fb.nonNullable.group({
    name: [this.drain?.name ?? '', [...filled, Validators.maxLength(80)]],
    type: [this.drain?.type ?? ('http' as LogDrainType)],
    enabled: [this.drain?.enabled ?? true],
    min_level: [this.drain?.min_level ?? ('info' as LogLevel)],
    url: [this.drain?.settings.url ?? ''],
    header_name: [this.drain?.settings.header_name ?? ''],
    auth: [this.drain?.settings.auth ?? ('none' as LokiAuth)],
    username: [this.drain?.settings.username ?? ''],
    tenant_id: [this.drain?.settings.tenant_id ?? ''],
    endpoint: [this.drain?.settings.endpoint ?? ''],
    region: [this.drain?.settings.region ?? ''],
    bucket: [this.drain?.settings.bucket ?? ''],
    path_style: [this.drain?.settings.path_style ?? false],
    header_value: [''],
    password: [''],
    token: [''],
    dsn: [''],
    key: [''],
    secret: ['']
  });

  /** Levels the type accepts: Sentry only takes errors. */
  readonly levels = computed<readonly LogLevel[]>(() => (this.type() === 'sentry' ? SENTRY_LEVELS : LOG_LEVELS));
  /** Sources the type accepts. */
  readonly sourceChoices = computed<readonly LogDrainSource[]>(() =>
    this.type() === 'sentry' ? ['application'] : this.allSources
  );

  constructor() {
    if (this.editing) {
      this.form.controls.type.disable();
    }
    this.refresh();
  }

  /** The type or the authentication changed: the fields shown and needed change with it. */
  refresh(): void {
    const type = this.form.controls.type.value;
    const auth = this.form.controls.auth.value;
    this.type.set(type);
    this.auth.set(auth);

    if (type === 'sentry') {
      this.sources.set(['application']);
      if (!SENTRY_LEVELS.includes(this.form.controls.min_level.value)) {
        this.form.controls.min_level.setValue('error');
      }
    }

    const c = this.form.controls;
    const stored = (name: string): boolean => this.drain?.secrets_configured.includes(name) ?? false;
    const need = (control: AbstractControl, rules: ValidatorFn[]): void => {
      control.setValidators(rules);
      control.updateValueAndValidity({ emitEvent: false });
    };

    need(c.url, type === 'http' || type === 'loki' ? [...filled, Validators.pattern(URL_PATTERN), Validators.maxLength(2048)] : []);
    need(c.header_name, type === 'http' ? [Validators.pattern(HEADER_PATTERN), Validators.maxLength(100)] : []);
    need(c.username, type === 'loki' && auth === 'basic' ? filled : []);
    need(c.region, type === 's3' ? [...filled, Validators.pattern(/^[A-Za-z0-9_-]+$/)] : []);
    need(c.bucket, type === 's3' ? [...filled, Validators.pattern(BUCKET_PATTERN)] : []);
    need(c.endpoint, type === 's3' ? [Validators.pattern(/^$|^https?:\/\/\S+$/i), Validators.maxLength(2048)] : []);
    need(c.dsn, type === 'sentry' && !stored('dsn') ? filled : []);
    need(c.key, type === 's3' && !stored('key') ? filled : []);
    need(c.secret, type === 's3' && !stored('secret') ? filled : []);
    need(c.password, type === 'loki' && auth === 'basic' && !stored('password') ? filled : []);
    need(c.token, type === 'loki' && auth === 'bearer' && !stored('token') ? filled : []);
  }

  toggleSource(source: LogDrainSource, checked: boolean): void {
    this.sources.update((list) => (checked ? [...new Set([...list, source])] : list.filter((item) => item !== source)));
  }

  /** The secret is stored: the field says so and may stay empty. */
  protected configured(name: string): boolean {
    return this.drain?.secrets_configured.includes(name) ?? false;
  }

  async save(): Promise<void> {
    if (this.form.invalid || this.sources().length === 0 || this.saving()) {
      this.form.markAllAsTouched();
      return;
    }

    this.saving.set(true);
    this.fieldErrors.set({});
    this.formError.set(null);
    const { data, error } = this.drain
      ? await this.api.update(this.drain.id, this.changes(this.drain))
      : await this.api.create(this.input());
    this.saving.set(false);

    if (error) {
      this.fieldErrors.set(error.details ?? {});
      this.formError.set(
        error.code === 'reauthentication_required'
          ? 'studio_log_drains.errors.reauthentication_required'
          : error.details
            ? 'studio_log_drains.errors.invalid'
            : error.message
      );
      return;
    }
    if (data) {
      // What was typed leaves the page with the form.
      for (const name of ['header_value', 'password', 'token', 'dsn', 'key', 'secret'] as const) {
        this.form.controls[name].reset('');
      }
      this.dialogRef.close(data);
    }
  }

  /** First message of the API for a field (`settings.url`, `secrets.dsn`, `name`...). */
  protected errorOf(key: string): string | null {
    const errors = this.fieldErrors();
    return errors[key]?.[0] ?? errors[`settings.${key}`]?.[0] ?? errors[`secrets.${key}`]?.[0] ?? null;
  }

  private settings(type: LogDrainType): LogDrainSettings {
    const v = this.form.getRawValue();
    switch (type) {
      case 'http':
        return { url: v.url.trim(), header_name: v.header_name.trim() };
      case 'loki':
        return { url: v.url.trim(), auth: v.auth, username: v.auth === 'basic' ? v.username.trim() : '', tenant_id: v.tenant_id.trim() };
      case 's3':
        return { endpoint: v.endpoint.trim(), region: v.region.trim(), bucket: v.bucket.trim(), path_style: v.path_style };
      default:
        return {};
    }
  }

  /** The secrets typed for the type (and the chosen authentication), as typed. */
  private secrets(type: LogDrainType): Record<string, string> {
    const v = this.form.getRawValue();
    const typed: Record<string, string> = {
      header_value: v.header_value,
      password: v.auth === 'basic' ? v.password : '',
      token: v.auth === 'bearer' ? v.token : '',
      dsn: v.dsn.trim(),
      key: v.key.trim(),
      secret: v.secret
    };
    return Object.fromEntries(SECRET_NAMES[type].map((name) => [name, typed[name]]).filter(([, value]) => value !== ''));
  }

  private input(): LogDrainInput {
    const v = this.form.getRawValue();
    return {
      name: v.name.trim(),
      type: v.type,
      enabled: v.enabled,
      sources: this.sources(),
      min_level: v.min_level,
      settings: this.settings(v.type),
      secrets: this.secrets(v.type)
    };
  }

  /** The same for a stored drain: the type stays, an empty secret keeps the stored one. */
  private changes(drain: LogDrain): LogDrainChanges {
    const input = this.input();
    const changes: LogDrainChanges = {
      name: input.name,
      enabled: input.enabled,
      sources: input.sources,
      min_level: input.min_level,
      settings: input.settings,
      secrets: input.secrets
    };
    // An HTTP header that is no longer sent has no use for its value.
    if (drain.type === 'http' && this.form.controls.header_name.value.trim() === '' && this.configured('header_value')) {
      changes.clear_secrets = ['header_value'];
    }
    return changes;
  }
}
