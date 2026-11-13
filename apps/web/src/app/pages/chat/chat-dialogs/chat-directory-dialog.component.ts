import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { debounceTime, distinctUntilChanged, startWith, switchMap } from 'rxjs';
import { ChatApiService } from '../chat-api.service';
import { ChatChannel } from '../chat.models';

/**
 * Directory of the public channels the account has not joined yet. Joining
 * one closes the dialog with that channel.
 */
@Component({
  selector: 'vex-chat-directory-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatIconModule, MatInputModule, TranslateModule],
  template: `
    <h2 mat-dialog-title>{{ 'chat.directory.title' | translate }}</h2>
    <mat-dialog-content>
      <mat-form-field appearance="outline" subscriptSizing="dynamic" class="mt-2 w-full">
        <mat-label>{{ 'chat.directory.search' | translate }}</mat-label>
        <mat-icon matIconPrefix class="icon-sm" svgIcon="mat:search"></mat-icon>
        <input matInput cdkFocusInitial autocomplete="off" [formControl]="term" data-testid="directory-search" />
      </mat-form-field>

      <ul class="chat-people mt-3" data-testid="directory-list">
        @for (channel of channels(); track channel.id) {
          <li class="flex items-center gap-3 py-2">
            <span class="chat-avatar chat-avatar--sm chat-avatar--channel flex-none" aria-hidden="true">
              <mat-icon class="icon-xs" svgIcon="mat:tag"></mat-icon>
            </span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-sm font-medium">{{ channel.name }}</span>
              <span class="block truncate text-xs text-secondary">
                {{ 'chat.channel.members' | translate: { count: channel.member_count } }}
                @if (channel.topic) {
                  · {{ channel.topic }}
                }
              </span>
            </span>
            <button mat-stroked-button type="button" class="sp-compact flex-none" [disabled]="joining() === channel.id" (click)="join(channel)">
              {{ 'chat.channel.join' | translate }}
            </button>
          </li>
        } @empty {
          <li class="sp-muted py-4 text-center">{{ (loading() ? 'global.loading' : 'chat.directory.empty') | translate }}</li>
        }
      </ul>
      @if (error(); as message) {
        <p role="alert" class="sp-alert mt-2">{{ message }}</p>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="dialogRef.close()">{{ 'global.close' | translate }}</button>
    </mat-dialog-actions>
  `
})
export class ChatDirectoryDialogComponent {
  protected readonly dialogRef = inject<MatDialogRef<ChatDirectoryDialogComponent, ChatChannel>>(MatDialogRef);
  private readonly api = inject(ChatApiService);

  protected readonly term = new FormControl('', { nonNullable: true });
  protected readonly channels = signal<ChatChannel[]>([]);
  protected readonly loading = signal(true);
  protected readonly joining = signal<string | null>(null);
  protected readonly error = signal<string | null>(null);

  constructor() {
    this.term.valueChanges
      .pipe(
        startWith(''),
        debounceTime(250),
        distinctUntilChanged(),
        switchMap((term) => {
          this.loading.set(true);
          return this.api.directory(term.trim());
        }),
        takeUntilDestroyed(inject(DestroyRef))
      )
      .subscribe(({ data }) => {
        this.loading.set(false);
        this.channels.set(data ?? []);
      });
  }

  protected async join(channel: ChatChannel): Promise<void> {
    this.joining.set(channel.id);
    const { error } = await this.api.join(channel.id);
    this.joining.set(null);
    if (error) {
      this.error.set(error.message);
      return;
    }
    this.dialogRef.close(channel);
  }
}
