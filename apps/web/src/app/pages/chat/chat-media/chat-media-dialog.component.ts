import { DatePipe, formatDate } from '@angular/common';
import { ChangeDetectionStrategy, Component, LOCALE_ID, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule } from '@ngx-translate/core';
import { FileSizePipe } from '../../studio/storage/file-size.pipe';
import { ChatFilesService } from '../chat-files.service';
import { ChatStore } from '../chat-store.service';
import { ChatAttachment, profileName } from '../chat.models';
import { openMediaViewer } from './chat-media-viewer.component';
import { ChatThumbComponent, mediaKind } from './chat-thumb.component';

type MediaTab = 'media' | 'docs' | 'links';

interface MediaItem {
  attachment: ChatAttachment;
  messageId: string;
  at: string | null;
  author: string;
}

interface LinkItem {
  url: string;
  host: string;
  messageId: string;
  at: string | null;
  author: string;
}

/**
 * Media, documents and links of the open conversation, shown over it (no
 * side panel): pictures by month, a click opens the viewer; a document is
 * downloaded, a link opened; each one can be shown where it was posted.
 * The whole history is read when the dialog opens, not only what is on
 * screen. Opened with the injector of the chat (ChatStore is route-scoped).
 */
@Component({
  selector: 'vex-chat-media-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    FileSizePipe,
    MatButtonModule,
    MatDialogModule,
    MatIconModule,
    MatProgressBarModule,
    MatTooltipModule,
    TranslateModule,
    ChatThumbComponent
  ],
  template: `
    <h2 mat-dialog-title>{{ 'chat.media.title' | translate }}</h2>
    @if (loading()) {
      <mat-progress-bar mode="indeterminate"></mat-progress-bar>
    }
    <mat-dialog-content class="chat-gallery">
      <div class="chat-media-tabs" role="tablist">
        @for (tab of tabs; track tab) {
          <button
            type="button"
            role="tab"
            class="chat-media-tab"
            [class.chat-media-tab--active]="active() === tab"
            [attr.aria-selected]="active() === tab"
            (click)="active.set(tab)"
            [attr.data-testid]="'media-tab-' + tab">
            {{ 'chat.media.' + tab | translate }}
            <span class="chat-media-tab__count">{{ count(tab) }}</span>
          </button>
        }
      </div>

      <div class="chat-gallery__body" data-testid="media-list">
        @switch (active()) {
          @case ('media') {
            @for (group of months(); track group.label) {
              <h3 class="chat-gallery__month">{{ group.label }}</h3>
              <div class="chat-media-grid">
                @for (item of group.items; track item.attachment.path) {
                  <div class="chat-media-tile">
                    <button type="button" class="chat-media-tile__open" (click)="view(item.attachment)" [attr.title]="item.attachment.name" data-testid="media-item">
                      <vex-chat-thumb [attachment]="item.attachment" />
                    </button>
                    <button
                      type="button"
                      class="chat-media-tile__goto"
                      (click)="show(item.messageId)"
                      [attr.aria-label]="'chat.media.show' | translate"
                      [matTooltip]="'chat.media.show' | translate">
                      <mat-icon svgIcon="mat:forum"></mat-icon>
                    </button>
                  </div>
                }
              </div>
            } @empty {
              <p class="sp-muted py-10 text-center">{{ (loading() ? 'chat.media.loading' : 'chat.media.empty_media') | translate }}</p>
            }
          }
          @case ('docs') {
            @for (item of docs(); track item.attachment.path) {
              <div class="chat-gallery__row">
                <button type="button" class="chat-attachment chat-attachment--row" (click)="download(item.attachment)" data-testid="media-item">
                  <span class="chat-attachment__icon">
                    <mat-icon class="text-primary-600" svgIcon="mat:description"></mat-icon>
                  </span>
                  <span class="min-w-0 flex-1 text-left">
                    <span class="block truncate text-sm font-medium">{{ item.attachment.name }}</span>
                    <span class="block truncate text-xs text-secondary">
                      {{ item.attachment.size | fileSize }} · {{ item.author }} · {{ item.at | date: 'mediumDate' }}
                    </span>
                  </span>
                  <mat-icon class="flex-none" svgIcon="mat:download"></mat-icon>
                </button>
                <button mat-icon-button type="button" class="sp-compact flex-none" (click)="show(item.messageId)" [matTooltip]="'chat.media.show' | translate" [attr.aria-label]="'chat.media.show' | translate">
                  <mat-icon svgIcon="mat:forum"></mat-icon>
                </button>
              </div>
            } @empty {
              <p class="sp-muted py-10 text-center">{{ (loading() ? 'chat.media.loading' : 'chat.media.empty_docs') | translate }}</p>
            }
          }
          @case ('links') {
            @for (item of links(); track $index) {
              <div class="chat-gallery__row">
                <a class="chat-attachment chat-attachment--row" [href]="item.url" target="_blank" rel="noopener noreferrer" data-testid="media-item">
                  <span class="chat-attachment__icon">
                    <mat-icon class="text-primary-600" svgIcon="mat:link"></mat-icon>
                  </span>
                  <span class="min-w-0 flex-1 text-left">
                    <span class="block truncate text-sm font-medium">{{ item.host }}</span>
                    <span class="block truncate text-xs text-secondary">{{ item.url }}</span>
                    <span class="block truncate text-xs text-secondary">{{ item.author }} · {{ item.at | date: 'mediumDate' }}</span>
                  </span>
                </a>
                <button mat-icon-button type="button" class="sp-compact flex-none" (click)="show(item.messageId)" [matTooltip]="'chat.media.show' | translate" [attr.aria-label]="'chat.media.show' | translate">
                  <mat-icon svgIcon="mat:forum"></mat-icon>
                </button>
              </div>
            } @empty {
              <p class="sp-muted py-10 text-center">{{ (loading() ? 'chat.media.loading' : 'chat.media.empty_links') | translate }}</p>
            }
          }
        }
      </div>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="dialogRef.close()">{{ 'global.close' | translate }}</button>
    </mat-dialog-actions>
  `
})
export class ChatMediaDialogComponent {
  protected readonly dialogRef = inject<MatDialogRef<ChatMediaDialogComponent>>(MatDialogRef);
  private readonly store = inject(ChatStore);
  private readonly files = inject(ChatFilesService);
  private readonly dialog = inject(MatDialog);
  private readonly locale = inject(LOCALE_ID);

