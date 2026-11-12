import { Component, inject, ChangeDetectionStrategy } from '@angular/core';

import { MAT_DIALOG_DATA, MatDialogModule } from '@angular/material/dialog';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { NgxDocViewerModule, viewerType } from 'ngx-doc-viewer';
import { TranslateModule } from '@ngx-translate/core';

@Component({
  selector: 'vex-document-preview-modal',
  imports: [
    TranslateModule,
    MatDialogModule,
    MatButtonModule,
    MatIconModule,
    NgxDocViewerModule
  ],
  templateUrl: './document-preview-modal.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './document-preview-modal.component.scss'
})
export class DocumentPreviewModalComponent {
  data = inject<{
    url: string;
    name: string;
    mimeType: string;
  }>(MAT_DIALOG_DATA);

  /** Null: no in-app preview for this type, the file is offered for download. */
  viewerType: viewerType | null = null;

  constructor() {
    const data = this.data;

    this.viewerType = this.getViewerType(data.mimeType);
  }
  private getViewerType(mimeType: string): viewerType | null {
    switch (mimeType) {
      case 'application/pdf':
        return 'pdf';

      case 'application/vnd.openxmlformats-officedocument.wordprocessingml.document':
      case 'application/msword':
        // No Google viewer: it received the address and the name of a
        // private document it cannot open anyway (the API needs the session).
        return null;

      case 'image/png':
      case 'image/jpeg':
      case 'image/gif':
        return 'url';

      default:
        return 'url';
    }
  }
}
