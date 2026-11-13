import { ChangeDetectionStrategy, Component, computed, effect, inject, input, signal } from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { ChatFilesService } from '../chat-files.service';
import { ChatAttachment } from '../chat.models';

/** Pixels asked for a picture shown in a bubble or in the gallery. */
const THUMB_SIZE = 480;

export type ChatMediaKind = 'image' | 'video' | 'audio' | 'file';

/** What an attachment is, from its media type. */
export function mediaKind(attachment: Pick<ChatAttachment, 'type'>): ChatMediaKind {
  const family = (attachment.type ?? '').split('/')[0];
  return family === 'image' || family === 'video' || family === 'audio' ? family : 'file';
}

/**
 * The picture of an attachment: the image itself once read from the chat
 * bucket, an icon meanwhile and for what is not an image.
 */
@Component({
  selector: 'vex-chat-thumb',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatIconModule],
  template: `
    @if (url(); as source) {
      <img [src]="source" [alt]="attachment().name" loading="lazy" />
    } @else {
      <mat-icon [svgIcon]="icon()"></mat-icon>
    }
  `,
  host: { class: 'chat-thumb' }
})
export class ChatThumbComponent {
  private readonly files = inject(ChatFilesService);

  readonly attachment = input.required<ChatAttachment>();

  protected readonly url = signal<string | null>(null);
  protected readonly icon = computed(() => {
    switch (mediaKind(this.attachment())) {
      case 'image':
        return 'mat:image';
      case 'video':
        return 'mat:movie';
      case 'audio':
        return 'mat:audiotrack';
      default:
        return 'mat:description';
    }
  });

  constructor() {
    effect(() => {
      const attachment = this.attachment();
      this.url.set(null);
      if (mediaKind(attachment) === 'image') {
        void this.files.objectUrl(attachment.path, THUMB_SIZE).then((url) => {
          if (this.attachment().path === attachment.path) {
            this.url.set(url);
          }
        });
      }
    });
  }
}
