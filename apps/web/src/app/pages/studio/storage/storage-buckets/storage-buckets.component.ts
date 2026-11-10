import {
  ChangeDetectionStrategy,
  Component,
  OnInit,
  computed,
  inject,
  signal
} from '@angular/core';
import { DatePipe } from '@angular/common';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatMenuModule } from '@angular/material/menu';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTableModule } from '@angular/material/table';
import { MatTooltipModule } from '@angular/material/tooltip';
import { RouterLink } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { VexPageLayoutContentDirective } from '@vex/components/vex-page-layout/vex-page-layout-content.directive';
import { PageHeaderComponent } from 'src/app/pages/components/shared/page-header/page-header.component';
import {
  ConfirmDialogComponent,
  ConfirmDialogData
} from 'src/app/pages/ui/confirm-dialog-component/confirm-dialog-component.component';
import { Bucket } from 'src/app/core/storage-client';
import { FileSizePipe } from '../file-size.pipe';
import { StorageExplorerService } from '../storage-explorer.service';
import { BucketDialogComponent, BucketDialogData } from './bucket-dialog.component';

const SNACKBAR_DURATION = 4000;

/**
 * Studio › Storage: the buckets (Supabase Studio "Storage" home,
 * https://supabase.com/docs/guides/storage). Create, edit, empty and delete
 * are admin-only on the API; the list opens the explorer of a bucket.
 */
@Component({
  selector: 'vex-storage-buckets',
  templateUrl: './storage-buckets.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    ReactiveFormsModule,
    RouterLink,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatMenuModule,
    MatProgressBarModule,
    MatTableModule,
    MatTooltipModule,
    TranslateModule,
    VexPageLayoutContentDirective,
    PageHeaderComponent,
    FileSizePipe
  ]
})
export class StorageBucketsComponent implements OnInit {
  private readonly explorer = inject(StorageExplorerService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly layoutCtrl = new FormControl('fullwidth');
  readonly filterCtrl = new FormControl('', { nonNullable: true });
  readonly columns = [
    'name',
    'visibility',
    'member_uploads',
    'file_size_limit',
    'allowed_mime_types',
    'created_at',
    'actions'
  ];

  readonly loading = signal(true);
  readonly error = signal('');
  readonly buckets = signal<Bucket[]>([]);
  readonly filter = signal('');
  readonly rows = computed(() => {
    const needle = this.filter().trim().toLowerCase();

    return needle === ''
      ? this.buckets()
      : this.buckets().filter((bucket) => bucket.id.toLowerCase().includes(needle));
  });

  ngOnInit(): void {
    this.filterCtrl.valueChanges.subscribe((value) => this.filter.set(value));
    void this.reload();
  }

  async reload(): Promise<void> {
    this.loading.set(true);
    const { data, error } = await this.explorer.listBuckets();
    this.loading.set(false);

    if (error) {
      this.error.set(this.explorer.describeError(error));
      return;
    }

    this.error.set('');
    this.buckets.set(data ?? []);
  }

  async create(): Promise<void> {
    const created = await this.openDialog({});

    if (created) {
      this.notify('studio_storage.buckets.messages.created');
      await this.reload();
    }
  }

  async edit(bucket: Bucket): Promise<void> {
    const updated = await this.openDialog({ bucket });

    if (updated) {
      this.notify('studio_storage.buckets.messages.updated');
      await this.reload();
    }
  }

  async empty(bucket: Bucket): Promise<void> {
    const confirmed = await this.confirm({
      title: this.translate.instant('studio_storage.buckets.empty_title'),
      message: this.translate.instant('studio_storage.buckets.empty_message', { bucket: bucket.id }),
      confirmLabel: this.translate.instant('studio_storage.buckets.actions.empty')
    });

    if (!confirmed) {
      return;
    }

    const { error } = await this.explorer.emptyBucket(bucket.id);
    this.report(error ? this.explorer.describeError(error) : null, 'studio_storage.buckets.messages.emptied');
  }

  async remove(bucket: Bucket): Promise<void> {
    const confirmed = await this.confirm({
      title: this.translate.instant('studio_storage.buckets.delete_title'),
      message: this.translate.instant('studio_storage.buckets.delete_message', { bucket: bucket.id }),
      confirmLabel: this.translate.instant('studio_storage.buckets.actions.delete')
    });

    if (!confirmed) {
      return;
    }

    const { error } = await this.explorer.deleteBucket(bucket.id);
    this.report(error ? this.explorer.describeError(error) : null, 'studio_storage.buckets.messages.deleted');

    if (!error) {
      await this.reload();
    }
  }

  private openDialog(data: BucketDialogData): Promise<boolean | undefined> {
    return firstValueFrom(
      this.dialog
        .open<BucketDialogComponent, BucketDialogData, boolean>(BucketDialogComponent, {
          data,
          width: '520px',
          disableClose: true
        })
        .afterClosed()
    );
  }

  private confirm(data: ConfirmDialogData): Promise<boolean | undefined> {
    return firstValueFrom(
      this.dialog
        .open<ConfirmDialogComponent, ConfirmDialogData, boolean>(ConfirmDialogComponent, { data })
        .afterClosed()
    );
  }

  private report(error: string | null, successKey: string): void {
    if (error) {
      this.snackbar.open(error, this.translate.instant('global.close'), { duration: SNACKBAR_DURATION });
      return;
    }

    this.notify(successKey);
  }

  private notify(key: string): void {
    this.snackbar.open(this.translate.instant(key), this.translate.instant('global.close'), { duration: SNACKBAR_DURATION });
  }
}
