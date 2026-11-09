import { Component, ChangeDetectionStrategy } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { RouterModule } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';

/**
 * Body of the "Modules" card on the settings page.
 *
 * The settings page renders each card's `component` inside an expansion panel,
 * so the entry point is a short description plus a link to the full screen at
 * `/index/settings/modules`.
 */
@Component({
  selector: 'vex-modules-admin-entry',
  template: `
    <div class="flex flex-col gap-4">
      <p class="text-secondary m-0">
        {{ 'modules.entry.description' | translate }}
      </p>
      <div>
        <a mat-flat-button color="primary" routerLink="/index/settings/modules">
          <mat-icon svgIcon="mat:widgets"></mat-icon>
          {{ 'modules.entry.open' | translate }}
        </a>
      </div>
    </div>
  `,
  changeDetection: ChangeDetectionStrategy.Eager,
  imports: [MatButtonModule, MatIconModule, RouterModule, TranslateModule]
})
export class ModulesAdminEntryComponent {}
