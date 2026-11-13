import { CdkTextareaAutosize } from '@angular/cdk/text-field';
import { ChangeDetectionStrategy, Component, ElementRef, computed, effect, input, output, signal, viewChild } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatMenuModule } from '@angular/material/menu';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule } from '@ngx-translate/core';
import { FileSizePipe } from '../../studio/storage/file-size.pipe';
import { QUICK_REACTIONS } from '../chat-message/chat-message.component';
import { ChatMember, ChatMessage, profileName } from '../chat.models';

export interface ChatComposerSubmit {
  body: string;
  files: File[];
  /** Ids of the members whose `@Name` is still in the text. */
  mentions: number[];
}

/** `@` followed by the beginning of a name, at the end of what is typed before the caret. */
const MENTION_QUERY = /(?:^|\s)@([\p{L}\p{N}_.-]{0,30})$/u;

export const MAX_FILES = 5;
export const MAX_FILE_SIZE = 10 * 1024 * 1024;

/**
 * The message box of the Vex chat template: attach files, type, send.
 * Enter sends, Shift+Enter breaks the line. Typing `@` offers the members
 * of the channel; a picked name becomes a mention. In edit mode the box
 * holds the text of the message being edited.
 */
@Component({
  selector: 'vex-chat-composer',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    CdkTextareaAutosize,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    MatMenuModule,
    MatTooltipModule,
    TranslateModule,
    FileSizePipe
  ],
  templateUrl: './chat-composer.component.html'
})
export class ChatComposerComponent {
  /** Members that can be mentioned. */
  readonly members = input<ChatMember[]>([]);
  readonly viewerId = input<number | null>(null);
  readonly placeholder = input('');
  readonly busy = input(false);
  readonly attachments = input(true);
  /** The message being edited, if any. */
  readonly editing = input<ChatMessage | null>(null);

  readonly submitted = output<ChatComposerSubmit>();
  readonly typing = output<void>();
  readonly cancelEdit = output<void>();

  protected readonly emojis = QUICK_REACTIONS;
  protected readonly body = new FormControl('', { nonNullable: true });
  protected readonly files = signal<File[]>([]);
  protected readonly fileError = signal<'too_many' | 'too_big' | null>(null);
  protected readonly query = signal<string | null>(null);
  private readonly mentioned = new Map<string, number>();

  private readonly textarea = viewChild<ElementRef<HTMLTextAreaElement>>('textarea');
  private readonly fileInput = viewChild<ElementRef<HTMLInputElement>>('fileInput');

  protected readonly suggestions = computed(() => {
    const query = this.query();
    if (query === null) {
      return [];
    }
    const needle = query.toLowerCase();
    return this.members()
      .filter((member) => member.user_id !== this.viewerId() && profileName(member, '').toLowerCase().includes(needle))
      .slice(0, 6);
  });

  constructor() {
    effect(() => {
      const editing = this.editing();
      this.body.setValue(editing?.body ?? '');
      this.files.set([]);
      this.query.set(null);
      if (editing) {
        queueMicrotask(() => this.textarea()?.nativeElement.focus());
      }
    });
  }

  protected nameOf(member: ChatMember): string {
    return profileName(member);
  }

  protected onInput(): void {
    const element = this.textarea()?.nativeElement;
    const before = element ? this.body.value.slice(0, element.selectionStart ?? this.body.value.length) : this.body.value;
    this.query.set(MENTION_QUERY.exec(before)?.[1] ?? null);
    if (this.body.value.trim() !== '' && this.editing() === null) {
      this.typing.emit();
    }
  }

  protected onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
      if (this.query() !== null) {
        this.query.set(null);
      } else if (this.editing() !== null) {
        this.cancelEdit.emit();
      }
      return;
    }
    if (event.key !== 'Enter' || event.shiftKey || event.isComposing) {
      return;
    }
    event.preventDefault();
    const first = this.suggestions()[0];
    if (first) {
      this.mention(first);
    } else {
      this.submit();
    }
  }

  /** Replaces the `@beginning` being typed with `@Full Name ` and remembers who it is. */
  protected mention(member: ChatMember): void {
    const element = this.textarea()?.nativeElement;
    const value = this.body.value;
    const caret = element?.selectionStart ?? value.length;
    const before = value.slice(0, caret);
    const query = MENTION_QUERY.exec(before)?.[1] ?? '';
    const name = profileName(member);
    const start = before.length - query.length - 1;
    const next = `${value.slice(0, start)}@${name} ${value.slice(caret)}`;

    this.mentioned.set(name, member.user_id);
    this.body.setValue(next);
    this.query.set(null);
    queueMicrotask(() => {
      const position = start + name.length + 2;
      element?.focus();
      element?.setSelectionRange(position, position);
    });
  }

  protected addEmoji(emoji: string): void {
    this.body.setValue(`${this.body.value}${emoji}`);
    this.textarea()?.nativeElement.focus();
  }

  protected pickFiles(): void {
    this.fileInput()?.nativeElement.click();
  }

  protected onFiles(event: Event): void {
    const element = event.target as HTMLInputElement;
    const picked = Array.from(element.files ?? []);
    element.value = '';
    this.fileError.set(null);

    if (picked.some((file) => file.size > MAX_FILE_SIZE)) {
      this.fileError.set('too_big');
    }
    const next = [...this.files(), ...picked.filter((file) => file.size <= MAX_FILE_SIZE)];
    if (next.length > MAX_FILES) {
      this.fileError.set('too_many');
    }
    this.files.set(next.slice(0, MAX_FILES));
  }

  protected removeFile(file: File): void {
    this.files.update((files) => files.filter((candidate) => candidate !== file));
    this.fileError.set(null);
  }

  protected canSubmit(): boolean {
    return !this.busy() && (this.body.value.trim() !== '' || this.files().length > 0);
  }

  protected submit(): void {
    if (!this.canSubmit()) {
      return;
    }
    const body = this.body.value.trim();
    const mentions = [...this.mentioned.entries()].filter(([name]) => body.includes(`@${name}`)).map(([, id]) => id);

    this.submitted.emit({ body, files: this.files(), mentions: [...new Set(mentions)] });
  }

  /** Empties the box once the message is sent (called by the parent). */
  focus(): void {
    queueMicrotask(() => this.textarea()?.nativeElement.focus());
  }

  reset(): void {
    this.body.setValue('');
    this.files.set([]);
    this.fileError.set(null);
    this.query.set(null);
    this.mentioned.clear();
  }
}
