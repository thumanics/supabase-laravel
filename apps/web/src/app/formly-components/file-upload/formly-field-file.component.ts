import { ChangeDetectionStrategy, Component, OnInit, ViewChild } from '@angular/core';
import { NgIf } from '@angular/common';
import { MatSnackBar, MatSnackBarModule } from '@angular/material/snack-bar';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';
import { TranslateService } from '@ngx-translate/core';
import { FilePondComponent, FilePondModule } from 'ngx-filepond';
import * as FilePond from 'filepond';
import {
  FileOrigin,
  FilePondFile,
  FilePondInitialFile,
  FilePondOptions,
  LoadServerConfigFunction,
  ProcessServerConfigFunction,
  RevertServerConfigFunction
} from 'filepond';
import FilePondPluginFileValidateType from 'filepond-plugin-file-validate-type';
import FilePondPluginImageExifOrientation from 'filepond-plugin-image-exif-orientation';
import FilePondPluginImagePreview from 'filepond-plugin-image-preview';
import { StorageClient, StorageError, StorageResult } from 'src/app/core/storage-client';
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
 * Reference to an object of the storage API (`/storage/v1`), stored in the
 * form control by the `storage` mode instead of the `File` itself.
 */
export interface StorageObjectRef {
  bucket: string;
  /** Object name inside the bucket (`folder/<uuid>-<file name>`). */
  path: string;
  /** Original file name, for display. */
  name: string;
  size: number;
  type: string;
}

/** `props.storage` of the `file` field: enables the storage mode. */
export interface FileFieldStorageOptions {
  bucket: string;
  /** Prefix of the object names, without leading / trailing slash (e.g. `users/42`). */
  folder?: string;
  /** Size (bytes) from which the resumable TUS upload is used. Default 6 MB. */
  resumableFrom?: number;
  /** Cache max-age in seconds sent with the object. */
  cacheControl?: string;
}

const DEFAULT_RESUMABLE_FROM = 6 * 1024 * 1024;

