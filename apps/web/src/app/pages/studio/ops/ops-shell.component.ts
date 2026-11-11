import { ChangeDetectionStrategy, Component } from '@angular/core';
import { RouterOutlet } from '@angular/router';

interface OpsTab {
  path: string;
  icon: string;
  label: string;
}

/** The sub-zones of the studio "ops" area, each an entry of the side menu. */
export const OPS_TABS: readonly OpsTab[] = [
  { path: 'auth-settings', icon: 'admin_panel_settings', label: 'studio_ops.tabs.auth_settings' },
  { path: 'logs', icon: 'receipt_long', label: 'studio_ops.tabs.logs' },
  { path: 'jobs', icon: 'work_history', label: 'studio_ops.tabs.jobs' },
  { path: 'cron', icon: 'schedule', label: 'studio_ops.tabs.cron' },
  { path: 'webhooks', icon: 'webhook', label: 'studio_ops.tabs.webhooks' }
];

/**
 * Studio › operations (`/index/studio/ops`): the five sub-zones are lazy
 * child routes reached from the side menu; each brings its own page header,
 * so the shell is only their outlet.
 */
@Component({
  selector: 'vex-studio-ops-shell',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterOutlet],
  template: `<router-outlet />`
})
export class OpsShellComponent {}
