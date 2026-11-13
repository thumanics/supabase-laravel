import { ChangeDetectionStrategy, Component, OnInit, ViewEncapsulation, computed, inject, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { toSignal } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatMenuModule } from '@angular/material/menu';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { ActivatedRoute, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ChatApiService } from './chat-api.service';
import { ChatChannelDialogComponent } from './chat-dialogs/chat-channel-dialog.component';
import { ChatDirectoryDialogComponent } from './chat-dialogs/chat-directory-dialog.component';
import { ChatPeopleDialogComponent, ChatPeopleDialogData } from './chat-dialogs/chat-people-dialog.component';
import { ChatPanelComponent } from './chat-panel/chat-panel.component';
import { ChatStore } from './chat-store.service';
import { ChatChannel, ChatProfile, channelTitle, initials } from './chat.models';

type ChatFilter = 'all' | 'channels' | 'direct';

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

  protected readonly filters: readonly ChatFilter[] = ['all', 'channels', 'direct'];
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
      if ((filter === 'channels' && channel.type === 'direct') || (filter === 'direct' && channel.type !== 'direct')) {
        return false;
      }
      return needle === '' || channelTitle(channel).toLowerCase().includes(needle);
    });
  });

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
