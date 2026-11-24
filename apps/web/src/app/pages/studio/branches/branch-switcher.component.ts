import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule } from '@angular/material/menu';
import { Router } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { StudioBranchService } from 'src/app/core/branches/studio-branch.service';
import { Branch, BranchesService } from './branches.service';

/**
 * The branch selector of the Studio bar (SQL editor, tables, row policies):
 * shows which database the screen works on and lets an administrator switch
 * between the main database and a ready branch. The list is asked only when
 * the menu opens; switching reloads the page so that everything shown
 * comes from the chosen database (the choice is kept for the browser tab).
 */
@Component({
  selector: 'vex-studio-branch-switcher',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatIconModule, MatMenuModule, TranslateModule],
  template: `
    <button
      mat-stroked-button
      type="button"
      data-testid="branch-switcher"
      [class.branch-switcher--on]="current() !== null"
      [matMenuTriggerFor]="menu"
      (menuOpened)="load()">
      <mat-icon>call_split</mat-icon>
      {{ current() ?? ('studio_branches.switcher.main' | translate) }}
    </button>
    <mat-menu #menu="matMenu">
      <p class="sp-note branch-switcher__note">{{ 'studio_branches.switcher.note' | translate }}</p>
      <button mat-menu-item type="button" data-testid="branch-option-main" (click)="choose(null)">
        <mat-icon>{{ current() === null ? 'radio_button_checked' : 'radio_button_unchecked' }}</mat-icon>
        {{ 'studio_branches.switcher.main' | translate }}
      </button>
      @for (branch of branches(); track branch.name) {
        <button mat-menu-item type="button" [attr.data-testid]="'branch-option-' + branch.name" (click)="choose(branch.name)">
          <mat-icon>{{ current() === branch.name ? 'radio_button_checked' : 'radio_button_unchecked' }}</mat-icon>
          {{ branch.name }}
        </button>
      }
      <button mat-menu-item type="button" data-testid="branch-manage" (click)="manage()">
        <mat-icon>settings</mat-icon>
        {{ 'studio_branches.switcher.manage' | translate }}
      </button>
    </mat-menu>
  `,
  styles: `
    .branch-switcher--on {
      border-color: currentColor;
      color: #b45309;
    }

    .branch-switcher__note {
      margin: 0;
      max-width: 320px;
      padding: 8px 16px;
    }
  `
})
export class BranchSwitcherComponent {
  private readonly api = inject(BranchesService);
  private readonly selection = inject(StudioBranchService);
  private readonly router = inject(Router);
  private readonly document = inject(DOCUMENT);

  protected readonly current = this.selection.current;
  /** The branches the Studio may work on (ready, not expired). */
  protected readonly branches = signal<Branch[]>([]);

  async load(): Promise<void> {
    const { data } = await this.api.list();
    this.branches.set((data?.branches ?? []).filter((branch) => branch.status === 'ready' && !branch.expired));
  }

  choose(name: string | null): void {
    if (name === this.current()) {
      return;
    }
    this.selection.select(name);
    this.reload();
  }

  /** The page is loaded again: nothing read from the other database stays on the screen. */
  protected reload(): void {
    this.document.defaultView?.location.reload();
  }

  manage(): void {
    void this.router.navigateByUrl('/index/studio/branches');
  }
}
