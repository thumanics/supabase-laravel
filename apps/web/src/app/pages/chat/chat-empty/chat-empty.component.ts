import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { ChatStore } from '../chat-store.service';

/**
 * Right side of the chat while no conversation is open (the "empty" state
 * of the Vex chat template); on a phone it offers to open the list.
 */
@Component({
  selector: 'vex-chat-empty',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatIconModule, TranslateModule],
  template: `
    <div class="chat-empty__box" data-testid="chat-empty">
      <span class="chat-empty__icon"><mat-icon svgIcon="mat:forum"></mat-icon></span>
      <h2 class="chat-empty__title">{{ 'chat.empty.title' | translate }}</h2>
      <p class="chat-empty__help">{{ 'chat.empty.help' | translate }}</p>
      <button mat-flat-button color="primary" type="button" class="chat-empty__open" (click)="store.drawerOpen.set(true)" data-testid="empty-open-list">
        <mat-icon svgIcon="mat:menu"></mat-icon>
        <span>{{ 'chat.list.title' | translate }}</span>
      </button>
    </div>
  `,
  host: { class: 'chat-main chat-main--empty' }
})
export class ChatEmptyComponent {
  protected readonly store = inject(ChatStore);
}
