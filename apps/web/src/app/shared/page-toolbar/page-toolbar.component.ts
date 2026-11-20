import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router } from '@angular/router';
import { filter, map, startWith } from 'rxjs';
import { BreadcrumbItem, VexBreadcrumbsComponent } from '@vex/components/vex-breadcrumbs/vex-breadcrumbs.component';
import { VexSecondaryToolbarComponent } from '@vex/components/vex-secondary-toolbar/vex-secondary-toolbar.component';
import { NavigationItem } from 'src/app/core/navigation/navigation-item.interface';
import { NavigationService } from 'src/app/core/navigation/navigation.service';

/** The group of the sidebar that holds `path` (the longest route that is a prefix of it), or null. */
export function sidebarGroupOf(items: readonly NavigationItem[], path: string): string | null {
  let best: { group: string; length: number } | null = null;

  for (const item of items) {
    if (item.type !== 'category' && item.type !== 'dropdown') {
      continue;
    }
    for (const child of item.children) {
      const route = typeof child.route === 'string' ? child.route : '';
      if (route === '' || child.type !== 'link') {
        continue;
      }
      const matches = path === route || (route !== '/index' && path.startsWith(route + '/'));
      if (matches && (best === null || route.length > best.length)) {
        best = { group: item.label, length: route.length };
      }
    }
  }

  return best?.group ?? null;
}

/**
 * The title of a screen, in the Vex secondary toolbar (as on the dashboard):
 * the page name, then the breadcrumbs (home icon › sidebar group › [trail] ›
 * page name) and, on the right, the actions of the page (projected content).
 *
 * The group is read from the menus the sidebar already shows (the entry whose
 * route is the longest prefix of the current address, its group label being
 * already translated); `group` forces it, and `trail` adds crumbs between the
 * group and the page name (`{ label, link }` for a link back).
 *
 * Put it as the first child of `sp-page`: its placeholder takes the bar height
 * inside the page, so the column screens keep their exact height.
 */
@Component({
  selector: 'vex-page-toolbar',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [VexSecondaryToolbarComponent, VexBreadcrumbsComponent],
  host: { class: 'sp-toolbar' },
  template: `
    <vex-secondary-toolbar [current]="title()">
      <vex-breadcrumbs [crumbs]="allCrumbs()" class="flex-auto"></vex-breadcrumbs>
      <div class="sp-toolbar__actions"><ng-content /></div>
    </vex-secondary-toolbar>
  `
})
export class PageToolbarComponent {
  private readonly navigation = inject(NavigationService);
  private readonly router = inject(Router);

  /** The page name (already translated). */
  readonly title = input.required<string>();
  /** Forces the sidebar group crumb (already translated). */
  readonly group = input<string | null>(null);
  /** Crumbs between the group and the page name. */
  readonly trail = input<readonly (string | BreadcrumbItem)[]>([]);

  private readonly items = toSignal(this.navigation.items$, { initialValue: [] as NavigationItem[] });
  private readonly url = toSignal(
    this.router.events.pipe(
      filter((event) => event instanceof NavigationEnd),
      map(() => this.router.url),
      startWith(this.router.url)
    ),
    { initialValue: '' }
  );

  readonly allCrumbs = computed<(string | BreadcrumbItem)[]>(() => {
    const path = this.url().split(/[?#]/)[0];
    const group = this.group() ?? sidebarGroupOf(this.items(), path);

    return [...(group ? [group] : []), ...this.trail(), this.title()];
  });
}