  protected readonly tabs: readonly MediaTab[] = ['media', 'docs', 'links'];
  protected readonly active = signal<MediaTab>('media');
  protected readonly loading = signal(true);

  /** Attachments of the conversation, newest first. */
  private readonly attachments = computed<MediaItem[]>(() =>
    [...this.store.messages()]
      .reverse()
      .filter((message) => message.deleted_at === null)
      .flatMap((message) =>
        message.attachments.map((attachment) => ({
          attachment,
          messageId: message.id,
          at: message.created_at,
          author: profileName(message.author)
        }))
      )
  );
  protected readonly media = computed(() => this.attachments().filter((item) => mediaKind(item.attachment) !== 'file'));
  protected readonly docs = computed(() => this.attachments().filter((item) => mediaKind(item.attachment) === 'file'));
  protected readonly links = computed<LinkItem[]>(() =>
    [...this.store.messages()]
      .reverse()
      .filter((message) => message.deleted_at === null)
      .flatMap((message) =>
        ((message.body ?? '').match(/https?:\/\/[^\s<>"')]+/g) ?? []).map((url) => ({
          url,
          host: hostOf(url),
          messageId: message.id,
          at: message.created_at,
          author: profileName(message.author)
        }))
      )
  );
  /** The media by month, as a photo library shows them. */
  protected readonly months = computed(() => {
    const groups: Array<{ label: string; items: MediaItem[] }> = [];
    for (const item of this.media()) {
      const label = item.at ? formatDate(item.at, 'MMMM yyyy', this.locale) : '—';
      const last = groups[groups.length - 1];
      if (last && last.label === label) {
        last.items.push(item);
      } else {
        groups.push({ label, items: [item] });
      }
    }
    return groups;
  });

  constructor() {
    void this.store.loadWholeHistory().finally(() => this.loading.set(false));
  }

  protected count(tab: MediaTab): number {
    return tab === 'media' ? this.media().length : tab === 'docs' ? this.docs().length : this.links().length;
  }

  protected view(attachment: ChatAttachment): void {
    openMediaViewer(
      this.dialog,
      this.media().map((item) => item.attachment),
      attachment
    );
  }

  protected download(attachment: ChatAttachment): void {
    void this.files.download(attachment);
  }

  /** Closes the gallery and shows the message in the conversation. */
  protected show(messageId: string): void {
    this.dialogRef.close();
    this.store.jumpTo({ id: messageId, parent_id: null });
  }
}

function hostOf(url: string): string {
  try {
    return new URL(url).host;
  } catch {
    return url;
  }
}
