import { ChangeDetectionStrategy, Component } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { MaintenanceCardComponent } from './maintenance-card.component';

/**
 * `/index/settings/maintenance` (administrators): hosts the maintenance card,
 * which moved here from Studio › Modules de la plateforme.
 */
@Component({
  selector: 'vex-maintenance-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MaintenanceCardComponent, MatButtonModule, RouterLink, TranslateModule],
  template: `
    <div class="sp-page">
      <header class="sp-header">
        <h1 class="sp-title">{{ 'maintenance_settings.title' | translate }}</h1>
        <span class="sp-grow"></span>
        <a mat-stroked-button routerLink="/index/settings" data-testid="maintenance-back">{{ 'maintenance_settings.back' | translate }}</a>
      </header>
      <div class="sp-settings">
        <vex-maintenance-card />
      </div>
    </div>
  `
})
export class MaintenanceSettingsComponent {}
