import { Injectable, signal } from '@angular/core';

/** Where the selected branch is remembered: this browser tab only. */
export const STUDIO_BRANCH_STORAGE_KEY = 'studio_branch';

/** Names the API accepts for a branch. */
export const BRANCH_NAME_PATTERN = /^[a-z][a-z0-9_-]{1,39}$/;

/**
 * The database branch the Studio works on, or null for the main database.
 * Kept for the browser tab (sessionStorage): another tab, or a new session,
 * starts on the main database again. `studioBranchInterceptor` sends it as
 * `X-Branch` to the SQL editor, the schema designer and the row policies
 * only; nothing else of the application ever reads a branch.
 */
@Injectable({ providedIn: 'root' })
export class StudioBranchService {
  private readonly selected = signal<string | null>(this.restore());

  /** Name of the selected branch (null: the main database). */
  readonly current = this.selected.asReadonly();

  select(name: string | null): void {
    const value = name !== null && BRANCH_NAME_PATTERN.test(name) ? name : null;
    this.selected.set(value);
    try {
      if (value === null) {
        sessionStorage.removeItem(STUDIO_BRANCH_STORAGE_KEY);
      } else {
        sessionStorage.setItem(STUDIO_BRANCH_STORAGE_KEY, value);
      }
    } catch {
      // Without storage the choice lives as long as the page.
    }
  }

  private restore(): string | null {
    try {
      const value = sessionStorage.getItem(STUDIO_BRANCH_STORAGE_KEY);
      return value !== null && BRANCH_NAME_PATTERN.test(value) ? value : null;
    } catch {
      return null;
    }
  }
}
