import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  DOCUMENT,
  OnInit,
  computed,
  inject,
  signal
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DatePipe } from '@angular/common';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule } from '@angular/material/menu';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatSortModule, Sort } from '@angular/material/sort';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { combineLatest, debounceTime, distinctUntilChanged, firstValueFrom } from 'rxjs';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { Bucket, StorageResult } from 'src/app/core/storage-client';
import { FileSizePipe } from '../file-size.pipe';
import { NameDialogComponent, NameDialogData } from '../dialogs/name-dialog.component';
import { PreviewDialogComponent, PreviewDialogData } from '../dialogs/preview-dialog.component';
import { BucketDialogComponent, BucketDialogData } from '../storage-buckets/bucket-dialog.component';
import {
  ExplorerEntry,
  ExplorerSortColumn,
  PAGE_SIZE,
  StorageExplorerService
} from '../storage-explorer.service';
import { PageToolbarComponent } from '../../../../shared/page-toolbar/page-toolbar.component';

const SNACKBAR_DURATION = 4000;
const SORTABLE: readonly string[] = ['name', 'created_at', 'updated_at'];

/** One file of the upload queue shown under the toolbar. */
export interface UploadItem {
  /** Stable key: rows are patched by id, the queue can shrink meanwhile. */
  id: number;
  name: string;
  /** 0–100; -1 while the size is unknown (multipart upload). */
  progress: number;
  error: string;
  done: boolean;
}

/**
 * Studio › Storage, three columns: the buckets, the objects of the bucket of
 * the route and the detail of the selected file. Folders are prefixes
 * (`?prefix=a/b`), the breadcrumb walks them, the list comes from
 * `POST /object/list` (search by name prefix and sort on the server).
 * Mirrors the Storage explorer of the Supabase Studio
 * (https://supabase.com/docs/guides/storage). Every call goes through
 * `StorageExplorerService` → `StorageClient`, under the administrator's own
 * session and RLS role.
 */
type StorageFilter = 'all' | 'recent' | 'shared';

/** "Recent" means changed during the last seven days. */
const RECENT_DAYS = 7;

