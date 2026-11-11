import { ChangeDetectionStrategy, Component } from '@angular/core';
import { RouterOutlet } from '@angular/router';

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
