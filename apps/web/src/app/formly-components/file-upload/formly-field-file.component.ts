import { ChangeDetectionStrategy, Component, OnInit, ViewChild } from '@angular/core';
import { NgIf } from '@angular/common';
import { MatSnackBar, MatSnackBarModule } from '@angular/material/snack-bar';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';
import { TranslateService } from '@ngx-translate/core';
import { FilePondComponent, FilePondModule } from 'ngx-filepond';
import * as FilePond from 'filepond';
import { FilePondFile, FilePondOptions } from 'filepond';
import FilePondPluginFileValidateType from 'filepond-plugin-file-validate-type';
import FilePondPluginImageExifOrientation from 'filepond-plugin-image-exif-orientation';
import FilePondPluginImagePreview from 'filepond-plugin-image-preview';
import {
  FilepondOptionsConfig,
  SAFE_FILE_TYPES,
  SAFE_IMAGE_TYPES
} from 'src/app/interfaces/FilepondOptionsConfig';

FilePond.registerPlugin(
  FilePondPluginFileValidateType,
  FilePondPluginImagePreview,
  FilePondPluginImageExifOrientation
);

/**
 * Generic Formly file field (`type: 'file'`), backed by FilePond.
 *
 * FilePond is only used as a picker: the native `File` objects are stored in
 * the form control and sent with the entity as multipart (see
 * `FormDataBuilderService`).
 *
 * Supported props:
 * - `multiple`     – allow several files; the value is then `File[]`,
 *                    otherwise `File | null`.
 * - `image`        – restrict to safe image MIME types (SVG excluded).
 * - `accept`       – accepted MIME types (string[]); `acceptedFileTypes`
 *                    is read as an alias. Defaults to images + documents.
 * - `maxFileSize`  – maximum total size in bytes (not enforced when unset;
 *                    the API validates sizes anyway).
 * - `labelIdle`    – drop-zone text (defaults to `global.filepond.label_idle`).
 * - `maxWidth`     – CSS max-width of the field.
 * - `onChange`     – callback called with the new value.
 */
@Component({
  selector: 'vex-formly-field-file',
  standalone: true,
  imports: [NgIf, FilePondModule, MatSnackBarModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="w-full" [style.max-width]="props['maxWidth'] || '100%'">
      <span *ngIf="props.label" class="block mb-2 text-sm font-medium">
        {{ props.label }}<span *ngIf="props.required"> *</span>
      </span>
      <file-pond
        #pond
        [options]="pondOptions"
        (onaddfile)="onAddFile($event)"
        (onremovefile)="onRemoveFile($event)">
      </file-pond>
    </div>
  `
})
export class FormlyFieldFileComponent
  extends FieldType<FieldTypeConfig>
  implements OnInit
{
  @ViewChild('pond') pondComponent?: FilePondComponent;

  pondOptions: FilePondOptions = FilepondOptionsConfig;
  private files: File[] = [];

  constructor(
    private readonly translate: TranslateService,
    private readonly snackbar: MatSnackBar
  ) {
    super();
  }

  ngOnInit(): void {
    const accept: string[] | undefined =
      this.props['accept'] ?? this.props['acceptedFileTypes'];
    const acceptedFileTypes = this.props['image']
      ? SAFE_IMAGE_TYPES
      : Array.isArray(accept) && accept.length
        ? accept
        : [...SAFE_IMAGE_TYPES, ...SAFE_FILE_TYPES];

    this.pondOptions = {
      ...FilepondOptionsConfig,
      name: this.key ? String(this.key) : 'file',
      allowMultiple: !!this.props['multiple'],
      allowReorder: !!this.props['multiple'],
      acceptedFileTypes,
      imagePreviewHeight: 170,
      labelIdle:
        this.props['labelIdle'] ||
        this.translate.instant('global.filepond.label_idle'),
      labelFileTypeNotAllowed: this.translate.instant(
        'file_upload.validation.file_type'
      )
    };
  }

  onAddFile(event: { error: unknown; file: FilePondFile }): void {
    if (event.error) {
      return;
    }
    const pondFile = event.file;
    const file = pondFile.file as File;

    if (this.isDuplicate(file)) {
      this.removeFromPond(pondFile);
      this.notify('file_upload.validation.duplicate', { filename: file.name });
      return;
    }

    const maxFileSize: number | undefined = this.props['maxFileSize'];
    const base = this.props['multiple'] ? this.totalSize() : 0;
    if (maxFileSize && base + file.size > maxFileSize) {
      this.removeFromPond(pondFile);
      this.notify('file_upload.validation.size_limit', {
        filename: file.name,
        size: (maxFileSize / 1024 / 1024).toFixed(2)
      });
      return;
    }

    this.files = this.props['multiple'] ? [...this.files, file] : [file];
    this.updateValue();
  }

  onRemoveFile(event: { file: FilePondFile }): void {
    const removed = event.file.file as File;
    const before = this.files.length;
    this.files = this.files.filter((f) => f !== removed);
    if (this.files.length !== before) {
      this.updateValue();
    }
  }

  private updateValue(): void {
    const value = this.props['multiple'] ? [...this.files] : this.files[0] ?? null;
    this.formControl.setValue(value);
    this.formControl.markAsDirty();
    const onChange = this.props['onChange'];
    if (typeof onChange === 'function') {
      onChange(value);
    }
  }

  private isDuplicate(file: File): boolean {
    return (
      !!this.props['multiple'] &&
      this.files.some((f) => f.name === file.name && f.size === file.size)
    );
  }

  private totalSize(): number {
    return this.files.reduce((total, f) => total + f.size, 0);
  }

  private removeFromPond(pondFile: FilePondFile): void {
    this.pondComponent?.['pond']?.removeFile(pondFile.id);
  }

  private notify(key: string, params: Record<string, unknown>): void {
    this.snackbar.open(
      this.translate.instant(key, params),
      this.translate.instant('global.close'),
      { duration: 5000 }
    );
  }
}
