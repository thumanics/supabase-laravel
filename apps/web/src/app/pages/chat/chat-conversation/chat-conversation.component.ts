import { DatePipe } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  Injector,
  computed,
  effect,
  inject,
  signal,
  untracked,
  viewChild
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule } from '@angular/material/menu';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { ActivatedRoute, Router } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ConfirmDialogComponent } from '../../ui/confirm-dialog-component/confirm-dialog-component.component';
import { ChatOfflineService } from '../../../core/offline/chat-offline.service';
import { ChatApiService } from '../chat-api.service';
import { ChatComposerComponent, ChatComposerSubmit } from '../chat-composer/chat-composer.component';
import { ChatChannelDialogComponent } from '../chat-dialogs/chat-channel-dialog.component';
import { ChatFilesService } from '../chat-files.service';
import { ChatMediaDialogComponent } from '../chat-media/chat-media-dialog.component';
import { openMediaViewer } from '../chat-media/chat-media-viewer.component';
import { mediaKind } from '../chat-media/chat-thumb.component';
import { ChatMessageComponent } from '../chat-message/chat-message.component';
import { ChatStore } from '../chat-store.service';
import { ChatAttachment, ChatChannel, ChatMessage, ChatQuote, channelTitle, initials, profileName } from '../chat.models';

/** Bubbles of one author closer than this belong to the same group. */
const GROUP_GAP_MS = 5 * 60_000;

interface MessageRow {
  message: ChatMessage;
  /** First bubble of its group. */
  first: boolean;
  /** Last bubble of its group (avatar, time and ticks go there). */
  last: boolean;
  /** Set when a new day starts with this message. */
  day: string | null;
}

/**
 * The right side of the Vex chat template: header of the conversation, the
 * thread of messages and the message box, wired to the ChatStore.
 */
