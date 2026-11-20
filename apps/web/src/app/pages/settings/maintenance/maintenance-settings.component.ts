import { ChangeDetectionStrategy, Component } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { MaintenanceCardComponent } from './maintenance-card.component';
import { PageToolbarComponent } from '../../../shared/page-toolbar/page-toolbar.component';

/**
 * `/index/settings/maintenance` (administrators): hosts the maintenance card,
 * which moved here from Studio › Modules de la plateforme.
 */
@Component({
  selector: 'vex-maintenance-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageToolbarComponent,MaintenanceCardComponent, MatButtonModule, RouterLink, TranslateModule],
  template: `
    <div class="sp-page">
      <vex-page-toolbar [title]="'maintenance_settings.title' | translate">
        <a mat-stroked-button routerLink="/index/settings" data-testid="maintenance-back">{{ 'maintenance_settings.back' | translate }}</a>
      </vex-page-toolbar>
      <div class="sp-settings">
        <vex-maintenance-card />
      </div>
    </div>
  `
})
export class MaintenanceSettingsComponent {}
