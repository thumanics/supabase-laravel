import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  OnInit,
  inject,
  signal,
  viewChild
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';

import { MatButtonModule } from '@angular/material/button';
import { MatSlideToggleChange, MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatSnackBar, MatSnackBarModule } from '@angular/material/snack-bar';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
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
import { OfflineFilesService } from 'src/app/core/offline/offline-files.service';
import { UploadQueueService } from 'src/app/core/offline/upload-queue.service';
import {
  StorageClient,
  StorageError
} from 'src/app/core/storage-client';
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
  /**
   * Bucket the files go to. The signed-in user must be able to write into
   * it: a bucket open to member uploads (`allow_member_uploads`), one they
   * own, or any bucket for a storage administrator (403 / 404 otherwise).
   */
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
 *   path) instead of the `File`. Undoing an upload deletes the object, and
 *   cancelling it aborts the request (TUS: no further chunk, upload
 *   terminated); a reference already present in the value (edit form, also
 *   when set after the field was created, e.g. `patchValue` once the entity
 *   is loaded) is shown and simply dropped from the value when removed, the
 *   object itself is left alone. The references follow the order of the
 *   files in FilePond (drag to reorder). With `multiple`, items of the value
 *   this field does not manage (references to another bucket...) are kept,
 *   ahead of its own references; a single value is replaced by the user's
 *   upload.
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
  imports: [FilePondModule, MatButtonModule, MatSlideToggleModule, MatSnackBarModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="w-full" [style.max-width]="props['maxWidth'] || '100%'">
      @if (props.label) {
        <span class="block mb-2 text-sm font-medium">
          {{ props.label }}
          @if (props.required) {
            <span> *</span>
          }
        </span>
      }
      <file-pond
        #pond
        [options]="pondOptions"
        [files]="pondFiles"
        (onaddfile)="onAddFile($event)"
        (onremovefile)="onRemoveFile($event)"
        (onreorderfiles)="onReorderFiles()">
      </file-pond>
      @if (storageMode && shown().length > 0) {
        <ul class="m-0 mt-2 flex list-none flex-col gap-1 p-0 text-sm" data-testid="file-offline-list">
          @for (item of shown(); track item.path) {
            <li class="flex flex-wrap items-center gap-2" [attr.data-testid]="'file-offline-' + item.path">
              <span class="grow truncate">{{ item.name }}</span>
              @if (isQueued(item)) {
                <span class="sp-pill sp-pill--warn" data-testid="file-waiting">{{ 'files.waiting' | translate }}</span>
              } @else {
                <button mat-button type="button" data-testid="file-open" (click)="openRef(item)">{{ 'files.open' | translate }}</button>
                <mat-slide-toggle
                  data-testid="file-offline-toggle"
                  [checked]="isAvailable(item)"
                  (change)="toggleOffline(item, $event)"
                >{{ 'files.available_offline' | translate }}</mat-slide-toggle>
              }
            </li>
          }
        </ul>
      }
    </div>
  `
})
export class FormlyFieldFileComponent
  extends FieldType<FieldTypeConfig>
  implements OnInit
{
  private readonly translate = inject(TranslateService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly storage = inject(StorageClient);
  private readonly queue = inject(UploadQueueService);
  private readonly offlineFiles = inject(OfflineFilesService);

  readonly pondComponent = viewChild<FilePondComponent>('pond');

  pondOptions: FilePondOptions = FilepondOptionsConfig;
  /**
   * Files FilePond starts with (storage mode: references of the value).
   * ngx-filepond creates the pond with its `files` input, which overrides
   * `options.files`: they go through this binding.
   */
  pondFiles: FilePondInitialFile[] = [];
  private files: File[] = [];
  /** Storage mode: references of this bucket, in the order of the pond. */
  private held: StorageObjectRef[] = [];
  /** The same references, for the list under the pond ("available offline", "open"). */
  protected readonly shown = signal<StorageObjectRef[]>([]);

  private get refs(): StorageObjectRef[] {
    return this.held;
  }

  private set refs(value: StorageObjectRef[]) {
    this.held = value;
    this.shown.set(value);
  }
  /** Storage mode: items of the value this field does not manage (kept). */
  private foreign: unknown[] = [];
  /**
   * Storage mode: object path of each file uploaded by this field, by
   * name/size/date (FilePond hands `process` a copy of the item's file).
   */
  private readonly uploadedPaths = new Map<string, string>();
  /** Storage mode: files being uploaded (size limit and duplicates). */
  private readonly pending = new Set<File>();
  /** True while the field writes its own value (not an outside change). */
  private writing = false;
  private readonly destroyRef = inject(DestroyRef);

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

    if (this.storageMode) {
      // A value set after the field was created (patchValue of an edit
      // form once the entity is loaded, reset...) is shown as well.
      this.formControl.valueChanges
        .pipe(takeUntilDestroyed(this.destroyRef))
        .subscribe((value: unknown) => {
          if (!this.writing) {
            this.syncFromValue(value);
          }
        });
    }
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
      this.dropRef(this.pathOf(event.file));
      return;
    }

    const removed = event.file.file as File;
    const before = this.files.length;
    this.files = this.files.filter((f) => f !== removed);
    if (this.files.length !== before) {
      this.updateValue();
    }
  }

  /** Drag and drop in the pond: the value follows the new order. */
  onReorderFiles(): void {
    const pond = this.pond();
    if (!pond) {
      return;
    }

    if (this.storageMode) {
      this.refs = this.orderedRefs();
    } else {
      const order = pond.getFiles().map((item) => item.file as unknown);
      this.files = [...this.files].sort(
        (a, b) => order.indexOf(a) - order.indexOf(b)
      );
    }
    this.updateValue();
  }

  private updateValue(): void {
    const value = this.storageMode
      ? this.storageValue()
      : this.props['multiple']
        ? [...this.files]
        : this.files[0] ?? null;
    this.writing = true;
    try {
      this.formControl.setValue(value);
    } finally {
      this.writing = false;
    }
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
    this.pond()?.removeFile(pondFile.id);
  }

  private pond(): FilePond.FilePond | undefined {
    return this.pondComponent()?.['pond'] as FilePond.FilePond | undefined;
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

    return config && typeof config.bucket === 'string' && config.bucket !== ''
      ? config
      : null;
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

    const { refs, foreign } = this.splitValue(
      this.formControl?.value,
      config.bucket
    );
    this.refs = refs;
    this.foreign = foreign;
    this.pondFiles = this.initialFiles(refs);

    return {
      instantUpload: true,
      beforeAddFile: (item) => this.acceptsFile(item),
      server: {
        process: this.processWith(config),
        revert: this.revertWith(config),
        load: this.loadWith(config)
      }
    };
  }

  /** Value written by the storage mode: kept foreign items, then the references. */
  private storageValue(): unknown {
    return this.props['multiple']
      ? [...this.foreign, ...this.refs]
      : this.refs[0] ?? null;
  }

  /**
   * Split a value into the references of this bucket (shown, managed) and
   * everything else (kept as is).
   */
  private splitValue(
    value: unknown,
    bucket: string
  ): { refs: StorageObjectRef[]; foreign: unknown[] } {
    const items: unknown[] = Array.isArray(value)
      ? value
      : value
        ? [value]
        : [];
    const refs: StorageObjectRef[] = [];
    const foreign: unknown[] = [];

    for (const item of items) {
      if (this.isRef(item, bucket)) {
        refs.push(item);
      } else {
        foreign.push(item);
      }
    }

    return { refs, foreign };
  }

  private isRef(item: unknown, bucket: string): item is StorageObjectRef {
    return (
      !!item &&
      typeof item === 'object' &&
      (item as StorageObjectRef).bucket === bucket &&
      typeof (item as StorageObjectRef).path === 'string'
    );
  }

  private initialFiles(refs: StorageObjectRef[]): FilePondInitialFile[] {
    return refs.map((ref) => ({
      source: ref.path,
      options: this.localFile(ref)
    }));
  }

  private localFile(ref: StorageObjectRef): FilePondInitialFile['options'] {
    return {
      type: 'local',
      file: { name: ref.name, size: ref.size, type: ref.type }
    };
  }

  /**
   * A value written from outside the field: show its references. Files of
   * the pond that are no longer referenced are taken out (the objects are
   * kept), new references are added, uploads in progress are left alone.
   */
  private syncFromValue(value: unknown): void {
    const config = this.storageConfig();
    if (!config) {
      return;
    }

    const { refs, foreign } = this.splitValue(value, config.bucket);
    this.foreign = foreign;

    if (
      refs.length === this.refs.length &&
      refs.every((ref, index) => ref.path === this.refs[index].path)
    ) {
      return;
    }

    this.refs = refs;
    const pond = this.pond();

    if (!pond) {
      // FilePond not created yet: it starts from these files.
      this.pondFiles = this.initialFiles(refs);
      return;
    }

    const wanted = new Set(refs.map((ref) => ref.path));
    const shown = new Set<string>();

    for (const item of pond.getFiles()) {
      const path = this.pathOf(item);
      if (path === null) {
        continue;
      }
      if (wanted.has(path)) {
        shown.add(path);
      } else {
        pond.removeFile(item.id);
      }
    }

    refs.forEach((ref, index) => {
      if (!shown.has(ref.path)) {
        void pond.addFile(ref.path, { index, ...this.localFile(ref) });
      }
    });
  }

  /**
   * Object path of a pond item: reference loaded from the value (source),
   * upload of this field (server id, or the file while FilePond records it);
   * null for a file still being uploaded.
   */
  private pathOf(item: FilePondFile): string | null {
    if (typeof item.serverId === 'string' && item.serverId !== '') {
      return item.serverId;
    }

    if (item.origin === FileOrigin.LOCAL && typeof item.source === 'string') {
      return item.source;
    }

    return this.uploadedPaths.get(this.fileKey(item.file)) ?? null;
  }

  /** Same file for FilePond's item and the copy given to `process`. */
  private fileKey(file: unknown): string {
    const { name, size, lastModified } = (file ?? {}) as Partial<File>;

    return `${name}\u0000${size}\u0000${lastModified}`;
  }

  /** The references in the order of the pond (those not in it yet last). */
  private orderedRefs(): StorageObjectRef[] {
    const pond = this.pond();
    if (!pond) {
      return this.refs;
    }

    const ordered: StorageObjectRef[] = [];
    for (const item of pond.getFiles()) {
      const path = this.pathOf(item);
      const ref =
        path === null
          ? undefined
          : this.refs.find((candidate) => candidate.path === path);
      if (ref && !ordered.includes(ref)) {
        ordered.push(ref);
      }
    }

    return [...ordered, ...this.refs.filter((ref) => !ordered.includes(ref))];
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

    if (
      this.props['multiple'] &&
      known.some((f) => f.name === file.name && f.size === file.size)
    ) {
      this.notify('file_upload.validation.duplicate', { filename: file.name });
      return false;
    }

    const maxFileSize: number | undefined = this.props['maxFileSize'];
    const base = this.props['multiple']
      ? known.reduce((total, f) => total + f.size, 0)
      : 0;
    if (maxFileSize && base + file.size > maxFileSize) {
      this.notify('file_upload.validation.size_limit', {
        filename: file.name,
        size: (maxFileSize / 1024 / 1024).toFixed(2)
      });
      return false;
    }

    return true;
  }

  private processWith(
    config: FileFieldStorageOptions
  ): ProcessServerConfigFunction {
    return (_fieldName, file, _metadata, load, error, progress, abort) => {
      const actual = file as File;
      const path = this.objectPath(config.folder, actual.name);
      const api = this.storage.from(config.bucket);
      // Cancel in FilePond: the request in flight is aborted (TUS: no
      // further chunk, the upload is terminated on the server).
      const controller = new AbortController();

      this.pending.add(actual);

      // Online it is sent right away; without a network (or when the server cannot be reached) the file waits on
      // the device, within the caps, and the form goes on with the same object name.
      const upload = this.queue.upload(config.bucket, path, actual, {
        cacheControl: config.cacheControl,
        signal: controller.signal,
        resumable: actual.size >= (config.resumableFrom ?? DEFAULT_RESUMABLE_FROM),
        onProgress: (uploaded, total) => progress(true, uploaded, total)
      });

      upload
        .then(async ({ error: failure, queued }) => {
          this.pending.delete(actual);

          if (controller.signal.aborted) {
            // Cancelled once the object was already written (or kept for later): nothing references it.
            if (queued) {
              const waiting = this.queue.find(config.bucket, path);
              if (waiting) {
                await this.queue.cancel(waiting.id);
              }
            } else if (!failure) {
              await api.remove([path]);
            }
            return;
          }

          if (failure) {
            this.notifyFailure(actual.name, failure);
            error(failure.message);
            return;
          }

          if (queued) {
            this.notify('files.queued_notice', { filename: actual.name });
          }
          progress(true, actual.size, actual.size);
          const ref: StorageObjectRef = {
            bucket: config.bucket,
            path,
            name: actual.name,
            size: actual.size,
            type: actual.type
          };
          this.uploadedPaths.set(this.fileKey(actual), path);
          this.refs = this.props['multiple'] ? [...this.refs, ref] : [ref];
          load(path);
          // Uploads end in any order: the value follows the pond.
          this.refs = this.orderedRefs();
          this.updateValue();
        })
        .catch(() => {
          this.pending.delete(actual);
          error('upload failed');
        });

      return {
        abort: () => {
          controller.abort();
          abort();
        }
      };
    };
  }

  /** Undo of an upload done in this form: the object is deleted. */
  private revertWith(
    config: FileFieldStorageOptions
  ): RevertServerConfigFunction {
    return (path: string, load, error) => {
      // A file that is still only on this device is simply abandoned: there is no object to delete yet.
      const waiting = this.queue.find(config.bucket, path);
      if (waiting) {
        void this.queue.cancel(waiting.id).then(() => {
          this.dropRef(path);
          load();
        });
        return;
      }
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

  /** Preview of a reference of the value (authenticated download). */
  private loadWith(config: FileFieldStorageOptions): LoadServerConfigFunction {
    return (path: string, load, error) => {
      // Offline, or a file not sent yet: what is on the device is shown.
      void this.queue.blobOf(config.bucket, path).then(async (waiting) => {
        if (waiting) {
          load(waiting);
          return;
        }
        const opened = await this.offlineFiles.open(config.bucket, path);
        if (!opened.ok) {
          error(opened.message);
          return;
        }
        const blob = await fetch(opened.url).then((response) => response.blob());
        this.offlineFiles.release(opened.url);
        load(blob);
      });
    };
  }

  /** The reference is a file still waiting for the network. */
  protected isQueued(item: StorageObjectRef): boolean {
    return this.queue.find(item.bucket, item.path) !== undefined;
  }

  protected isAvailable(item: StorageObjectRef): boolean {
    return this.offlineFiles.isAvailable(item.bucket, item.path);
  }

  /** "Disponible hors ligne": keeps the bytes on the device, or lets them go. */
  protected async toggleOffline(item: StorageObjectRef, event: MatSlideToggleChange): Promise<void> {
    if (!event.checked) {
      await this.offlineFiles.remove(item.bucket, item.path);
      return;
    }
    const kept = await this.offlineFiles.keep(item.bucket, item.path, item.name);
    if (!kept.ok) {
      event.source.checked = false;
      this.snackbar.open(kept.message, this.translate.instant('global.close'), { duration: 6000 });
    }
  }

  /** Opens the file (from the device when it is kept and current, or offline). */
  protected async openRef(item: StorageObjectRef): Promise<void> {
    const opened = await this.offlineFiles.open(item.bucket, item.path);
    if (!opened.ok) {
      this.snackbar.open(opened.message, this.translate.instant('global.close'), { duration: 6000 });
      return;
    }
    if (opened.inline) {
      window.open(opened.url, '_blank', 'noopener');
    } else {
      // Not an inert type: saved, never shown on the application origin.
      const link = document.createElement('a');
      link.href = opened.url;
      link.download = opened.name;
      link.rel = 'noopener';
      link.click();
    }
    setTimeout(() => this.offlineFiles.release(opened.url), 60_000);
  }

  private dropRef(path: string | null): void {
    if (path === null) {
      return;
    }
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
    const safeName =
      fileName
        .normalize('NFKD')
        .replace(/[^A-Za-z0-9._-]+/g, '_')
        .replace(/^\.+/, '')
        .slice(-100) || 'file';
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
    this.notify('file_upload.storage.upload_error', {
      filename: fileName,
      message: failure.message
    });
  }
}
