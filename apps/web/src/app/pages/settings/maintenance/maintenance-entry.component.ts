import { ChangeDetectionStrategy, Component } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';

/**
 * Body of the "Maintenance" card of the settings page (administrators only):
 * a short description and the link to `/index/settings/maintenance`.
 */
@Component({
  selector: 'vex-maintenance-entry',
  template: `
    <div class="flex flex-col gap-4">
      <p class="text-secondary m-0">{{ 'maintenance_settings.entry.description' | translate }}</p>
      <div>
        <a mat-flat-button color="primary" routerLink="/index/settings/maintenance" data-testid="maintenance-entry-link">
          <mat-icon svgIcon="mat:construction"></mat-icon>
          {{ 'maintenance_settings.entry.open' | translate }}
        </a>
      </div>
    </div>
  `,
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatIconModule, RouterLink, TranslateModule]
})
export class MaintenanceEntryComponent {}
