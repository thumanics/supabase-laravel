import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import {
  FormBuilder,
  ReactiveFormsModule,
  ValidatorFn,
  Validators
} from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import {
  MAT_DIALOG_DATA,
  MatDialogModule,
  MatDialogRef
} from '@angular/material/dialog';
import { MatDividerModule } from '@angular/material/divider';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { TranslateModule } from '@ngx-translate/core';
import { Bucket, BucketOptions } from 'src/app/core/storage-client';
import { StorageExplorerService } from '../storage-explorer.service';

export interface BucketDialogData {
  /** Existing bucket (edit) or undefined (create). */
  bucket?: Bucket;
}

/** Same rule as `BucketRequest` of packages/storage. */
const BUCKET_ID = /^[a-z0-9][a-z0-9._-]{0,62}$/;
const RESERVED_IDS = [
  'public',
  'sign',
  'authenticated',
  'info',
  'list',
  'move',
  'copy',
  'upload',
  'render'
];

const notReserved: ValidatorFn = (control) =>
  RESERVED_IDS.includes(String(control.value ?? '')) ? { reserved: true } : null;

/**
 * Create / edit a bucket: id (create only), public, member uploads, size
 * limit and allowed MIME types, as the "New bucket" sheet of the Supabase
 * Studio (https://supabase.com/docs/guides/storage/buckets/fundamentals).
 */
@Component({
  selector: 'vex-bucket-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ReactiveFormsModule,
    MatButtonModule,
    MatDialogModule,
    MatDividerModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatProgressSpinnerModule,
    MatSlideToggleModule,
    TranslateModule
  ],
  template: `
    <div class="flex items-center" mat-dialog-title>
      <mat-icon class="mr-3 text-primary-600" svgIcon="mat:folder"></mat-icon>
      <h2 class="headline m-0 flex-auto">
        {{
          (isEdit ? "studio_storage.buckets.edit_title" : "studio_storage.buckets.create_title")
            | translate
        }}
      </h2>
      <button mat-icon-button type="button" class="text-secondary" (click)="cancel()">
        <mat-icon svgIcon="mat:close"></mat-icon>
      </button>
    </div>

    <mat-divider class="text-border"></mat-divider>

    <form [formGroup]="form" (ngSubmit)="save()">
      <mat-dialog-content class="flex flex-col gap-2 pt-4">
        <mat-form-field appearance="outline" subscriptSizing="dynamic" class="mb-3">
          <mat-label>{{ "studio_storage.buckets.fields.id" | translate }}</mat-label>
          <input matInput formControlName="id" autocomplete="off" />
          <mat-hint>{{ "studio_storage.buckets.fields.id_hint" | translate }}</mat-hint>
          @if (form.controls.id.hasError("pattern") || form.controls.id.hasError("reserved")) {
            <mat-error>{{ "studio_storage.buckets.fields.id_invalid" | translate }}</mat-error>
          }
        </mat-form-field>

        <mat-slide-toggle formControlName="public" class="mb-2">
          {{ "studio_storage.buckets.fields.public" | translate }}
        </mat-slide-toggle>
        <p class="text-secondary m-0 mb-3 text-xs">
          {{ "studio_storage.buckets.fields.public_hint" | translate }}
        </p>

        <mat-slide-toggle formControlName="allowMemberUploads" class="mb-2">
          {{ "studio_storage.buckets.fields.member_uploads" | translate }}
        </mat-slide-toggle>
        <p class="text-secondary m-0 mb-3 text-xs">
          {{ "studio_storage.buckets.fields.member_uploads_hint" | translate }}
        </p>

        <mat-form-field appearance="outline" subscriptSizing="dynamic" class="mb-3">
          <mat-label>{{ "studio_storage.buckets.fields.file_size_limit" | translate }}</mat-label>
          <input matInput formControlName="fileSizeLimit" autocomplete="off" placeholder="5MB" />
          <mat-hint>{{ "studio_storage.buckets.fields.file_size_limit_hint" | translate }}</mat-hint>
        </mat-form-field>

        <mat-form-field appearance="outline" subscriptSizing="dynamic" class="mb-3">
          <mat-label>{{ "studio_storage.buckets.fields.allowed_mime_types" | translate }}</mat-label>
          <input matInput formControlName="allowedMimeTypes" autocomplete="off" placeholder="image/*, application/pdf" />
          <mat-hint>{{ "studio_storage.buckets.fields.allowed_mime_types_hint" | translate }}</mat-hint>
        </mat-form-field>

        @if (error()) {
          <p class="m-0 rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">
            {{ error() }}
          </p>
        }
      </mat-dialog-content>

      <mat-dialog-actions align="end">
        <button mat-button type="button" (click)="cancel()">
          {{ "global.cancel" | translate }}
        </button>
        <button
          mat-flat-button
          color="primary"
          type="submit"
          [disabled]="form.invalid || saving()">
          @if (saving()) {
            <mat-spinner diameter="18" class="mr-2 inline-block"></mat-spinner>
          }
          {{ "global.save" | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class BucketDialogComponent {
  private readonly data = inject<BucketDialogData>(MAT_DIALOG_DATA);
  private readonly dialogRef =
    inject<MatDialogRef<BucketDialogComponent, boolean>>(MatDialogRef);
  private readonly fb = inject(FormBuilder);
  private readonly explorer = inject(StorageExplorerService);

  readonly isEdit = !!this.data.bucket;
  readonly saving = signal(false);
  readonly error = signal('');

  readonly form = this.fb.nonNullable.group({
    id: [
      { value: this.data.bucket?.id ?? '', disabled: this.isEdit },
      [Validators.required, Validators.pattern(BUCKET_ID), notReserved]
    ],
    public: [this.data.bucket?.public ?? false],
    allowMemberUploads: [this.data.bucket?.allow_member_uploads ?? false],
    fileSizeLimit: [
      this.data.bucket?.file_size_limit === null ||
      this.data.bucket?.file_size_limit === undefined
        ? ''
        : String(this.data.bucket.file_size_limit)
    ],
    allowedMimeTypes: [(this.data.bucket?.allowed_mime_types ?? []).join(', ')]
  });

  async save(): Promise<void> {
    if (this.form.invalid || this.saving()) {
      return;
    }

    this.saving.set(true);
    this.error.set('');

    const value = this.form.getRawValue();
    const options: BucketOptions = {
      public: value.public,
      allowMemberUploads: value.allowMemberUploads,
      fileSizeLimit: this.parseSizeLimit(value.fileSizeLimit),
      allowedMimeTypes: this.parseMimeTypes(value.allowedMimeTypes)
    };

    const { error } = this.isEdit
      ? await this.explorer.updateBucket(value.id, options)
      : await this.explorer.createBucket(value.id, options);

    this.saving.set(false);

    if (error) {
      this.error.set(this.explorer.describeError(error));
      return;
    }

    this.dialogRef.close(true);
  }

  cancel(): void {
    this.dialogRef.close(false);
  }

  /** `"5MB"` stays a string (the API parses it), digits become a number, empty removes the limit. */
  private parseSizeLimit(raw: string): number | string | null {
    const trimmed = raw.trim();

    if (trimmed === '') {
      return null;
    }

    return /^\d+$/.test(trimmed) ? Number(trimmed) : trimmed;
  }

  private parseMimeTypes(raw: string): string[] | null {
    const types = raw
      .split(/[,\s]+/)
      .map((type) => type.trim())
      .filter((type) => type !== '');

    return types.length === 0 ? null : types;
  }
}
