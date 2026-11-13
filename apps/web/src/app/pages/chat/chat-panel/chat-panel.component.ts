import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, effect, inject, signal, untracked, viewChild } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatMenuModule } from '@angular/material/menu';
import { MatSnackBar } from '@angular/material/snack-bar';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { ChatApiService } from '../chat-api.service';
import { ChatComposerComponent, ChatComposerSubmit } from '../chat-composer/chat-composer.component';
import { ChatPeopleDialogComponent, ChatPeopleDialogData } from '../chat-dialogs/chat-people-dialog.component';
import { ChatFilesService } from '../chat-files.service';
import { ChatMessageComponent } from '../chat-message/chat-message.component';
import { ChatStore } from '../chat-store.service';
import { FileSizePipe } from '../../studio/storage/file-size.pipe';
import { CHAT_ROLES, ChatAttachment, ChatMember, ChatMessage, ChatProfile, ChatRole, initials, profileName } from '../chat.models';

/**
 * Right panel of the chat: the thread of a message, the pinned messages,
 * the search, or the members of the channel with their roles.
 */
@Component({
  selector: 'vex-chat-panel',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    DatePipe,
    FileSizePipe,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatMenuModule,
    TranslateModule,
    ChatComposerComponent,
    ChatMessageComponent
  ],
  templateUrl: './chat-panel.component.html',
  host: { class: 'chat-panel' }
})
export class ChatPanelComponent {
  protected readonly store = inject(ChatStore);
  private readonly api = inject(ChatApiService);
  private readonly files = inject(ChatFilesService);
  private readonly dialog = inject(MatDialog);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  private readonly composer = viewChild(ChatComposerComponent);

  protected readonly roles = CHAT_ROLES;
  protected readonly viewerId = computed(() => this.store.userId());
  protected readonly role = computed(() => this.store.active()?.role ?? null);
  protected readonly staff = computed(() => ['owner', 'moderator'].includes(this.role() ?? ''));
  protected readonly isDirect = computed(() => this.store.active()?.type === 'direct');

  protected readonly pins = signal<ChatMessage[]>([]);
  protected readonly results = signal<ChatMessage[] | null>(null);
  protected readonly searching = signal(false);
  protected readonly sending = signal(false);
  protected readonly term = new FormControl('', { nonNullable: true });

  // ---- Media, docs and links of the conversation ---------------------------

  protected readonly mediaTabs = ['media', 'docs', 'links'] as const;
  protected readonly mediaTab = signal<'media' | 'docs' | 'links'>('media');

