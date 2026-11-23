import { ChangeDetectionStrategy, Component, inject, input, output } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { AiAssistantDialogComponent, AiAssistantDialogData } from './ai-assistant-dialog.component';
import { AiAction, AiAssistantService, AiProposal } from './ai-assistant.service';

/**
 * The "AI assistant" button of a toolbar: opens the assistant panel for one
 * kind of proposal and emits the one the administrator chose to open in the
 * editor of the screen. Hidden while the `ai_assistant` brick is off.
 */
@Component({
  selector: 'vex-ai-assistant-button',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatIconModule, TranslateModule],
  template: `
    @if (available) {
      <button mat-stroked-button type="button" [disabled]="disabled()" (click)="open()" data-testid="ai-assistant-open">
        <mat-icon svgIcon="mat:auto_awesome"></mat-icon>
        <span>{{ 'studio_ai.button' | translate }}</span>
      </button>
    }
  `
})
export class AiAssistantButtonComponent {
  private readonly dialog = inject(MatDialog);
  protected readonly available = inject(AiAssistantService).available();

  readonly action = input.required<AiAction>();
  /** `policy`: the table the policy is for. */
  readonly table = input<string | null>(null);
  readonly disabled = input(false);
  readonly proposal = output<AiProposal>();

  protected open(): void {
    this.dialog
      .open<AiAssistantDialogComponent, AiAssistantDialogData, AiProposal>(AiAssistantDialogComponent, {
        data: { action: this.action(), table: this.table() },
        width: '720px',
        maxWidth: '95vw'
      })
      .afterClosed()
      .subscribe((answer) => {
        if (answer) {
          this.proposal.emit(answer);
        }
      });
  }
}