@Component({
  selector: 'vex-chat-conversation',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    MatButtonModule,
    MatIconModule,
    MatMenuModule,
    MatProgressBarModule,
    MatTooltipModule,
    TranslateModule,
    ChatComposerComponent,
    ChatMessageComponent
  ],
  templateUrl: './chat-conversation.component.html',
  host: { class: 'chat-main' }
})
export class ChatConversationComponent {
  protected readonly store = inject(ChatStore);
  protected readonly offline = inject(ChatOfflineService);
  private readonly api = inject(ChatApiService);
  private readonly files = inject(ChatFilesService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly injector = inject(Injector);

  private readonly scroller = viewChild<ElementRef<HTMLElement>>('scroller');
  private readonly composer = viewChild(ChatComposerComponent);

  protected readonly sending = signal(false);
  protected readonly editing = signal<ChatMessage | null>(null);
  /** The message the next one answers ("Reply" in the menu of a message). */
  protected readonly replyingTo = signal<ChatMessage | null>(null);
  /** The reader went back in the history: the "latest messages" button shows. */
  protected readonly away = signal(false);
  /** Messages that arrived below while the reader was away. */
  protected readonly fresh = signal(0);

  protected readonly channel = this.store.active;
  /** The messages with their place in a group of bubbles and the days that begin. */
  protected readonly rows = computed<MessageRow[]>(() => {
    const messages = this.store.messages();
    return messages.map((message, index) => {
      const before = messages[index - 1];
      const after = messages[index + 1];
      const time = (value: string | null): number => (value ? new Date(value).getTime() : Date.now());
      const day = (value: string | null): string => new Date(time(value)).toDateString();
      const joins = (a: ChatMessage, b: ChatMessage): boolean =>
        a.user_id === b.user_id &&
        day(a.created_at) === day(b.created_at) &&
        Math.abs(time(b.created_at) - time(a.created_at)) <= GROUP_GAP_MS;
      return {
        message,
        first: !before || !joins(before, message),
        last: !after || !joins(message, after),
        day: !before || day(before.created_at) !== day(message.created_at) ? (message.created_at ?? new Date().toISOString()) : null
      };
    });
  });
  protected readonly title = computed(() => channelTitle(this.channel()));
  protected readonly avatar = computed(() => initials(this.title()));
  protected readonly viewerId = computed(() => this.store.userId());
  protected readonly staff = computed(() => ['owner', 'moderator'].includes(this.channel()?.role ?? ''));
  protected readonly peerOnline = computed(() => {
    const peer = this.channel()?.peer;
    return !!peer && this.store.online().has(peer.id);
  });
  protected readonly typingText = computed(() => {
    const names = this.store.typingNames();
    if (names.length === 0) {
      return '';
    }
    return names.length === 1
      ? this.translate.instant('chat.typing.one', { name: names[0] })
      : this.translate.instant('chat.typing.many', { count: names.length });
  });

  constructor() {
    this.route.paramMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((params) => {
      this.editing.set(null);
      this.replyingTo.set(null);
      void this.store.open(params.get('channelId'));
    });
    this.destroyRef.onDestroy(() => void this.store.open(null));

    // A new last message: follow it, unless the reader went back in the history.
    let lastId: string | null = null;
    effect(() => {
      const messages = this.store.messages();
      const last = messages.length > 0 ? messages[messages.length - 1].id : null;
      if (last !== lastId) {
        const initial = lastId === null;
        lastId = last;
        untracked(() => {
          const newest = messages[messages.length - 1];
          if (!initial && this.away() && newest && newest.user_id !== this.viewerId()) {
            this.fresh.update((count) => count + 1);
          }
          this.followBottom(initial);
        });
      }
    });

    // A search result, a pinned message: show it where it is in the conversation.
    effect(() => {
      const focus = this.store.focus();
      if (focus) {
        untracked(() => void this.reveal(focus.id));
      }
    });
  }

  // ---- Messages ------------------------------------------------------------

  protected async submit(event: ChatComposerSubmit): Promise<void> {
    const channel = this.channel();
    if (!channel) {
      return;
    }
    this.sending.set(true);

    const editing = this.editing();
    let failure: string | null = null;

    if (editing) {
      failure = (await this.store.edit(editing, event.body))?.message ?? null;
    } else {
      const upload = await this.files.upload(channel.id, event.files);
      failure = upload.error;
      if (failure === null) {
        failure =
          (
            await this.store.send({
              body: event.body === '' ? null : event.body,
              attachments: upload.attachments,
              mentions: event.mentions,
              ...(this.replyingTo() ? { reply_to_id: this.replyingTo()?.id } : {})
            })
          )?.message ?? null;
      }
    }

    this.sending.set(false);
    if (failure !== null) {
      this.notify('chat.errors.send', failure);
      return;
    }
    this.editing.set(null);
    this.replyingTo.set(null);
    this.composer()?.reset();
    this.followBottom(true);
  }

  /** What a message quotes: what the API sent, else the message itself if it is loaded. */
  protected quoteOf(message: ChatMessage): ChatQuote | null {
    if (!message.reply_to_id) {
      return null;
    }
    if (message.reply_to) {
      return message.reply_to;
    }
    const source = this.store.messages().find((candidate) => candidate.id === message.reply_to_id);
    return source ? this.asQuote(source) : null;
  }

  protected asQuote(message: ChatMessage): ChatQuote {
    const deleted = message.deleted_at !== null;
    return {
      id: message.id,
      user_id: message.user_id,
      author: message.author,
      body: deleted ? null : message.body,
      has_attachments: !deleted && message.attachments.length > 0,
      deleted
    };
  }

  protected nameOf(quote: ChatQuote): string {
    return profileName(quote.author);
  }

  protected startReply(message: ChatMessage): void {
    this.editing.set(null);
    this.replyingTo.set(message);
    this.composer()?.focus();
  }

  // ---- Pins and media: shown over the conversation, never in a side panel ----

  /** What the pinned banner and the pinned list say of a message. */
  protected pinText(message: ChatMessage): string {
    return message.body || message.attachments[0]?.name || this.translate.instant('chat.list.attachment');
  }

  protected pinAuthor(message: ChatMessage): string {
    return profileName(message.author);
  }

  protected canUnpin(message: ChatMessage): boolean {
    return this.staff() || (this.channel()?.type === 'direct' && message.user_id === this.viewerId());
  }

  /** Opens an image, a video or a sound among the media of the conversation. */
  protected view(attachment: ChatAttachment): void {
    const media = this.store
      .messages()
      .filter((message) => message.deleted_at === null)
      .flatMap((message) => message.attachments)
      .filter((item) => mediaKind(item) !== 'file');
    openMediaViewer(this.dialog, media, attachment);
  }

  protected openGallery(): void {
    this.dialog.open(ChatMediaDialogComponent, { width: '640px', maxWidth: '96vw', injector: this.injector, autoFocus: false });
  }

  protected async react(message: ChatMessage, emoji: string): Promise<void> {
    this.report(await this.store.react(message, emoji));
  }

  protected async pin(message: ChatMessage, pinned: boolean): Promise<void> {
    this.report(await this.store.pin(message, pinned));
  }

  protected async remove(message: ChatMessage): Promise<void> {
    if (await this.confirm('chat.message.delete_confirm')) {
      this.report(await this.store.remove(message));
    }
  }

  protected async download(attachment: ChatAttachment): Promise<void> {
    const failure = await this.files.download(attachment);
    if (failure !== null) {
      this.notify('chat.errors.download', failure);
    }
  }

  /** Phone: the header opens the list of conversations. */
  protected openDrawer(): void {
    this.store.drawerOpen.set(true);
  }

  protected toBottom(): void {
    const element = this.scroller()?.nativeElement;
    element?.scrollTo({ top: element.scrollHeight, behavior: 'smooth' });
  }

  /** Scrolls to a message and flashes it, loading the older pages it may be in. */
  private async reveal(id: string): Promise<void> {
    for (let attempt = 0; attempt < 30; attempt++) {
      const target = this.scroller()?.nativeElement.querySelector<HTMLElement>(`[data-message-id="${id}"]`);
      if (target) {
        target.scrollIntoView({ block: 'center', behavior: 'smooth' });
        target.classList.remove('chat-message--flash');
        void target.offsetWidth;
        target.classList.add('chat-message--flash');
        return;
      }
      if (!this.store.messages().some((message) => message.id === id)) {
        if (!this.store.hasMore()) {
          break;
        }
        await this.store.loadOlder();
      }
      await new Promise((resolve) => setTimeout(resolve));
    }
    this.notify('chat.nav.not_found');
  }

  protected onScroll(): void {
    const element = this.scroller()?.nativeElement;
    if (element) {
      const away = element.scrollHeight - element.scrollTop - element.clientHeight > 240;
      this.away.set(away);
      if (!away) {
        this.fresh.set(0);
      }
    }
    if (element && element.scrollTop < 80 && this.store.hasMore() && !this.store.loadingMessages()) {
      const before = element.scrollHeight;
      void this.store.loadOlder().then(() => {
        // Keep the message the reader was looking at where it was.
        queueMicrotask(() => (element.scrollTop += element.scrollHeight - before));
      });
    }
  }

  // ---- Channel actions -----------------------------------------------------

  protected async join(channel: ChatChannel): Promise<void> {
    const { error } = await this.api.join(channel.id);
    if (error) {
      this.notify('chat.errors.generic', error.message);
      return;
    }
    await this.store.loadChannels();
    this.store.activeId.set(null);
    await this.store.open(channel.id);
  }

  protected async leave(channel: ChatChannel): Promise<void> {
    if (!(await this.confirm('chat.channel.leave_confirm'))) {
      return;
    }
    const { error } = await this.api.leave(channel.id);
    if (error) {
      this.notify(error.status === 409 ? 'chat.errors.last_owner' : 'chat.errors.generic', error.status === 409 ? '' : error.message);
      return;
    }
    this.store.removeChannel(channel.id);
    void this.router.navigate(['../'], { relativeTo: this.route });
  }

  protected async destroy(channel: ChatChannel): Promise<void> {
    if (!(await this.confirm('chat.channel.delete_confirm'))) {
      return;
    }
    const { error } = await this.api.deleteChannel(channel.id);
    if (error) {
      this.notify('chat.errors.generic', error.message);
      return;
    }
    this.store.removeChannel(channel.id);
    void this.router.navigate(['../'], { relativeTo: this.route });
  }

  protected async settings(channel: ChatChannel): Promise<void> {
    const updated = await firstValueFrom(
      this.dialog.open<ChatChannelDialogComponent, ChatChannel, ChatChannel>(ChatChannelDialogComponent, { data: channel, width: '480px' }).afterClosed()
    );
    if (updated) {
      this.store.upsertChannel(updated);
    }
  }

  // ---- Helpers -------------------------------------------------------------

  private followBottom(force: boolean): void {
    const element = this.scroller()?.nativeElement;
    if (!element) {
      return;
    }
    const nearBottom = element.scrollHeight - element.scrollTop - element.clientHeight < 160;
    if (force || nearBottom) {
      queueMicrotask(() => (element.scrollTop = element.scrollHeight));
    }
  }

  private async confirm(messageKey: string): Promise<boolean> {
    const result = await firstValueFrom(
      this.dialog.open(ConfirmDialogComponent, { data: { message: this.translate.instant(messageKey) }, width: '420px' }).afterClosed()
    );
    return result === true;
  }

  private report(error: { message: string } | null): void {
    if (error) {
      this.notify('chat.errors.generic', error.message);
    }
  }

  private notify(key: string, detail = ''): void {
    this.snackbar.open(`${this.translate.instant(key)} ${detail}`.trim(), undefined, { duration: 5000 });
  }
}
