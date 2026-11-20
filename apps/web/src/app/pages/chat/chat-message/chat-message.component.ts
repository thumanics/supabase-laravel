import { DatePipe } from '@angular/common';
import { Clipboard } from '@angular/cdk/clipboard';
import { ChangeDetectionStrategy, Component, computed, inject, input, output, viewChild } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule, MatMenuTrigger } from '@angular/material/menu';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { FileSizePipe } from '../../studio/storage/file-size.pipe';
import { ChatThumbComponent, mediaKind } from '../chat-media/chat-thumb.component';
import { ChatAttachment, ChatMessage, ChatQuote, initials, profileName } from '../chat.models';

/** Emoji offered by the quick picker (any emoji is accepted by the API). */
export const QUICK_REACTIONS = ['👍', '❤️', '😂', '🎉', '😮', '😢', '🙏', '👀'] as const;

/** Only pictographs, skin tones, joiners, variation selectors and spaces. */
const EMOJI_ONLY = /^(?:\p{Extended_Pictographic}|\p{Emoji_Modifier}|‍|️|\s)+$/u;

interface ReactionChip {
  emoji: string;
  count: number;
  mine: boolean;
}

/**
 * One message, from the bubbles of the Vex chat template: avatar, author
 * and time, text, attachments, reactions, and the actions the viewer may
 * take. The body is interpolated as text (line breaks kept by CSS), never
 * bound as HTML.
 */
@Component({
  selector: 'vex-chat-message',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, MatButtonModule, MatIconModule, MatMenuModule, MatTooltipModule, TranslateModule, FileSizePipe, ChatThumbComponent],
  templateUrl: './chat-message.component.html',
  host: {
    class: 'chat-message group flex items-end gap-2',
    '[class.chat-message--mine]': 'mine()',
    '[class.chat-message--first]': 'first()',
    '[class.chat-message--last]': 'last()',
    '[attr.data-message-id]': 'message().id'
  }
})
export class ChatMessageComponent {
  readonly message = input.required<ChatMessage>();
  /** Id of the viewer. */
  readonly viewerId = input<number | null>(null);
  /** The viewer is owner or moderator of the channel. */
  readonly staff = input(false);
  /** Whether "reply in thread" is offered (not inside a thread). */
  readonly threads = input(true);
  /** Read-only rendering (pins, search results). */
  readonly readonly = input(false);

  /** A direct conversation has no staff: each account pins its own messages. */
  readonly direct = input(false);
  /** First bubble of a group (same author, close in time): shows the author's name. */
  readonly first = input(true);
  /** Last bubble of a group: shows the author's avatar and the time line, and squares one corner. */
  readonly last = input(true);
  /** The message this one answers, when it quotes one. */
  readonly quoted = input<ChatQuote | null>(null);

  /** "Retry" / "Delete" on a message that was not sent (the id of its entry in the queue). */
  readonly retryEntry = output<string>();
  readonly discardEntry = output<string>();

  readonly react = output<string>();
  /** "Reply": quote this message in the next one. */
  readonly quote = output<void>();
  /** The quote was clicked: show the quoted message. */
  readonly jump = output<string>();
  readonly reply = output<void>();
  readonly edit = output<void>();
  readonly remove = output<void>();
  readonly pin = output<boolean>();
  readonly download = output<ChatAttachment>();
  /** An image, a video or a sound was clicked: show it over the conversation. */
  readonly view = output<ChatAttachment>();

  private readonly menuTrigger = viewChild('menuTrigger', { read: MatMenuTrigger });

  private readonly clipboard = inject(Clipboard);
  private readonly translate = inject(TranslateService);

  /** The row of reactions at the top of the message menu. */
  protected readonly menuReactions = QUICK_REACTIONS.slice(0, 6);

  protected readonly mine = computed(() => this.viewerId() !== null && this.message().user_id === this.viewerId());
  protected readonly deleted = computed(() => this.message().deleted_at !== null);
  /** Why a message was not sent: what the server said, in the words of the person when the reason is a known one. */
  protected readonly failure = computed(() => {
    const local = this.message().local;
    if (local === undefined || local.state !== 'failed') {
      return '';
    }
    const key = `chat.offline.reason.${local.code ?? ''}`;
    const known = this.translate.instant(key);
    return known !== key ? known : (local.error ?? '');
  });
  protected readonly authorName = computed(() => profileName(this.message().author));
  protected readonly avatar = computed(() => initials(this.authorName()));
  protected readonly media = computed(() => this.message().attachments.filter((attachment) => mediaKind(attachment) !== 'file'));
  protected readonly documents = computed(() => this.message().attachments.filter((attachment) => mediaKind(attachment) === 'file'));
  /** A few emoji and nothing else: shown large, without a bubble. */
  protected readonly emojiOnly = computed(() => {
    const message = this.message();
    const body = (message.body ?? '').trim();
    return (
      message.deleted_at === null &&
      message.attachments.length === 0 &&
      !message.reply_to_id &&
      body !== '' &&
      body.length <= 24 &&
      EMOJI_ONLY.test(body) &&
      (body.match(/\p{Extended_Pictographic}/gu) ?? []).length <= 5
    );
  });
  protected readonly canEdit = computed(() => this.mine() && !this.deleted());
  protected readonly canRemove = computed(() => (this.mine() || this.staff()) && !this.deleted());
  protected readonly canPin = computed(() => (this.staff() || (this.direct() && this.mine())) && !this.deleted());

  protected readonly reactions = computed<ReactionChip[]>(() => {
    const viewer = this.viewerId();
    return Object.entries(this.message().reactions ?? {})
      .filter(([, users]) => Array.isArray(users) && users.length > 0)
      .map(([emoji, users]) => ({ emoji, count: users.length, mine: viewer !== null && users.includes(viewer) }));
  });

  protected quotedName(quote: ChatQuote): string {
    return profileName(quote.author);
  }

  protected copy(): void {
    this.clipboard.copy(this.message().body ?? '');
  }

  /** Right click on a bubble: the same menu as its chevron. */
  protected openMenu(event: Event): void {
    const trigger = this.menuTrigger();
    if (trigger) {
      event.preventDefault();
      trigger.openMenu();
    }
  }
}
