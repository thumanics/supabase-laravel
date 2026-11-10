import { ChangeDetectionStrategy, Component } from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { MatTabsModule } from '@angular/material/tabs';
import { RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { PageHeaderComponent } from '../../components/shared/page-header/page-header.component';

interface OpsTab {
  path: string;
  icon: string;
  label: string;
}

/** The sub-zones of the studio "ops" area, in the order of the tab bar. */
export const OPS_TABS: readonly OpsTab[] = [
  { path: 'auth-settings', icon: 'admin_panel_settings', label: 'studio_ops.tabs.auth_settings' },
  { path: 'logs', icon: 'receipt_long', label: 'studio_ops.tabs.logs' },
  { path: 'jobs', icon: 'work_history', label: 'studio_ops.tabs.jobs' },
  { path: 'cron', icon: 'schedule', label: 'studio_ops.tabs.cron' },
  { path: 'webhooks', icon: 'webhook', label: 'studio_ops.tabs.webhooks' }
];

/**
 * Studio › operations (`/index/studio/ops`): one page header and a tab bar
 * over the five sub-zones, each a lazy child route.
 */
@Component({
  selector: 'vex-studio-ops-shell',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    PageHeaderComponent,
    MatTabsModule,
    MatIconModule,
    RouterLink,
    RouterLinkActive,
    RouterOutlet,
    TranslateModule
  ],
  template: `
    <vex-page-header
      [title]="'studio_ops.title' | translate"
      [breadcrumbs]="[
        { label: 'menu.dashboards' | translate, link: '/index' },
        'studio_ops.title' | translate
      ]"
      [showLayoutToggle]="false" />

    <div class="-mt-14 px-6 pb-6">
      <nav
        mat-tab-nav-bar
        [tabPanel]="panel"
        class="card rounded-b-none"
        [attr.aria-label]="'studio_ops.title' | translate">
        @for (tab of tabs; track tab.path) {
          <a
            mat-tab-link
            [routerLink]="tab.path"
            routerLinkActive
            #active="routerLinkActive"
            [active]="active.isActive">
            <mat-icon class="mr-2 icon-sm" aria-hidden="true">{{ tab.icon }}</mat-icon>
            {{ tab.label | translate }}
          </a>
        }
      </nav>
      <mat-tab-nav-panel #panel class="card block rounded-t-none p-4">
        <router-outlet />
      </mat-tab-nav-panel>
    </div>
  `
})
export class OpsShellComponent {
  protected readonly tabs = OPS_TABS;
}
