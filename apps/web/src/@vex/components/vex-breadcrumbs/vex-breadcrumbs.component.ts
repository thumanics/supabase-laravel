import { Component, ChangeDetectionStrategy, input } from '@angular/core';
import { VexBreadcrumbComponent } from './vex-breadcrumb/vex-breadcrumb.component';
import { RouterLink } from '@angular/router';

import { MatIconModule } from '@angular/material/icon';

export interface BreadcrumbItem {
  label: string;
  link?: string | null; // null or undefined means no link (just text)
}

@Component({
  selector: 'vex-breadcrumbs',
  template: `
    <div class="flex items-center gap-2">
      <vex-breadcrumb>
        <a [routerLink]="['/index']" class="cursor-pointer">
          <mat-icon svgIcon="mat:home" class="icon-sm"></mat-icon>
        </a>
      </vex-breadcrumb>
      @for (crumb of normalizedCrumbs; track trackByLabel($index, crumb)) {
        <div class="w-1 h-1 bg-gray-600 rounded-full"></div>
        <vex-breadcrumb>
          @if (crumb.link) {
            <a [routerLink]="crumb.link" class="cursor-pointer">{{
              crumb.label
            }}</a>
          }
          @if (!crumb.link) {
            <span class="cursor-default">{{ crumb.label }}</span>
          }
        </vex-breadcrumb>
      }
    </div>
  `,
  changeDetection: ChangeDetectionStrategy.Eager,
  imports: [VexBreadcrumbComponent, RouterLink, MatIconModule]
})
export class VexBreadcrumbsComponent {
  readonly crumbs = input<(string | BreadcrumbItem)[]>([]);

  get normalizedCrumbs(): BreadcrumbItem[] {
    return this.crumbs().map((crumb) => {
      if (typeof crumb === 'string') {
        // String breadcrumbs are non-clickable by default
        // Use BreadcrumbItem object with explicit link if clickable breadcrumb is needed
        return {
          label: crumb,
          link: null
        };
      }
      return crumb;
    });
  }

  trackByLabel(_index: number, item: BreadcrumbItem): string {
    return item.label;
  }
}
