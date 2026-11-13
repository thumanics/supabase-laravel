import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { ChatApiService } from '../chat-api.service';
import { AVATAR_MAX_SIZE, AVATAR_TYPES, ChatFilesService } from '../chat-files.service';
import { ChatChannel } from '../chat.models';

/** Same rule as the API (StoreChannelRequest::NAME_PATTERN). */
export const CHANNEL_NAME_PATTERN = /^[\p{L}\p{N}][\p{L}\p{N} _.-]*$/u;

/**
 * Creates a channel, or changes the name, visibility, topic and image of
 * an existing one (dialog data). Closes with the channel the API returned.
 */
@Component({
  selector: 'vex-chat-channel-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatIconModule, MatInputModule, MatSelectModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ (channel ? 'chat.channel.settings' : 'chat.channel.new') | translate }}</h2>
    <form novalidate [formGroup]="form" (submit)="$event.preventDefault(); submit()">
      <mat-dialog-content>
        @if (channel) {
          <div class="chat-image-field">
            <span class="chat-avatar chat-avatar--xl chat-avatar--channel flex-none" aria-hidden="true">
              @if (preview(); as image) {
                <img class="chat-avatar__img" [src]="image" alt="" />
              } @else {
                <mat-icon [svgIcon]="channel.type === 'private' ? 'mat:lock' : 'mat:tag'"></mat-icon>
              }
            </span>
            <div class="min-w-0 flex-1">
              <div class="text-sm font-medium">{{ 'chat.channel.image' | translate }}</div>
              <div class="mt-1 flex flex-wrap gap-2">
                <button mat-stroked-button type="button" class="sp-compact" [disabled]="uploading()" (click)="picker.click()" data-testid="channel-image-pick">
                  <mat-icon svgIcon="mat:photo_camera"></mat-icon>
                  <span>{{ 'chat.channel.image_change' | translate }}</span>
                </button>
                @if (avatarPath()) {
                  <button mat-button type="button" class="sp-compact" (click)="removeImage()" data-testid="channel-image-remove">
                    {{ 'chat.channel.image_remove' | translate }}
                  </button>
                }
              </div>
              @if (imageError(); as failure) {
                <p role="alert" class="mt-1 text-xs text-red-600" data-testid="channel-image-error">{{ failure }}</p>
              }
              <input #picker type="file" hidden accept="image/png,image/jpeg,image/webp,image/gif" (change)="pickImage($event)" data-testid="channel-image-input" />
            </div>
          </div>
        }
        <div class="sp-fields mt-2" style="grid-template-columns: 1fr">
          <mat-form-field appearance="outline" subscriptSizing="dynamic">
            <mat-label>{{ 'chat.channel.name' | translate }}</mat-label>
            <input matInput cdkFocusInitial autocomplete="off" maxlength="80" formControlName="name" data-testid="channel-name" />
            @if (form.controls.name.hasError('pattern')) {
              <mat-error>{{ 'chat.channel.name_invalid' | translate }}</mat-error>
            }
            @if (serverError(); as message) {
              <mat-hint class="text-red-600" data-testid="channel-error">{{ message }}</mat-hint>
            }
          </mat-form-field>

          <mat-form-field appearance="outline" subscriptSizing="dynamic">
            <mat-label>{{ 'chat.channel.type' | translate }}</mat-label>
            <mat-select formControlName="type" data-testid="channel-type">
              <mat-option value="public">{{ 'chat.channel.public' | translate }}</mat-option>
              <mat-option value="private">{{ 'chat.channel.private' | translate }}</mat-option>
            </mat-select>
            <mat-hint>{{ ('chat.channel.' + form.controls.type.value + '_help') | translate }}</mat-hint>
          </mat-form-field>

          <mat-form-field appearance="outline" subscriptSizing="dynamic">
            <mat-label>{{ 'chat.channel.topic' | translate }}</mat-label>
            <input matInput autocomplete="off" maxlength="255" formControlName="topic" data-testid="channel-topic" />
          </mat-form-field>
        </div>
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button mat-button type="button" (click)="dialogRef.close()">{{ 'global.cancel' | translate }}</button>
        <button mat-flat-button color="primary" type="submit" [disabled]="form.invalid || saving()" data-testid="channel-submit">
          {{ (channel ? 'global.save' : 'chat.channel.create') | translate }}
        </button>
      </mat-dialog-actions>
    </form>
  `
})
export class ChatChannelDialogComponent {
  protected readonly channel = inject<ChatChannel | null>(MAT_DIALOG_DATA, { optional: true });
  protected readonly dialogRef = inject<MatDialogRef<ChatChannelDialogComponent, ChatChannel>>(MatDialogRef);
  private readonly api = inject(ChatApiService);
  private readonly files = inject(ChatFilesService);
  private readonly translate = inject(TranslateService);

  protected readonly avatarPath = signal<string | null>(this.channel?.avatar_path ?? null);
  protected readonly preview = signal<string | null>(null);
  protected readonly uploading = signal(false);
  protected readonly imageError = signal<string | null>(null);

  constructor() {
    const path = this.avatarPath();
    if (path) {
      void this.files.objectUrl(path, 192).then((url) => {
        if (this.avatarPath() === path) {
          this.preview.set(url);
        }
      });
    }
  }

  /** Uploads the picked image at once; it becomes the image of the channel on Save. */
  protected async pickImage(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file || !this.channel) {
      return;
    }
    this.imageError.set(null);
    if (!AVATAR_TYPES[file.type]) {
      this.imageError.set(this.translate.instant('chat.channel.image_type'));
      return;
    }
    if (file.size > AVATAR_MAX_SIZE) {
      this.imageError.set(this.translate.instant('chat.channel.image_size'));
      return;
    }
    this.uploading.set(true);
    const { path, error } = await this.files.uploadAvatar(this.channel.id, file);
    this.uploading.set(false);
    if (!path) {
      this.imageError.set(error);
      return;
    }
    this.avatarPath.set(path);
    this.preview.set(URL.createObjectURL(file));
  }

  protected removeImage(): void {
    this.avatarPath.set(null);
    this.preview.set(null);
  }

  protected readonly saving = signal(false);
  protected readonly serverError = signal<string | null>(null);

  protected readonly form = new FormGroup({
    name: new FormControl(this.channel?.name ?? '', {
      nonNullable: true,
      validators: [Validators.required, Validators.minLength(2), Validators.maxLength(80), Validators.pattern(CHANNEL_NAME_PATTERN)]
    }),
    type: new FormControl<'public' | 'private'>(this.channel?.type === 'private' ? 'private' : 'public', { nonNullable: true }),
    topic: new FormControl(this.channel?.topic ?? '', { nonNullable: true, validators: [Validators.maxLength(255)] })
  });

  protected async submit(): Promise<void> {
    if (this.form.invalid || this.saving()) {
      return;
    }
    const { name, type, topic } = this.form.getRawValue();
    const input = { name: name.trim(), type, topic: topic.trim() === '' ? null : topic.trim() };

    this.saving.set(true);
    this.serverError.set(null);
    const { data, error } = this.channel
      ? await this.api.updateChannel(this.channel.id, { ...input, avatar_path: this.avatarPath() })
      : await this.api.createChannel(input);
    this.saving.set(false);

    if (error || !data) {
      this.serverError.set(error?.details?.['name']?.[0] ?? error?.message ?? null);
      return;
    }
    this.dialogRef.close(data);
  }
}
