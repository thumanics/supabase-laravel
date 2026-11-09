import {
  Component,
  ChangeDetectorRef,
  inject,
  ChangeDetectionStrategy,
  input,
  output
} from '@angular/core';

import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatTooltipModule } from '@angular/material/tooltip';
import { FormatFileIcon } from 'src/app/classes/format-document-icon';
import { DocumentFileInfo } from 'src/app/interfaces/Document';
import { FormlyModule } from '@ngx-formly/core';
import { TranslateService } from '@ngx-translate/core';
import { MatSelectModule } from '@angular/material/select';
import { ReactiveFormsModule } from '@angular/forms';
import { SharedModule } from 'src/app/shared/shared.module';
import { MatDialog } from '@angular/material/dialog';
import { DocumentPreviewModalComponent } from '../document-preview-modal/document-preview-modal.component';
import { FormlyMatInputModule } from '@ngx-formly/material/input';
import { DocumentEditFileModalComponent } from '../../file/document-file-edit/document-edit-file-modal';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { HttpClient } from '@angular/common/http';
import { environment } from 'src/environments/environment';

@Component({
  selector: 'vex-media-card',
  imports: [
    MatIconModule,
    MatButtonModule,
    MatTooltipModule,
    MatSelectModule,
    SharedModule,
    ReactiveFormsModule,
    FormlyModule,
    FormlyMatInputModule,
    SharedModule,
    MatProgressSpinnerModule
  ],
  changeDetection: ChangeDetectionStrategy.Eager,
  templateUrl: './media-card.component.html'
})
export class MediaCardComponent {
  private translate = inject(TranslateService);
  dialog = inject(MatDialog);
  cdRef = inject(ChangeDetectorRef);
  private http = inject(HttpClient);

  readonly file = input.required<DocumentFileInfo>();
  readonly fileDeleted = output<number>();
  readonly fileUpdated = output<void>();
  readonly updateStarted = output<void>();
  title = this.translate.instant('document.create_update.create_title');
  documentId: string | null = null;

  getFileIcon(mimeType: string) {
    return FormatFileIcon.getIconDocument(mimeType);
  }

  formatBytes(bytes: number, decimals = 2): string {
    if (bytes === 0) return '0 Bytes';
    const k = 1024;
    const dm = decimals < 0 ? 0 : decimals;
    const sizes = ['Bytes', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(dm)) + ' ' + sizes[i];
  }
  previewFile(): void {
    const file = this.file();
    if (!file || !file.url) {
      console.error('Impossible de prévisualiser : fichier ou URL manquant.');
      return;
    }
    this.dialog.open(DocumentPreviewModalComponent, {
      disableClose: true,
      width: '90vw',
      height: '90vh',
      maxWidth: '1200px',
      data: {
        url: file.url,
        name: file.file_name,
        mimeType: file.mime_type
      }
    });
  }

  openEditDialog(): void {
    const dialogRef = this.dialog.open(DocumentEditFileModalComponent, {
      disableClose: true,
      width: '400px',
      data: { file: this.file() }
    });

    dialogRef.afterClosed().subscribe((result) => {
      if (result) {
        this.updateStarted.emit();
        this.fileUpdated.emit();
      }
    });
  }

  isWordDocument(): boolean {
    const file = this.file();
    if (!file?.mime_type) return false;
    const wordMimeTypes = [
      'application/msword',
      'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
      'application/vnd.ms-word.document.macroEnabled.12'
    ];

    return wordMimeTypes.includes(file.mime_type);
  }

  downloadFile() {
    // `url` is the ownership-checked route (documents.serve) built by the backend from
    // the document SLUG; numeric ids are no longer accepted there.
    const fileUrl = this.file().url;

    this.http
      .get(fileUrl, {
        responseType: 'blob',
        headers: {
          Accept: this.file().mime_type
        }
      })
      .subscribe((blob) => {
        const url = window.URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        const file = this.file();
        link.download = file.file_name || file.name || 'document';
        link.click();
        window.URL.revokeObjectURL(url);
      });
  }
}
