import { Component, EventEmitter, Input, Output } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatExpansionModule } from '@angular/material/expansion';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule } from '@ngx-translate/core';

export interface DocumentFile {
  name: string;
  size: number; // in bytes
  url?: string; // for direct link
  raw?: any; // original file object
  human_readable_size?: string; // pre-formatted size string
}

export interface DocumentCollection {
  key: string;
  label: string; // translation key
  icon: string;
  files: DocumentFile[];
}

@Component({
  selector: 'app-document-expansion',
  standalone: true,
  imports: [
    CommonModule,
    MatExpansionModule,
    MatIconModule,
    MatButtonModule,
    MatCardModule,
    MatTooltipModule,
    TranslateModule
  ],
  templateUrl: './document-expansion.component.html',
  styleUrls: ['./document-expansion.component.scss']
})
export class DocumentExpansionComponent {
  @Input() collections: DocumentCollection[] = [];
  @Input() allowDelete = false;

  @Output() preview = new EventEmitter<DocumentFile>();
  @Output() delete = new EventEmitter<{
    collectionKey: string;
    index: number;
    file: DocumentFile;
  }>();

  formatFileSize(bytes: number): string {
    if (bytes === 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
  }

  onPreview(file: DocumentFile, event: Event): void {
    event.stopPropagation();
    if (file.url) {
      window.open(file.url, '_blank');
    } else {
      this.preview.emit(file);
    }
  }

  onDelete(
    collectionKey: string,
    index: number,
    file: DocumentFile,
    event: Event
  ): void {
    event.stopPropagation();
    this.delete.emit({ collectionKey, index, file });
  }
}
