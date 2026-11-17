import { ChangeDetectionStrategy, Component } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';

/** Body of the "Synchronisation" card of the settings page: a link to the screen. */
@Component({
  selector: 'vex-sync-settings-entry',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, RouterLink, TranslateModule],
  template: `
    <div class="flex flex-col gap-4">
      <p class="text-secondary m-0">{{ 'offline.entry.description' | translate }}</p>
      <div>
        <a mat-flat-button color="primary" routerLink="/index/settings/sync">{{ 'offline.entry.open' | translate }}</a>
      </div>
    </div>
  `
})
export class SyncSettingsEntryComponent {}
