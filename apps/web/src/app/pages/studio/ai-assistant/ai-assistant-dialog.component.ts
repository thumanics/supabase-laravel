import { Clipboard } from '@angular/cdk/clipboard';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { TranslateModule } from '@ngx-translate/core';
import { AiAction, AiAssistantService, AiProposal } from './ai-assistant.service';

export interface AiAssistantDialogData {
  action: AiAction;
  /** `policy`: the table the policy is for. */
  table?: string | null;
}

/**
 * The assistant panel: a sentence in, a proposal out. The proposal is shown
 * as plain text (interpolated, never bound as HTML) with a notice that an AI
 * wrote it; "Copy" puts it in the clipboard and the main button closes the
 * dialog with the proposal, which the screen that opened it puts in its own
 * editor. Nothing is run or saved from here.
 */
@Component({
  selector: 'vex-ai-assistant-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, MatButtonModule, MatDialogModule, MatFormFieldModule, MatIconModule, MatInputModule, TranslateModule],
  template: `
    <h2 mat-dialog-title data-testid="ai-title">{{ 'studio_ai.title.' + data.action | translate }}</h2>
    <mat-dialog-content class="flex flex-col gap-3">
      <p class="m-0 text-sm">{{ 'studio_ai.lead.' + data.action | translate: { table: data.table ?? '' } }}</p>
      <p class="m-0 text-sm sp-muted" data-testid="ai-privacy">{{ 'studio_ai.privacy' | translate }}</p>

      <mat-form-field appearance="outline" subscriptSizing="dynamic" class="w-full">
        <mat-label>{{ 'studio_ai.prompt' | translate }}</mat-label>
        <textarea
          matInput
          rows="3"
          maxlength="2000"
          autocomplete="off"
          [formControl]="prompt"
          (keydown)="onKeydown($event)"
          data-testid="ai-prompt"></textarea>
        <mat-hint>{{ 'studio_ai.prompt_hint' | translate }}</mat-hint>
      </mat-form-field>

      @if (failure(); as message) {
        <p role="alert" class="sp-alert m-0" data-testid="ai-error">{{ message }}</p>
        @for (detail of details(); track detail) {
          <p class="m-0 text-sm sp-muted font-mono" data-testid="ai-error-detail">{{ detail }}</p>
        }
      }

      @if (proposal(); as answer) {
        <div class="flex items-center gap-2">
          <h3 class="m-0 flex-1 font-medium">{{ 'studio_ai.proposal' | translate }}</h3>
          <span class="sp-pill sp-pill--warn" data-testid="ai-badge">
            <mat-icon svgIcon="mat:auto_awesome" class="icon-xs"></mat-icon>
            {{ 'studio_ai.button' | translate }}
          </span>
        </div>
        <p role="note" class="sp-alert m-0" data-testid="ai-disclaimer">{{ 'studio_ai.disclaimer' | translate }}</p>
        @for (warning of answer.warnings; track warning) {
          <p role="alert" class="sp-alert m-0" [attr.data-testid]="'ai-warning-' + warning">{{ 'studio_ai.warnings.' + warning | translate }}</p>
        }
        <pre class="card m-0 overflow-auto p-3 font-mono text-sm whitespace-pre-wrap" style="max-height: 40vh" data-testid="ai-output">{{ answer.text }}</pre>
        @if (answer.quota.remaining !== null) {
          <p class="m-0 text-sm sp-muted" data-testid="ai-quota">
            {{ 'studio_ai.quota' | translate: { remaining: answer.quota.remaining, limit: answer.quota.limit } }}
          </p>
        }
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" mat-dialog-close data-testid="ai-close">{{ 'studio_ai.close' | translate }}</button>
      @if (proposal()) {
        <button mat-stroked-button type="button" (click)="copy()" data-testid="ai-copy">
          {{ (copied() ? 'studio_ai.copied' : 'studio_ai.copy') | translate }}
        </button>
      }
      <button
        mat-stroked-button
        type="button"
        [disabled]="running() || prompt.value.trim().length < 3"
        (click)="generate()"
        data-testid="ai-generate">
        {{ (running() ? 'studio_ai.generating' : 'studio_ai.generate') | translate }}
      </button>
      @if (proposal()) {
        <button mat-flat-button color="primary" type="button" (click)="use()" data-testid="ai-use">
          {{ 'studio_ai.open.' + data.action | translate }}
        </button>
      }
    </mat-dialog-actions>
  `
})
export class AiAssistantDialogComponent {
  protected readonly data = inject<AiAssistantDialogData>(MAT_DIALOG_DATA);
  private readonly dialogRef = inject<MatDialogRef<AiAssistantDialogComponent, AiProposal>>(MatDialogRef);
  private readonly api = inject(AiAssistantService);
  private readonly clipboard = inject(Clipboard);

  protected readonly prompt = new FormControl('', { nonNullable: true });
  protected readonly running = signal(false);
  protected readonly proposal = signal<AiProposal | null>(null);
  protected readonly failure = signal<string | null>(null);
  protected readonly details = signal<string[]>([]);
  protected readonly copied = signal(false);

  protected async generate(): Promise<void> {
    const prompt = this.prompt.value.trim();
    if (prompt.length < 3 || this.running()) {
      return;
    }
    this.running.set(true);
    this.failure.set(null);
    this.details.set([]);
    this.copied.set(false);

    const { data, error } = await this.api.generate(this.data.action, prompt, this.data.table ?? null);

    this.running.set(false);
    this.proposal.set(data);
    this.failure.set(error?.message ?? null);
    this.details.set(Object.entries(error?.details ?? {}).map(([field, messages]) => `${field}: ${messages.join(' ')}`));
  }

  /** Ctrl + Enter (or ⌘ + Enter) generates. */
  protected onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
      event.preventDefault();
      void this.generate();
    }
  }

  protected copy(): void {
    const answer = this.proposal();
    if (answer) {
      this.copied.set(this.clipboard.copy(answer.text));
    }
  }

  /** Hands the proposal to the screen: it fills its editor, the administrator reviews and saves there. */
  protected use(): void {
    const answer = this.proposal();
    if (answer) {
      this.dialogRef.close(answer);
    }
  }
}
