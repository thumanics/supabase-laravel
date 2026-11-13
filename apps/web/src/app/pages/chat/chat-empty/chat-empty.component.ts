import { ChangeDetectionStrategy, Component } from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';

/**
 * Right side of the chat while no conversation is open (the "empty" state
 * of the Vex chat template, without its illustration).
 */
@Component({
  selector: 'vex-chat-empty',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatIconModule, TranslateModule],
  template: `
    <div class="m-auto flex max-w-sm flex-col items-center gap-3 px-6 py-10 text-center" data-testid="chat-empty">
      <span class="sp-hero-icon"><mat-icon svgIcon="mat:forum"></mat-icon></span>
      <h2 class="text-base font-semibold">{{ 'chat.empty.title' | translate }}</h2>
      <p class="sp-muted">{{ 'chat.empty.help' | translate }}</p>
    </div>
  `,
  host: { class: 'sp-main chat-main chat-main--empty' }
})
export class ChatEmptyComponent {}