@Component({
  selector: 'vex-storage-explorer',
  templateUrl: './storage-explorer.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,
    DatePipe,
    ReactiveFormsModule,
    RouterLink,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    MatCheckboxModule,
    MatIconModule,
    MatMenuModule,
    MatProgressBarModule,
    MatSortModule,
    MatTableModule,
    MatTooltipModule,
    TranslateModule,
    FileSizePipe
  ]
})
export class StorageExplorerComponent implements OnInit {
  private readonly explorer = inject(StorageExplorerService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly document = inject(DOCUMENT);

  readonly searchCtrl = new FormControl('', { nonNullable: true });
  readonly columns = ['select', 'name', 'size', 'updated_at', 'actions'];
  readonly root = '/index/studio/storage';

  readonly bucket = signal('');
  /** Left column. Its failure never hides the objects of the open bucket. */
  readonly buckets = signal<Bucket[]>([]);
  readonly bucketsLoaded = signal(false);
  readonly bucketsError = signal('');
  /** File shown in the right panel, with its signed preview when it is an image. */
  readonly detail = signal<ExplorerEntry | null>(null);
  readonly previewSrc = signal<string | null>(null);
  readonly prefix = signal('');
  readonly entries = signal<ExplorerEntry[]>([]);
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly error = signal('');
  readonly hasMore = signal(false);
  /** Files as tiles (default) or as the sortable list. */
  readonly view = signal<'grid' | 'list'>('grid');
  readonly dragging = signal(false);
  readonly uploads = signal<UploadItem[]>([]);
  private uploadSequence = 0;
  readonly selection = signal<ReadonlySet<string>>(new Set());
  readonly sort = signal<{ column: ExplorerSortColumn; order: 'asc' | 'desc' }>({
    column: 'name',
    order: 'asc'
  });

  readonly crumbs = computed(() => this.explorer.breadcrumbs(this.prefix()));

  /**
   * Filter of the current folder: everything, the files changed in the last
   * seven days (newest first), or the files anyone can read — those of a
   * public bucket; a private bucket shares nothing.
   */
  readonly filter = signal<StorageFilter>('all');
  readonly filters: StorageFilter[] = ['all', 'recent', 'shared'];
  readonly bucketIsPublic = computed(() => this.buckets().find((item) => item.id === this.bucket())?.public === true);
  readonly shown = computed<ExplorerEntry[]>(() => {
    const entries = this.entries();
    switch (this.filter()) {
      case 'recent': {
        const since = Date.now() - RECENT_DAYS * 24 * 60 * 60 * 1000;
        return entries
          .filter((entry) => !entry.isFolder && entry.updatedAt !== null && Date.parse(entry.updatedAt) >= since)
          .sort((a, b) => Date.parse(b.updatedAt as string) - Date.parse(a.updatedAt as string));
      }
      case 'shared':
        return this.bucketIsPublic() ? entries.filter((entry) => !entry.isFolder) : [];
      default:
        return entries;
    }
  });
  readonly selected = computed(() =>
    this.entries().filter((entry) => this.selection().has(entry.path))
  );
  readonly allSelected = computed(
    () => this.entries().length > 0 && this.selected().length === this.entries().length
  );

  /** Raw rows already fetched (the placeholder objects count). */
  private offset = 0;
  /** Drops the answer of a listing a newer one has replaced. */
  private generation = 0;

  ngOnInit(): void {
    combineLatest([this.route.paramMap, this.route.queryParamMap])
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(([params, query]) => {
        this.bucket.set(params.get('bucket') ?? '');
        this.prefix.set(this.explorer.normalizePrefix(query.get('prefix')));
        this.searchCtrl.setValue('', { emitEvent: false });
        if (this.bucket()) {
          void this.reload();
        }
      });

    void this.loadBuckets();

    this.searchCtrl.valueChanges
      .pipe(debounceTime(300), distinctUntilChanged(), takeUntilDestroyed(this.destroyRef))
      .subscribe(() => void this.reload());
  }

  // ------------------------------------------------------------- navigation

  /** Opens a folder: the prefix lives in the URL, so back/forward work. */
  goTo(prefix: string): Promise<boolean> {
    return this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { prefix: prefix === '' ? null : prefix }
    });
  }

  /** A click on a row: a folder opens, a file shows in the detail panel. */
  show(entry: ExplorerEntry): void {
    if (entry.isFolder) {
      void this.goTo(entry.path);
      return;
    }

    this.detail.set(entry);
    this.previewSrc.set(null);
    if (entry.isImage) {
      void this.explorer.previewUrl(this.bucket(), entry.path).then(({ data }) => {
        if (this.detail()?.path === entry.path) {
          this.previewSrc.set(data ?? null);
        }
      });
    }
  }

  /** Buckets of the left column; without a bucket in the URL, the first opens. */
  async loadBuckets(): Promise<void> {
    const { data, error } = await this.explorer.listBuckets();

    this.bucketsLoaded.set(true);
    this.bucketsError.set(error ? this.explorer.describeError(error) : '');
    this.buckets.set(data ?? []);

    const first = this.buckets()[0];
    if (!this.bucket() && first) {
      void this.router.navigate([this.root, 'bucket', first.id], { replaceUrl: true });
    }
  }

  async newBucket(): Promise<void> {
    const created = await firstValueFrom(
      this.dialog
        .open<BucketDialogComponent, BucketDialogData, boolean>(BucketDialogComponent, {
          data: {},
          width: '520px',
          disableClose: true
        })
        .afterClosed()
    );

    if (created) {
      this.notify(this.translate.instant('studio_storage.buckets.messages.created'));
      await this.loadBuckets();
    }
  }

  open(entry: ExplorerEntry): void {
    if (entry.isFolder) {
      void this.goTo(entry.path);
    } else if (entry.isImage) {
      this.preview(entry);
    } else {
      void this.download(entry);
    }
  }

  // ---------------------------------------------------------------- listing

  async reload(): Promise<void> {
    this.offset = 0;
    this.selection.set(new Set());
    this.detail.set(null);
    this.previewSrc.set(null);
    await this.fetch(false);
  }

  loadMore(): Promise<void> {
    return this.fetch(true);
  }

  onSort(sort: Sort): void {
    const column = SORTABLE.includes(sort.active) ? (sort.active as ExplorerSortColumn) : 'name';

    this.sort.set({ column, order: sort.direction === 'desc' ? 'desc' : 'asc' });
    void this.reload();
  }

  private async fetch(append: boolean): Promise<void> {
    const generation = ++this.generation;

    this.loading.set(true);
    const { data, error } = await this.explorer.list(this.bucket(), this.prefix(), {
      search: this.searchCtrl.value,
      sortBy: this.sort(),
      limit: PAGE_SIZE,
      offset: this.offset
    });

    if (generation !== this.generation) {
      return;
    }

    this.loading.set(false);

    if (error || !data) {
      this.error.set(this.explorer.describeError(error));
      return;
    }

    this.error.set('');
    this.offset += PAGE_SIZE;
    // The service hides the folder placeholder: a full page may be one short.
    this.hasMore.set(data.length >= PAGE_SIZE - 1);
    this.entries.set(append ? [...this.entries(), ...data] : data);
  }

  // -------------------------------------------------------------- selection

  toggle(entry: ExplorerEntry): void {
    const next = new Set(this.selection());

    if (!next.delete(entry.path)) {
      next.add(entry.path);
    }

    this.selection.set(next);
  }

  toggleAll(): void {
    this.selection.set(
      this.allSelected() ? new Set() : new Set(this.entries().map((entry) => entry.path))
    );
  }

  // ---------------------------------------------------------------- uploads

  onFilesPicked(input: HTMLInputElement): void {
    const files = Array.from(input.files ?? []);

    input.value = '';
    void this.uploadFiles(files);
  }

  onDragOver(event: DragEvent): void {
    if (event.dataTransfer?.types.includes('Files')) {
      event.preventDefault();
      this.dragging.set(true);
    }
  }

  onDrop(event: DragEvent): void {
    event.preventDefault();
    this.dragging.set(false);
    void this.uploadFiles(Array.from(event.dataTransfer?.files ?? []));
  }

  /** Uploads into the current prefix, one file after the other. */
  async uploadFiles(files: File[]): Promise<void> {
    if (files.length === 0) {
      return;
    }

    const bucket = this.bucket();
    const prefix = this.prefix();
    const ids = files.map(() => ++this.uploadSequence);

    this.uploads.update((items) => [
      ...items,
      ...files.map((file, index) => ({ id: ids[index], name: file.name, progress: -1, error: '', done: false }))
    ]);

    for (const [index, file] of files.entries()) {
      const { error } = await this.explorer.upload(bucket, this.explorer.joinPath(prefix, file.name), file, {
        onProgress: (uploaded, total) =>
          this.patchUpload(ids[index], {
            progress: total > 0 ? Math.round((uploaded / total) * 100) : -1
          })
      });

      this.patchUpload(ids[index], {
        done: true,
        progress: 100,
        error: this.explorer.describeError(error)
      });
    }

    if (bucket === this.bucket() && prefix === this.prefix()) {
      await this.reload();
    }
  }

  clearUploads(): void {
    this.uploads.update((items) => items.filter((item) => !item.done));
  }

  private patchUpload(id: number, patch: Partial<UploadItem>): void {
    this.uploads.update((items) => items.map((item) => (item.id === id ? { ...item, ...patch } : item)));
  }

  // ----------------------------------------------------------------- writes

  async newFolder(): Promise<void> {
    const name = await this.prompt({
      title: this.t('new_folder'),
      label: this.t('folder_name'),
      confirmLabel: this.t('create'),
      mode: 'segment'
    });

    if (name) {
      await this.run(this.explorer.createFolder(this.bucket(), this.prefix(), name), 'folder_created');
    }
  }

  async rename(entry: ExplorerEntry): Promise<void> {
    const name = await this.prompt({
      title: this.t('rename'),
      label: this.t('new_name'),
      confirmLabel: this.t('rename'),
      value: entry.name,
      mode: 'segment'
    });

    if (name && name !== entry.name) {
      await this.moveTo(entry, this.explorer.joinPath(this.prefix(), name), 'renamed');
    }
  }

  async move(entry: ExplorerEntry): Promise<void> {
    const destination = await this.prompt({
      title: this.t('move'),
      label: this.t('destination'),
      hint: this.t('destination_hint'),
      confirmLabel: this.t('move'),
      value: entry.path,
      mode: 'path'
    });

    if (destination && this.explorer.normalizePrefix(destination) !== entry.path) {
      await this.moveTo(entry, destination, 'moved');
    }
  }

  async copy(entry: ExplorerEntry): Promise<void> {
    const destination = await this.prompt({
      title: this.t('copy'),
      label: this.t('destination'),
      hint: this.t('destination_hint'),
      confirmLabel: this.t('copy'),
      value: this.copyName(entry.path),
      mode: 'path'
    });

    if (destination && this.explorer.normalizePrefix(destination) !== entry.path) {
      await this.run(this.explorer.copy(this.bucket(), entry.path, destination), 'copied');
    }
  }

  async remove(entries: ExplorerEntry[]): Promise<void> {
    if (entries.length === 0) {
      return;
    }

    const confirmed = await firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, {
          data: {
            title: this.t('delete_title'),
            message:
              entries.length === 1
                ? this.t('delete_one', { name: entries[0].name })
                : this.t('delete_many', { count: entries.length }),
            confirmLabel: this.t('delete')
          }
        })
        .afterClosed()
    );

    if (confirmed) {
      await this.run(this.explorer.remove(this.bucket(), entries), 'deleted');
    }
  }

  // ------------------------------------------------------- preview/download

  preview(entry: ExplorerEntry): void {
    this.dialog.open<PreviewDialogComponent, PreviewDialogData>(PreviewDialogComponent, {
      data: { bucket: this.bucket(), entry },
      width: '720px',
      maxWidth: '95vw'
    });
  }

  /** Signed, short-lived URL with `Content-Disposition: attachment`. */
  async download(entry: ExplorerEntry): Promise<void> {
    const { data, error } = await this.explorer.downloadUrl(this.bucket(), entry.path);

    if (error || !data) {
      this.notify(this.explorer.describeError(error));
      return;
    }

    const anchor = this.document.createElement('a');
    anchor.href = data;
    anchor.download = entry.name;
    anchor.rel = 'noopener';
    anchor.click();
  }

  /** Copies the same short-lived signed link the download uses. */
  async copyLink(entry: ExplorerEntry): Promise<void> {
    const { data, error } = await this.explorer.downloadUrl(this.bucket(), entry.path);

    if (error || !data) {
      this.notify(this.explorer.describeError(error));
      return;
    }

    try {
      await this.document.defaultView?.navigator.clipboard.writeText(data);
      this.notify(this.t('messages.link_copied'));
    } catch {
      this.notify(this.t('messages.link_not_copied'));
    }
  }

  // ---------------------------------------------------------------- helpers

  /** `a/photo.png` → `a/photo-copy.png`. */
  copyName(path: string): string {
    const name = this.explorer.baseName(path);
    const dot = name.lastIndexOf('.');
    const copy = dot > 0 ? `${name.slice(0, dot)}-copy${name.slice(dot)}` : `${name}-copy`;

    return this.explorer.joinPath(this.explorer.parentPrefix(path), copy);
  }

  private moveTo(entry: ExplorerEntry, destination: string, successKey: string): Promise<void> {
    return this.run(
      entry.isFolder
        ? this.explorer.moveFolder(this.bucket(), entry.path, destination)
        : this.explorer.move(this.bucket(), entry.path, destination),
      successKey
    );
  }

  private async run(operation: Promise<StorageResult<unknown>>, successKey: string): Promise<void> {
    this.busy.set(true);
    const { error } = await operation;
    this.busy.set(false);

    this.notify(error ? this.explorer.describeError(error) : this.t(`messages.${successKey}`));
    await this.reload();
  }

  private prompt(data: NameDialogData): Promise<string | undefined> {
    return firstValueFrom(
      this.dialog
        .open<NameDialogComponent, NameDialogData, string>(NameDialogComponent, {
          data,
          width: '480px'
        })
        .afterClosed()
    );
  }

  private notify(message: string): void {
    this.snackbar.open(message, this.translate.instant('global.close'), {
      duration: SNACKBAR_DURATION
    });
  }

  private t(key: string, params?: Record<string, unknown>): string {
    return this.translate.instant(`studio_storage.explorer.${key}`, params);
  }
}
