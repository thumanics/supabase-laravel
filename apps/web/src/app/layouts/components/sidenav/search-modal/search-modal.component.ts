import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { Router } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { NavigationItem, NavigationLink } from '../../../../core/navigation/navigation-item.interface';
import { NavigationService } from '../../../../core/navigation/navigation.service';

interface SearchEntry {
  label: string;
  group: string;
  icon?: string;
  route: string;
}

/**
 * Quick search of the sidenav (Ctrl K): filters the pages of the menu by
 * name and opens the chosen one.
 */
@Component({
  selector: 'vex-search-modal',
  imports: [MatIconModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div>
      <div class="flex items-center gap-4 px-6 py-3 border-b border-divider">
        <mat-icon svgIcon="mat:search" class="text-secondary flex-none"></mat-icon>
        <input
          type="search"
          cdkFocusInitial
          data-testid="menu-search"
          class="text-lg font-medium bg-transparent outline-none flex-auto placeholder-secondary"
          [attr.aria-label]="'toolbar.quick_search' | translate"
          [placeholder]="'toolbar.search_pages' | translate"
          [value]="query()"
          (input)="query.set($any($event.target).value)"
          (keydown.enter)="openFirst()" />
      </div>

      <ul class="m-0 list-none p-3 max-h-[60vh] overflow-auto" data-testid="menu-search-results">
        @for (entry of results(); track entry.route) {
          <li>
            <button
              type="button"
              class="w-full px-3 py-2 hover:bg-hover rounded flex items-center gap-4 text-left"
              (click)="open(entry)">
              @if (entry.icon) {
                <mat-icon [svgIcon]="entry.icon" class="icon-sm flex-none text-primary-600"></mat-icon>
              }
              <span class="flex-auto font-medium">{{ entry.label }}</span>
              <span class="flex-none text-xs text-secondary">{{ entry.group }}</span>
            </button>
          </li>
        } @empty {
          <li class="px-3 py-2 text-secondary">{{ 'toolbar.search_empty' | translate }}</li>
        }
      </ul>
    </div>
  `
})
export class SearchModalComponent {
  private readonly router = inject(Router);
  private readonly dialogRef = inject(MatDialogRef<SearchModalComponent>);
  private readonly items = toSignal(inject(NavigationService).items$, { initialValue: [] as NavigationItem[] });

  readonly query = signal('');

  private readonly entries = computed(() => this.flatten(this.items(), ''));

  readonly results = computed(() => {
    const needle = this.normalise(this.query());
    const entries = this.entries();
    return needle ? entries.filter((entry) => this.normalise(`${entry.label} ${entry.group}`).includes(needle)) : entries;
  });

  open(entry: SearchEntry): void {
    this.dialogRef.close();
    void this.router.navigateByUrl(entry.route);
  }

  openFirst(): void {
    const first = this.results()[0];
    if (first) {
      this.open(first);
    }
  }

  private flatten(items: readonly NavigationItem[], group: string): SearchEntry[] {
    return items.flatMap((item) => {
      if (item.type === 'link') {
        const link = item as NavigationLink;
        return typeof link.route === 'string' ? [{ label: link.label, group, icon: link.icon, route: link.route }] : [];
      }
      return this.flatten(item.children ?? [], item.label);
    });
  }

  /** Case and accent insensitive comparison ("parametres" finds "Paramètres"). */
  private normalise(value: string): string {
    return value
      .normalize('NFD')
      .replace(/[̀-ͯ]/g, '')
      .toLowerCase()
      .trim();
  }
}
