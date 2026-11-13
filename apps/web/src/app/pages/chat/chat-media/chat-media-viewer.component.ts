import { ChangeDetectionStrategy, Component, computed, effect, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialog, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { TranslateModule } from '@ngx-translate/core';
import { ChatFilesService } from '../chat-files.service';
import { ChatAttachment } from '../chat.models';
import { mediaKind } from './chat-thumb.component';

export interface ChatMediaViewerData {
  items: ChatAttachment[];
  index: number;
}

/** Opens the viewer on one attachment among the media of a conversation. */
export function openMediaViewer(dialog: MatDialog, items: ChatAttachment[], attachment: ChatAttachment): void {
  const index = Math.max(
    0,
    items.findIndex((item) => item.path === attachment.path)
  );
  dialog.open<ChatMediaViewerComponent, ChatMediaViewerData>(ChatMediaViewerComponent, {
    data: { items: items.length > 0 ? items : [attachment], index },
    panelClass: 'chat-viewer-panel',
    backdropClass: 'chat-viewer-backdrop',
    maxWidth: '96vw',
    maxHeight: '96vh'
  });
}

/**
 * Shows an image, a video or a sound over the conversation, with the
 * previous and the next one a key away: nothing to scroll, no side panel.
 */
@Component({
  selector: 'vex-chat-media-viewer',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatDialogModule, MatIconModule, MatProgressSpinnerModule, TranslateModule],
  template: `
    <header class="chat-viewer__bar">
      <span class="min-w-0 flex-1 truncate" data-testid="viewer-name">{{ current().name }}</span>
      <span class="flex-none text-xs opacity-70">{{ index() + 1 }} / {{ data.items.length }}</span>
      <button mat-icon-button type="button" (click)="download()" [attr.aria-label]="'chat.media.download' | translate" data-testid="viewer-download">
        <mat-icon svgIcon="mat:download"></mat-icon>
      </button>
      <button mat-icon-button type="button" (click)="dialogRef.close()" [attr.aria-label]="'global.close' | translate" data-testid="viewer-close">
        <mat-icon svgIcon="mat:close"></mat-icon>
      </button>
    </header>

    <div class="chat-viewer__stage">
      @if (data.items.length > 1) {
        <button
          mat-icon-button
          type="button"
          class="chat-viewer__nav chat-viewer__nav--prev"
          [disabled]="index() === 0"
          (click)="step(-1)"
          [attr.aria-label]="'chat.media.previous' | translate"
          data-testid="viewer-prev">
          <mat-icon svgIcon="mat:chevron_left"></mat-icon>
        </button>
      }

      @if (url(); as source) {
        @switch (kind()) {
          @case ('image') {
            <img [src]="source" [alt]="current().name" data-testid="viewer-image" />
          }
          @case ('video') {
            <video [src]="source" controls autoplay></video>
          }
          @case ('audio') {
            <audio [src]="source" controls autoplay></audio>
          }
        }
      } @else if (failed()) {
        <p class="opacity-80">{{ 'chat.errors.download' | translate }}</p>
      } @else {
        <mat-spinner diameter="36"></mat-spinner>
      }

      @if (data.items.length > 1) {
        <button
          mat-icon-button
          type="button"
          class="chat-viewer__nav chat-viewer__nav--next"
          [disabled]="index() >= data.items.length - 1"
          (click)="step(1)"
          [attr.aria-label]="'chat.media.next' | translate"
          data-testid="viewer-next">
          <mat-icon svgIcon="mat:chevron_right"></mat-icon>
        </button>
      }
    </div>
  `,
  host: {
    class: 'chat-viewer',
    '(document:keydown.arrowLeft)': 'step(-1)',
    '(document:keydown.arrowRight)': 'step(1)'
  }
})
export class ChatMediaViewerComponent {
  protected readonly data = inject<ChatMediaViewerData>(MAT_DIALOG_DATA);
  protected readonly dialogRef = inject<MatDialogRef<ChatMediaViewerComponent>>(MatDialogRef);
  private readonly files = inject(ChatFilesService);

  protected readonly index = signal(this.data.index);
  protected readonly current = computed(() => this.data.items[this.index()]);
  protected readonly kind = computed(() => mediaKind(this.current()));
  protected readonly url = signal<string | null>(null);
  protected readonly failed = signal(false);

  constructor() {
    effect(() => {
      const attachment = this.current();
      this.url.set(null);
      this.failed.set(false);
      void this.files.objectUrl(attachment.path).then((url) => {
        if (this.current().path === attachment.path) {
          this.url.set(url);
          this.failed.set(url === null);
        }
      });
    });
  }

  protected step(delta: number): void {
    const next = this.index() + delta;
    if (next >= 0 && next < this.data.items.length) {
      this.index.set(next);
    }
  }

  protected download(): void {
    void this.files.download(this.current());
  }
}