  /** Attachments of the loaded messages, newest first. */
  private readonly attachments = computed(() =>
    [...this.store.messages()]
      .reverse()
      .filter((message) => message.deleted_at == null)
      .flatMap((message) => message.attachments.map((attachment) => ({ attachment, at: message.created_at })))
  );
  protected readonly mediaFiles = computed(() =>
    this.attachments().filter(({ attachment }) => /^(image|video|audio)\//.test(attachment.type))
  );
  protected readonly docFiles = computed(() =>
    this.attachments().filter(({ attachment }) => !/^(image|video|audio)\//.test(attachment.type))
  );
  /** Web addresses written in the messages (http and https only). */
  protected readonly links = computed(() =>
    [...this.store.messages()]
      .reverse()
      .filter((message) => message.deleted_at == null)
      .flatMap((message) =>
        ((message.body ?? '').match(/https?:\/\/[^\s<>"')]+/g) ?? []).map((url) => ({ url, at: message.created_at }))
      )
  );

  protected mediaIcon(attachment: ChatAttachment): string {
    if (attachment.type.startsWith('video/')) {
      return 'mat:movie';
    }
    return attachment.type.startsWith('audio/') ? 'mat:audiotrack' : 'mat:image';
  }

  protected host(url: string): string {
    try {
      return new URL(url).host;
    } catch {
      return url;
    }
  }

  constructor() {
    // Opening the pins lists them; a pin or unpin elsewhere refreshes the list.
    effect(() => {
      const panel = this.store.panel();
      this.store.messages();
      if (panel === 'pins') {
        untracked(() => void this.loadPins());
      }
      if (panel !== 'search') {
        untracked(() => {
          this.results.set(null);
          this.term.setValue('');
        });
      }
    });
  }

  protected nameOf(member: ChatMember | ChatProfile): string {
    return profileName(member);
  }

  protected avatar(member: ChatMember): string {
    return initials(profileName(member));
  }

  protected isOnline(member: ChatMember): boolean {
    return this.store.online().has(member.user_id);
  }

  // ---- Thread --------------------------------------------------------------

  protected async reply(event: ChatComposerSubmit): Promise<void> {
    const root = this.store.threadRoot();
    if (!root) {
      return;
    }
    this.sending.set(true);
    const upload = await this.files.upload(root.channel_id, event.files);
    const failure =
      upload.error ??
      (
        await this.store.sendReply({
          body: event.body === '' ? null : event.body,
          attachments: upload.attachments,
          mentions: event.mentions
        })
      )?.message ??
      null;
    this.sending.set(false);

    if (failure !== null) {
      this.notify('chat.errors.send', failure);
      return;
    }
    this.composer()?.reset();
  }

  protected async react(message: ChatMessage, emoji: string): Promise<void> {
    this.report(await this.store.react(message, emoji));
  }

  protected async remove(message: ChatMessage): Promise<void> {
    this.report(await this.store.remove(message));
  }

  protected async download(attachment: ChatAttachment): Promise<void> {
    const failure = await this.files.download(attachment);
    if (failure !== null) {
      this.notify('chat.errors.download', failure);
    }
  }

  // ---- Pins and search -----------------------------------------------------

  private async loadPins(): Promise<void> {
    const channelId = this.store.activeId();
    if (channelId === null) {
      return;
    }
    const { data } = await this.api.pins(channelId);
    if (data && this.store.activeId() === channelId) {
      this.pins.set(data);
    }
  }

  protected async search(): Promise<void> {
    const channelId = this.store.activeId();
    const term = this.term.value.trim();
    if (channelId === null || term.length < 2) {
      return;
    }
    this.searching.set(true);
    const { data, error } = await this.api.search(term, channelId);
    this.searching.set(false);
    this.results.set(data ?? []);
    this.store.setHits(data ?? []);
    this.report(error);
  }

  // ---- Members -------------------------------------------------------------

  protected async invite(): Promise<void> {
    const channelId = this.store.activeId();
    if (channelId === null) {
      return;
    }
    const picked = await firstValueFrom(
      this.dialog
        .open<ChatPeopleDialogComponent, ChatPeopleDialogData, ChatProfile[]>(ChatPeopleDialogComponent, {
          width: '440px',
          data: {
            title: this.translate.instant('chat.members.invite'),
            confirmLabel: this.translate.instant('chat.members.invite_confirm'),
            multiple: true,
            exclude: this.store.members().map((member) => member.user_id)
          }
        })
        .afterClosed()
    );
    if (!picked || picked.length === 0) {
      return;
    }
    const { error } = await this.api.addMembers(
      channelId,
      picked.map((person) => person.id)
    );
    this.report(error);
    await this.store.loadMembers();
  }

  protected async setRole(member: ChatMember, role: ChatRole): Promise<void> {
    const channelId = this.store.activeId();
    if (channelId === null || member.role === role) {
      return;
    }
    const { error } = await this.api.setRole(channelId, member.user_id, role);
    this.report(error);
    await this.store.loadMembers();
  }

  protected async exclude(member: ChatMember): Promise<void> {
    const channelId = this.store.activeId();
    if (channelId === null) {
      return;
    }
    const { error } = await this.api.removeMember(channelId, member.user_id);
    this.report(error);
    await this.store.loadMembers();
  }

  /** Owners remove anybody else; moderators remove plain members. */
  protected canExclude(member: ChatMember): boolean {
    if (this.isDirect() || member.user_id === this.viewerId()) {
      return false;
    }
    return this.role() === 'owner' || (this.role() === 'moderator' && member.role === 'member');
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
