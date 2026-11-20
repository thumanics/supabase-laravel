import { DestroyRef, Signal, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';

/**
 * The active tab of a page, kept in the URL as `?tab=<id>`. The bar is
 * `vex-page-tabs` (real links, `[active]="tabs.active()"`); `index` / `select`
 * stay for the few `mat-tab-group` left in dialogs and editors.
 */
export interface TabQuery {
  /** Index to bind to `[selectedIndex]`. */
  readonly index: Signal<number>;
  /** Id of the tab shown. */
  readonly active: Signal<string>;
  /** Name of the query parameter (`tab`): what `vex-page-tabs` builds its links with. */
  readonly key: string;
  /** To bind to `(selectedIndexChange)`. */
  select(index: number): void;
  /** Opens a tab by its id (a link, a fragment). */
  selectId(id: string): void;
}

/**
 * Keeps the tab shown in the query string (`?tab=security`), so a refresh or a
 * pasted link opens the same tab. An unknown or missing id is the first tab.
 * The other query params and the fragment are kept, and the history is not
 * filled with one entry per click (`replaceUrl`). Call it in an injection
 * context; `ids` may depend on signals (admin-only tabs).
 */
export function tabQuery(ids: () => readonly string[], key = 'tab'): TabQuery {
  const route = inject(ActivatedRoute);
  const router = inject(Router);
  const destroyRef = inject(DestroyRef);

  const requested = signal<string | null>(route.snapshot?.queryParamMap?.get(key) ?? null);
  route.queryParamMap?.pipe(takeUntilDestroyed(destroyRef)).subscribe((params) => requested.set(params.get(key)));

  const index = computed(() => {
    const found = requested() === null ? -1 : ids().indexOf(requested() as string);
    return found < 0 ? 0 : found;
  });
  const active = computed(() => ids()[index()] ?? '');

  const selectId = (id: string): void => {
    if (!ids().includes(id) || id === active()) {
      return;
    }
    requested.set(id);
    void router.navigate([], { queryParams: { [key]: id }, queryParamsHandling: 'merge', preserveFragment: true, replaceUrl: true });
  };

  return {
    index,
    active,
    key,
    select: (position: number) => {
      const id = ids()[position];
      if (id !== undefined) {
        selectId(id);
      }
    },
    selectId
  };
}
