import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { AbstractControl, FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import { DatabaseStatusService, RemoteInput, RemoteSettings, S3UriStyle } from './database-status.service';

export interface DatabaseRemoteDialogData {
  remote: RemoteSettings;
}

/** A host name, optionally `:port`: no scheme, no path (the API checks the rest). */
export const S3_ENDPOINT_PATTERN = /^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:\d{1,5})?$/;
export const S3_BUCKET_PATTERN = /^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/;
export const S3_PATH_PATTERN = /^\/[A-Za-z0-9._/-]*$/;

/**
 * The S3-compatible repository of the backups. The secret key is only ever
 * written: left empty, the stored one is kept. Switched on, every field is
 * needed. The dialog saves by itself and closes with the stored settings;
 * what the API refuses is shown under the field it names.
 */
@Component({
  selector: 'vex-database-remote-dialog',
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
  templateUrl: './database-remote-dialog.component.html'
})
export class DatabaseRemoteDialogComponent {
  private readonly api = inject(DatabaseStatusService);
  private readonly dialogRef = inject<MatDialogRef<DatabaseRemoteDialogComponent, RemoteSettings>>(MatDialogRef);
  private readonly fb = inject(FormBuilder);
  private readonly remote = inject<DatabaseRemoteDialogData>(MAT_DIALOG_DATA).remote;

  /** A secret is stored: an empty field keeps it. */
  protected readonly hasSecret = this.remote.has_secret;

  readonly saving = signal(false);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  readonly formError = signal<string | null>(null);

  readonly form = this.fb.nonNullable.group({
    enabled: [this.remote.enabled],
    s3_endpoint: [this.remote.s3_endpoint ?? '', [Validators.maxLength(260), Validators.pattern(S3_ENDPOINT_PATTERN)]],
    s3_region: [this.remote.s3_region ?? '', [Validators.maxLength(63)]],
    s3_bucket: [this.remote.s3_bucket ?? '', [Validators.pattern(S3_BUCKET_PATTERN)]],
    s3_path: [this.remote.s3_path || '/pgbackrest', [Validators.required, Validators.pattern(S3_PATH_PATTERN)]],
    s3_uri_style: [this.remote.s3_uri_style as S3UriStyle],
    s3_key_id: [this.remote.s3_key_id ?? '', [Validators.maxLength(255)]],
    s3_secret: ['', [Validators.maxLength(1024)]],
    verify_tls: [this.remote.verify_tls],
    retention_full: [this.remote.retention_full, [Validators.required, Validators.min(1), Validators.max(30)]]
  });

  private readonly values = toSignal(this.form.valueChanges, { initialValue: this.form.getRawValue() });

  /** The secret must be typed: the repository is switched on and none is stored. */
  readonly secretRequired = computed(() => {
    this.values();
    return this.form.controls.enabled.value && !this.hasSecret;
  });

  async save(): Promise<void> {
    const input = this.input();
    if (input === null || this.saving()) {
      this.form.markAllAsTouched();
      return;
    }

    this.saving.set(true);
    this.fieldErrors.set({});
    this.formError.set(null);
    const { data, error } = await this.api.saveRemote(input);
    this.saving.set(false);

    if (error) {
      this.fieldErrors.set(error.details ?? {});
      this.formError.set(
        error.code === 'reauthentication_required'
          ? 'studio_database.errors.reauthentication_required'
          : error.details
            ? 'studio_database.errors.invalid'
            : error.message
      );
      return;
    }
    if (data) {
      // The secret typed leaves the page with the form.
      this.form.controls.s3_secret.reset('');
      this.dialogRef.close(data);
    }
  }

  /** First message of the API for a field. */
  protected errorOf(key: string): string | null {
    return this.fieldErrors()[key]?.[0] ?? null;
  }

  /** The body of the request, or null when a field is missing or malformed. */
  private input(): RemoteInput | null {
    const controls = this.form.controls;
    const value = this.form.getRawValue();

    // A "required" set by an earlier attempt goes away with the reason for it.
    for (const control of [controls.s3_endpoint, controls.s3_region, controls.s3_bucket, controls.s3_key_id, controls.s3_secret]) {
      control.updateValueAndValidity();
    }

    const required: AbstractControl[] = [];
    if (value.enabled) {
      required.push(controls.s3_endpoint, controls.s3_region, controls.s3_bucket, controls.s3_key_id);
      if (!this.hasSecret) {
        required.push(controls.s3_secret);
      }
    }

    let complete = true;
    for (const control of required) {
      if (String(control.value ?? '').trim() === '') {
        control.setErrors({ required: true });
        complete = false;
      }
    }
    if (!complete || this.form.invalid) {
      return null;
    }

    const text = (raw: string): string | null => raw.trim() || null;
    const input: RemoteInput = {
      enabled: value.enabled,
      s3_endpoint: text(value.s3_endpoint),
      s3_region: text(value.s3_region),
      s3_bucket: text(value.s3_bucket),
      s3_path: value.s3_path.trim(),
      s3_uri_style: value.s3_uri_style,
      s3_key_id: text(value.s3_key_id),
      verify_tls: value.verify_tls,
      retention_full: Number(value.retention_full)
    };
    if (value.s3_secret !== '') {
      input.s3_secret = value.s3_secret;
    }
    return input;
  }
}