/**
 * Generic Formly file field (`type: 'file'`), backed by FilePond.
 *
 * Two modes:
 * - multipart (default): FilePond is only used as a picker, the native `File`
 *   objects are stored in the form control and sent with the entity as
 *   multipart (see `FormDataBuilderService`).
 * - storage (`props.storage.bucket` set): each file is uploaded right away
 *   through the `StorageClient` (`/storage/v1`, owner = signed-in user, TUS
 *   for large files) and the control holds a `StorageObjectRef` (bucket +
 *   path) instead of the `File`. Undoing an upload deletes the object; a
 *   reference already present in the value (edit form) is shown and simply
 *   dropped from the value when removed, the object itself is left alone.
 *
 * Supported props:
 * - `multiple`     – allow several files; the value is then an array,
 *                    otherwise a single value or null.
 * - `image`        – restrict to safe image MIME types (SVG excluded).
 * - `accept`       – accepted MIME types (string[]); `acceptedFileTypes`
 *                    is read as an alias. Defaults to images + documents.
 * - `maxFileSize`  – maximum total size in bytes (not enforced when unset;
 *                    the API validates sizes anyway).
 * - `storage`      – `FileFieldStorageOptions`: switches to the storage mode.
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
  /** Storage mode: uploaded objects, in the order of the value. */
  private refs: StorageObjectRef[] = [];
  /** Storage mode: files being uploaded (size limit and duplicates). */
  private readonly pending = new Set<File>();

  constructor(
    private readonly translate: TranslateService,
    private readonly snackbar: MatSnackBar,
    private readonly storage: StorageClient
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
      ),
      ...this.storageOptions()
    };
  }

  /** True when `props.storage.bucket` names a bucket. */
  get storageMode(): boolean {
    return !!this.storageConfig();
  }

  onAddFile(event: { error: unknown; file: FilePondFile }): void {
    // Storage mode: checks run in beforeAddFile, the value is set on upload.
    if (event.error || this.storageMode) {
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
    if (this.storageMode) {
      // An uploaded file is removed by revert (object deleted) or, for a
      // reference loaded from the value, here (object kept).
      this.dropRef(event.file.serverId);
      return;
    }

    const removed = event.file.file as File;
    const before = this.files.length;
    this.files = this.files.filter((f) => f !== removed);
    if (this.files.length !== before) {
      this.updateValue();
    }
  }

  private updateValue(): void {
    const items: unknown[] = this.storageMode ? this.refs : this.files;
    const value = this.props['multiple'] ? [...items] : items[0] ?? null;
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

  /*
  |--------------------------------------------------------------------------
  | Storage mode
  |--------------------------------------------------------------------------
  */

  private storageConfig(): FileFieldStorageOptions | null {
    const config = this.props['storage'] as FileFieldStorageOptions | undefined;

    return config && typeof config.bucket === 'string' && config.bucket !== '' ? config : null;
  }

  /**
   * FilePond options of the storage mode: uploads through the StorageClient
   * (FilePond `server` functions) and the references of the initial value.
   */
  private storageOptions(): FilePondOptions {
    const config = this.storageConfig();

    if (!config) {
      return {};
    }

    this.refs = this.initialRefs(config.bucket);

    const files: FilePondInitialFile[] = this.refs.map((ref) => ({
      source: ref.path,
      options: { type: 'local', file: { name: ref.name, size: ref.size, type: ref.type } }
    }));

    return {
      instantUpload: true,
      files,
      beforeAddFile: (item) => this.acceptsFile(item),
      server: {
        process: this.processWith(config),
        revert: this.revertWith(config),
        load: this.loadWith(config)
      }
    };
  }

  /** References already in the control (edit form), for this bucket only. */
  private initialRefs(bucket: string): StorageObjectRef[] {
    const value: unknown = this.formControl?.value;
    const items = Array.isArray(value) ? value : value ? [value] : [];

    return items.filter(
      (item): item is StorageObjectRef =>
        !!item &&
        typeof item === 'object' &&
        (item as StorageObjectRef).bucket === bucket &&
        typeof (item as StorageObjectRef).path === 'string'
    );
  }

  /** Size limit and duplicates, before FilePond starts the upload. */
  private acceptsFile(item: FilePondFile): boolean {
    // References loaded from the value are already in.
    if (item.origin === FileOrigin.LOCAL) {
      return true;
    }

    const file = item.file as File;
    const pending = [...this.pending];
    const known = [
      ...this.refs.map((ref) => ({ name: ref.name, size: ref.size })),
      ...pending.map((f) => ({ name: f.name, size: f.size }))
    ];

    if (this.props['multiple'] && known.some((f) => f.name === file.name && f.size === file.size)) {
      this.notify('file_upload.validation.duplicate', { filename: file.name });
      return false;
    }

    const maxFileSize: number | undefined = this.props['maxFileSize'];
    const base = this.props['multiple'] ? known.reduce((total, f) => total + f.size, 0) : 0;
    if (maxFileSize && base + file.size > maxFileSize) {
      this.notify('file_upload.validation.size_limit', {
        filename: file.name,
        size: (maxFileSize / 1024 / 1024).toFixed(2)
      });
      return false;
    }

    return true;
  }

  private processWith(config: FileFieldStorageOptions): ProcessServerConfigFunction {
    return (_fieldName, file, _metadata, load, error, progress, abort) => {
      const actual = file as File;
      const path = this.objectPath(config.folder, actual.name);
      const api = this.storage.from(config.bucket);
      let aborted = false;

      this.pending.add(actual);

      const upload: Promise<StorageResult<unknown>> =
        actual.size >= (config.resumableFrom ?? DEFAULT_RESUMABLE_FROM)
          ? api.uploadResumable(path, actual, {
              cacheControl: config.cacheControl,
              onProgress: (uploaded, total) => progress(true, uploaded, total)
            })
          : api.upload(path, actual, { cacheControl: config.cacheControl });

      upload
        .then(async ({ error: failure }) => {
          this.pending.delete(actual);

          if (aborted) {
            // Cancelled while in flight: nothing references the object.
            if (!failure) {
              await api.remove([path]);
            }
            return;
          }

          if (failure) {
            this.notifyFailure(actual.name, failure);
            error(failure.message);
            return;
          }

          progress(true, actual.size, actual.size);
          this.refs = this.props['multiple']
            ? [...this.refs, { bucket: config.bucket, path, name: actual.name, size: actual.size, type: actual.type }]
            : [{ bucket: config.bucket, path, name: actual.name, size: actual.size, type: actual.type }];
          this.updateValue();
          load(path);
        })
        .catch(() => {
          this.pending.delete(actual);
          error('upload failed');
        });

      return {
        abort: () => {
          aborted = true;
          abort();
        }
      };
    };
  }

  /** Undo of an upload done in this form: the object is deleted. */
  private revertWith(config: FileFieldStorageOptions): RevertServerConfigFunction {
    return (path: string, load, error) => {
      this.storage
        .from(config.bucket)
        .remove([path])
        .then(({ error: failure }) => {
          if (failure) {
            error(failure.message);
            return;
          }
          this.dropRef(path);
          load();
        });
    };
  }

  /** Preview of a reference of the initial value (authenticated download). */
  private loadWith(config: FileFieldStorageOptions): LoadServerConfigFunction {
    return (path: string, load, error) => {
      this.storage
        .from(config.bucket)
        .download(path)
        .then(({ data, error: failure }) => (data ? load(data) : error(failure?.message ?? 'not found')));
    };
  }

  private dropRef(path: unknown): void {
    const before = this.refs.length;
    this.refs = this.refs.filter((ref) => ref.path !== path);
    if (this.refs.length !== before) {
      this.updateValue();
    }
  }

  /**
   * `<folder>/<uuid>-<name>`: unique (no overwrite, no guessing) and made of
   * characters every storage path rule accepts.
   */
  private objectPath(folder: string | undefined, fileName: string): string {
    const safeName = fileName.normalize('NFKD').replace(/[^A-Za-z0-9._-]+/g, '_').replace(/^\.+/, '').slice(-100) || 'file';
    const prefix = (folder ?? '').replace(/^\/+|\/+$/g, '');

    return `${prefix ? prefix + '/' : ''}${this.uuid()}-${safeName}`;
  }

  private uuid(): string {
    if (typeof crypto.randomUUID === 'function') {
      return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  }

  private notifyFailure(fileName: string, failure: StorageError): void {
    this.notify('file_upload.storage.upload_error', { filename: fileName, message: failure.message });
  }
}
