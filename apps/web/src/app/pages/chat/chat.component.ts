import { BreakpointObserver } from '@angular/cdk/layout';
import { formatDate } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  LOCALE_ID,
  OnInit,
  ViewEncapsulation,
  afterRenderEffect,
  computed,
  effect,
  inject,
  signal,
  untracked,
  viewChild
} from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { toSignal } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatSidenavModule } from '@angular/material/sidenav';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatMenuModule } from '@angular/material/menu';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { ActivatedRoute, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom, map } from 'rxjs';
import { ChatApiService } from './chat-api.service';
import { ChatChannelDialogComponent } from './chat-dialogs/chat-channel-dialog.component';
import { ChatDirectoryDialogComponent } from './chat-dialogs/chat-directory-dialog.component';
import { ChatPeopleDialogComponent, ChatPeopleDialogData } from './chat-dialogs/chat-people-dialog.component';
import { ChatPanelComponent } from './chat-panel/chat-panel.component';
import { ChatStore } from './chat-store.service';
import { ChatChannel, ChatProfile, channelTitle, initials } from './chat.models';

type ChatFilter = 'all' | 'channels' | 'direct' | 'unread';

/**
 * The chat screen (`/index/chat`), from the Vex chat template: the list of
 * conversations on the left, the open conversation on the right (child
 * route) and, when asked, a detail panel (thread, pins, search, members).
 * Laid out with the page blocks of the project (`sp-page` / `sp-body`).
 */
@Component({
  selector: 'vex-chat',
  changeDetection: ChangeDetectionStrategy.OnPush,
  // The styles also dress the child components and the dialogs (chat.component.scss).
  encapsulation: ViewEncapsulation.None,
  imports: [
    ReactiveFormsModule,
    RouterLink,
    RouterLinkActive,
    RouterOutlet,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatMenuModule,
    MatProgressBarModule,
    MatSidenavModule,
    TranslateModule,
    ChatPanelComponent
  ],
  templateUrl: './chat.component.html',
  styleUrl: './chat.component.scss'
})
export class ChatComponent implements OnInit {
  protected readonly store = inject(ChatStore);
  private readonly api = inject(ChatApiService);
  private readonly dialog = inject(MatDialog);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly translate = inject(TranslateService);
  private readonly locale = inject(LOCALE_ID);
  private readonly breakpoints = inject(BreakpointObserver);

  /** A phone or a narrow window: the list of conversations is a drawer over the conversation. */
  protected readonly mobile = toSignal(this.breakpoints.observe('(max-width: 959px)').pipe(map((state) => state.matches)), {
    initialValue: this.breakpoints.isMatched('(max-width: 959px)')
  });

  private readonly list = viewChild<ElementRef<HTMLElement>>('list');
  /** channel id → where its row was at the last render. */
  private tops = new Map<string, number>();

  protected readonly filters: readonly ChatFilter[] = ['all', 'channels', 'direct', 'unread'];
  protected readonly filter = signal<ChatFilter>('all');
  protected readonly term = new FormControl('', { nonNullable: true });
  private readonly termValue = toSignal(this.term.valueChanges, { initialValue: '' });

  protected readonly visible = computed(() => {
    const filter = this.filter();
    const needle = this.termValue().trim().toLowerCase();
    return this.store.channels().filter((channel) => {
      if (!channel.is_member) {
        return false;
      }
      if (
        (filter === 'channels' && channel.type === 'direct') ||
        (filter === 'direct' && channel.type !== 'direct') ||
        (filter === 'unread' && channel.unread_count === 0)
      ) {
        return false;
      }
      return needle === '' || channelTitle(channel).toLowerCase().includes(needle);
    });
  });

  constructor() {
    // Wide: the list always shows. Narrow: it shows while no conversation is open, and gives way to the one that is picked.
    effect(() => {
      const narrow = this.mobile();
      const open = this.store.activeId() !== null;
      untracked(() => this.store.drawerOpen.set(!narrow || !open));
    });

    // A conversation that receives a message goes to the top of the list:
    // each row slides from where it was to where it now is (FLIP).
    afterRenderEffect(() => {
      this.visible();
      this.slideRows();
    });
  }

