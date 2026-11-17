import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import { DatabaseStatusService, RemoteChanges, RemoteInput, RemoteStorage, S3UriStyle } from './database-status.service';

export interface DatabaseRemoteDialogData {
  /** The storage to change; null to add one. */
  remote: RemoteStorage | null;
}

/** A host name, optionally `:port`: no scheme, no path (the API checks the rest). */
export const S3_ENDPOINT_PATTERN = /^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:\d{1,5})?$/;
export const S3_BUCKET_PATTERN = /^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/;
export const S3_PATH_PATTERN = /^\/[A-Za-z0-9._/-]*$/;

/** A field with something else than spaces in it. */
const filled = [Validators.required, Validators.pattern(/\S/)];

/**
 * One remote (S3-compatible) storage of the backups: a new one, or one to
 * change. Every field is needed; the secret key is only ever written: left
 * empty on a stored storage, the stored one is kept. The dialog saves by
 * itself and closes with the storage as the API stored it; what the API
 * refuses is shown under the field it names.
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
  private readonly dialogRef = inject<MatDialogRef<DatabaseRemoteDialogComponent, RemoteStorage>>(MatDialogRef);
  private readonly fb = inject(FormBuilder);
  private readonly remote = inject<DatabaseRemoteDialogData>(MAT_DIALOG_DATA).remote;

  /** A stored storage is changed: an empty secret keeps the stored one. */
  protected readonly editing = this.remote !== null;

  readonly saving = signal(false);
  readonly fieldErrors = signal<Record<string, string[]>>({});
  readonly formError = signal<string | null>(null);

  readonly form = this.fb.nonNullable.group({
    name: [this.remote?.name ?? '', [...filled, Validators.maxLength(80)]],
    enabled: [this.remote?.enabled ?? true],
    s3_endpoint: [this.remote?.s3_endpoint ?? '', [...filled, Validators.maxLength(260), Validators.pattern(S3_ENDPOINT_PATTERN)]],
    s3_region: [this.remote?.s3_region ?? '', [...filled, Validators.maxLength(63)]],
    s3_bucket: [this.remote?.s3_bucket ?? '', [...filled, Validators.pattern(S3_BUCKET_PATTERN)]],
    s3_path: [this.remote?.s3_path || '/pgbackrest', [Validators.required, Validators.pattern(S3_PATH_PATTERN)]],
    s3_uri_style: [(this.remote?.s3_uri_style ?? 'host') as S3UriStyle],
    s3_key_id: [this.remote?.s3_key_id ?? '', [...filled, Validators.maxLength(255)]],
    s3_secret: ['', this.remote ? [Validators.maxLength(1024)] : [Validators.required, Validators.maxLength(1024)]],
    verify_tls: [this.remote?.verify_tls ?? true],
    retention_full: [this.remote?.retention_full ?? 2, [Validators.required, Validators.min(1), Validators.max(30)]]
  });

  async save(): Promise<void> {
    if (this.form.invalid || this.saving()) {
      this.form.markAllAsTouched();
      return;
    }

    this.saving.set(true);
    this.fieldErrors.set({});
    this.formError.set(null);
    const { data, error } = this.remote
      ? await this.api.updateRemote(this.remote.id, this.changes())
      : await this.api.createRemote(this.input());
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

  /** The body of a new storage: the text fields trimmed, the secret as typed. */
  private input(): RemoteInput {
    const value = this.form.getRawValue();

    return {
      name: value.name.trim(),
      enabled: value.enabled,
      s3_endpoint: value.s3_endpoint.trim(),
      s3_region: value.s3_region.trim(),
      s3_bucket: value.s3_bucket.trim(),
      s3_path: value.s3_path.trim(),
      s3_uri_style: value.s3_uri_style,
      s3_key_id: value.s3_key_id.trim(),
      s3_secret: value.s3_secret,
      verify_tls: value.verify_tls,
      retention_full: Number(value.retention_full)
    };
  }

  /** The same for a stored storage, without the secret when none was typed. */
  private changes(): RemoteChanges {
    const { s3_secret, ...rest } = this.input();

    return s3_secret === '' ? rest : { ...rest, s3_secret };
  }
}
