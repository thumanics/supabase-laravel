import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { OutboxService } from 'src/app/core/offline/outbox.service';

/** Body of the "Synchronisation" card of the settings page: a link to the screen. */
@Component({
  selector: 'vex-sync-settings-entry',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, RouterLink, TranslateModule],
  template: `
    <div class="flex flex-col gap-4">
      <p class="text-secondary m-0">{{ 'offline.entry.description' | translate }}</p>
      <div class="flex flex-wrap items-center gap-3">
        <a mat-flat-button color="primary" routerLink="/index/settings/sync">{{ 'offline.entry.open' | translate }}</a>
        @if (outbox.attention() > 0) {
          <span class="sp-pill sp-pill--danger" data-testid="entry-badge" role="status">
            {{ 'outbox.attention' | translate: { count: outbox.attention() } }}
          </span>
        }
      </div>
    </div>
  `
})
export class SyncSettingsEntryComponent {
  protected readonly outbox = inject(OutboxService);
}
