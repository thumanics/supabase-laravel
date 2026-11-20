import { Component, ChangeDetectionStrategy, input } from '@angular/core';
import { BreadcrumbItem } from '@vex/components/vex-breadcrumbs/vex-breadcrumbs.component';
import { PageToolbarComponent } from 'src/app/shared/page-toolbar/page-toolbar.component';

/**
 * The title of a screen in the secondary toolbar (`vex-page-toolbar`): the
 * page name, the breadcrumbs (home › sidebar group › `trail` › name) and the
 * projected actions on the right.
 */
@Component({
  selector: 'vex-page-header',
  imports: [PageToolbarComponent],
  templateUrl: './page-header.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './page-header.component.scss',
  host: { style: 'display: block' }
})
export class PageHeaderComponent {
  readonly title = input<string | undefined>('');
  /** Forces the sidebar group crumb (otherwise read from the sidebar menus). */
  readonly group = input<string | null>(null);
  /** Crumbs between the group and the page name. */
  readonly trail = input<readonly (string | BreadcrumbItem)[]>([]);
}
