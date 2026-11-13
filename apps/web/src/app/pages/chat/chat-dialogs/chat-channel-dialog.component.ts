import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSelectModule } from '@angular/material/select';
import { TranslateModule } from '@ngx-translate/core';
import { ChatApiService } from '../chat-api.service';
import { ChatChannel } from '../chat.models';

/** Same rule as the API (StoreChannelRequest::NAME_PATTERN). */
export const CHANNEL_NAME_PATTERN = /^[\p{L}\p{N}][\p{L}\p{N} _.-]*$/u;

/**
 * Creates a channel, or changes the name, visibility and topic of an
 * existing one (dialog data). Closes with the channel the API returned.
 */
@Component({
  selector: 'vex-chat-channel-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatInputModule, MatSelectModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ (channel ? 'chat.channel.settings' : 'chat.channel.new') | translate }}</h2>
    <form novalidate [formGroup]="form" (submit)="$event.preventDefault(); submit()">
      <mat-dialog-content>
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
    const { data, error } = this.channel ? await this.api.updateChannel(this.channel.id, input) : await this.api.createChannel(input);
    this.saving.set(false);

    if (error || !data) {
      this.serverError.set(error?.details?.['name']?.[0] ?? error?.message ?? null);
      return;
    }
    this.dialogRef.close(data);
  }
}