  ngOnInit(): void {
    void this.store.start();
  }

  protected title(channel: ChatChannel): string {
    return channelTitle(channel);
  }

  protected avatar(channel: ChatChannel): string {
    return initials(channelTitle(channel));
  }

  protected isOnline(channel: ChatChannel): boolean {
    return channel.peer !== null && this.store.online().has(channel.peer.id);
  }

  /** The time of the last message today, "Yesterday", or its date. */
  protected when(channel: ChatChannel): string {
    const value = channel.last_message_at ?? channel.last_message?.created_at;
    if (!value) {
      return '';
    }
    const date = new Date(value);
    const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(date).setHours(0, 0, 0, 0)) / 86_400_000);
    if (days <= 0) {
      return formatDate(date, 'HH:mm', this.locale);
    }
    return days === 1 ? this.translate.instant('chat.list.yesterday') : formatDate(date, 'shortDate', this.locale);
  }

  private slideRows(): void {
    const rows = this.list()?.nativeElement.querySelectorAll<HTMLElement>('[data-channel-id]') ?? [];
    const tops = new Map<string, number>();
    rows.forEach((row) => {
      const id = row.dataset['channelId'] ?? '';
      const top = row.offsetTop;
      const before = this.tops.get(id);
      tops.set(id, top);
      if (before !== undefined && before !== top && typeof row.animate === 'function') {
        row.style.zIndex = before > top ? '1' : '';
        row.animate([{ transform: `translateY(${before - top}px)` }, { transform: 'translateY(0)' }], {
          duration: 360,
          easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)'
        });
      }
    });
    this.tops = tops;
  }

  /** "You: …", an attachment, a deleted message, or the text itself. */
  protected preview(channel: ChatChannel): string {
    const last = channel.last_message;
    if (!last) {
      return channel.topic ?? this.translate.instant('chat.list.no_message');
    }
    let text: string;
    if (last.deleted) {
      text = this.translate.instant('chat.message.deleted');
    } else if (last.body) {
      text = last.body;
    } else {
      text = this.translate.instant('chat.list.attachment');
    }
    return last.user_id === this.store.userId() ? `${this.translate.instant('chat.list.you')} ${text}` : text;
  }

  /** A conversation was picked in the list: on a narrow screen the drawer closes over it. */
  protected picked(): void {
    if (this.mobile()) {
      this.store.drawerOpen.set(false);
    }
  }

  protected async newChannel(): Promise<void> {
    const created = await firstValueFrom(
      this.dialog.open<ChatChannelDialogComponent, null, ChatChannel>(ChatChannelDialogComponent, { data: null, width: '480px' }).afterClosed()
    );
    if (created) {
      this.store.upsertChannel(created);
      this.go(created.id);
    }
  }

  protected async newDirect(): Promise<void> {
    const picked = await firstValueFrom(
      this.dialog
        .open<ChatPeopleDialogComponent, ChatPeopleDialogData, ChatProfile[]>(ChatPeopleDialogComponent, {
          width: '440px',
          data: { title: this.translate.instant('chat.list.new_direct'), confirmLabel: '', multiple: false }
        })
        .afterClosed()
    );
    const person = picked?.[0];
    if (!person) {
      return;
    }
    const { data } = await this.api.openDirect(person.id);
    if (data) {
      this.store.upsertChannel(data);
      this.go(data.id);
    }
  }

  protected async browse(): Promise<void> {
    const joined = await firstValueFrom(
      this.dialog.open<ChatDirectoryDialogComponent, null, ChatChannel>(ChatDirectoryDialogComponent, { width: '520px' }).afterClosed()
    );
    if (joined) {
      await this.store.loadChannels();
      this.go(joined.id);
    }
  }

  private go(channelId: string): void {
    void this.router.navigate([channelId], { relativeTo: this.route });
  }
}
