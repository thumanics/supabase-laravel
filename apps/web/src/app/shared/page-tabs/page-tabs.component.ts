import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { MatTabsModule } from '@angular/material/tabs';
import { RouterLink } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';

/** One tab of a page: an address (`?tab=<key>`), a label (a translation key) and its flags. */
export interface PageTab {
  readonly key: string;
  /** Translation key (a plain text is shown as it is). */
  readonly label: string;
  /** Not shown at all (a tab the account or the data does not give). */
  readonly hidden?: boolean;
  /** Unsaved changes in this tab: a dot after the label. */
  readonly dot?: boolean;
  /** A figure shown after the label ("Stockages · 2"). */
  readonly count?: number;
  /** The address of this tab has no `?tab=` (it is the one shown by default). */
  readonly blank?: boolean;
}

/**
 * The tab bar of a page, after the Vex contacts page: a `mat-tab-nav-bar`
 * whose tabs are real links (`?tab=<key>`, the other query params kept), so a
 * tab has an address, opens in a new browser tab with a middle click and keeps
 * working with the keyboard. It sits in the white header band of the page
 * (`sp-header sp-header--tabs`, see `_page.scss`), the page actions on its right.
 *
 * It only draws the bar: the page keeps the active key (`tabQuery()`) and shows
 * the content of that tab, with `@switch` or, for forms that must survive a tab
 * change, with `[hidden]`.
 */
@Component({
  selector: 'vex-page-tabs',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatTabsModule, RouterLink, TranslateModule],
  host: { class: 'sp-tabbar__tabs' },
  template: `
    <nav mat-tab-nav-bar class="sp-tabnav" mat-stretch-tabs="false" mat-align-tabs="start" [tabPanel]="panel" [attr.aria-label]="ariaLabel() || null">
      @for (tab of visibleTabs(); track tab.key) {
        <a
          mat-tab-link
          [routerLink]="[]"
          [queryParams]="queryFor(tab)"
          queryParamsHandling="merge"
          [preserveFragment]="true"
          [active]="tab.key === active()"
          [attr.data-testid]="testIdPrefix() + tab.key">
          {{ tab.label | translate }}
          @if (tab.count !== undefined) {
            <span class="sp-muted">&nbsp;· {{ tab.count }}</span>
          }
          @if (tab.dot) {
            <span class="sp-tab-dot" [attr.data-testid]="'tab-dot-' + tab.key"></span>
          }
        </a>
      }
    </nav>
    <mat-tab-nav-panel #panel class="sp-tabbar__panel" />
  `
})
export class PageTabsComponent {
  readonly tabs = input.required<readonly PageTab[]>();
  /** Key of the tab shown (`tabQuery().active`). */
  readonly active = input<string>('');
  /** Query parameter holding the key. */
  readonly param = input('tab');
  /** `data-testid` of a link is this prefix followed by the key. */
  readonly testIdPrefix = input('tab-');
  readonly ariaLabel = input<string>('');

  readonly visibleTabs = computed(() => this.tabs().filter((tab) => !tab.hidden));

  queryFor(tab: PageTab): Record<string, string | null> {
    return { [this.param()]: tab.blank ? null : tab.key };
  }
}
