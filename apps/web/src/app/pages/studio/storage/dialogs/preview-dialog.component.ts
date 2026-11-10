import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { TranslateModule } from '@ngx-translate/core';
import { FileSizePipe } from '../file-size.pipe';
import { ExplorerEntry, StorageExplorerService } from '../storage-explorer.service';

export interface PreviewDialogData {
  bucket: string;
  entry: ExplorerEntry;
}

/**
 * Image preview of an object through a signed `render/image` URL
 * (https://supabase.com/docs/guides/storage/serving/image-transformations):
 * the browser only ever holds a short-lived link, private buckets included.
 */
@Component({
  selector: 'vex-storage-preview-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatDialogModule, MatProgressBarModule, TranslateModule, FileSizePipe],
  template: `
    <h2 mat-dialog-title class="truncate">{{ data.entry.name }}</h2>
    <mat-dialog-content>
      @if (loading()) {
        <mat-progress-bar mode="indeterminate"></mat-progress-bar>
      }
      @if (error()) {
        <p class="m-0 rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">
          {{ error() }}
        </p>
      }
      @if (url(); as src) {
        <img
          class="mx-auto max-h-[60vh] max-w-full"
          [src]="src"
          [alt]="data.entry.name"
          (load)="loading.set(false)"
          (error)="failed()" />
      }
      <p class="text-secondary mb-0 mt-3 text-xs">
        {{ data.entry.mimeType }} · {{ data.entry.size | fileSize }}
      </p>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" mat-dialog-close>
        {{ "global.close" | translate }}
      </button>
    </mat-dialog-actions>
  `
})
export class PreviewDialogComponent implements OnInit {
  readonly data = inject<PreviewDialogData>(MAT_DIALOG_DATA);
  private readonly explorer = inject(StorageExplorerService);

  readonly loading = signal(true);
  readonly error = signal('');
  readonly url = signal<string | null>(null);

  async ngOnInit(): Promise<void> {
    const { data, error } = await this.explorer.previewUrl(this.data.bucket, this.data.entry.path);

    if (error || !data) {
      this.loading.set(false);
      this.error.set(this.explorer.describeError(error));
      return;
    }

    this.url.set(data);
  }

  failed(): void {
    this.loading.set(false);
    this.url.set(null);
    this.error.set(this.data.entry.name);
  }
}
