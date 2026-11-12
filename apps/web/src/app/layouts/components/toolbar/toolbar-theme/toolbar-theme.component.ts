import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule } from '@angular/material/menu';
import { MatSnackBar } from '@angular/material/snack-bar';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { VEX_THEMES } from '@vex/config/config.token';
import { VexConfigService } from '@vex/config/vex-config.service';
import { SettingsService } from 'src/app/services/settings.service';

/**
 * Colour theme of the application, in the toolbar of the administrators:
 * the choice applies at once and is saved for every visitor.
 */
@Component({
  selector: 'vex-toolbar-theme',
  imports: [MatButtonModule, MatIconModule, MatMenuModule, MatTooltipModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <button
      mat-icon-button
      type="button"
      data-testid="theme-picker"
      [matMenuTriggerFor]="menu"
      [matTooltip]="'toolbar.theme' | translate"
      [attr.aria-label]="'toolbar.theme' | translate">
      <mat-icon svgIcon="mat:palette"></mat-icon>
    </button>
    <mat-menu #menu="matMenu" xPosition="before">
      @for (theme of themes; track theme.className) {
        <button
          mat-menu-item
          type="button"
          [attr.data-testid]="'theme-' + theme.className"
          [attr.aria-current]="theme.className === current() ? 'true' : null"
          (click)="choose(theme.className)">
          <span class="flex items-center gap-3">
            <span [class]="theme.className + ' theme-dot'" aria-hidden="true"></span>
            <span class="flex-auto">{{ theme.name }}</span>
            @if (theme.className === current()) {
              <mat-icon svgIcon="mat:check" class="icon-sm m-0"></mat-icon>
            }
          </span>
        </button>
      }
    </mat-menu>
  `,
  styles: `
    /* Each dot carries its own theme class, so it shows that theme's primary. */
    .theme-dot {
      background: rgb(var(--vex-color-primary-600));
      border-radius: 999px;
      display: block;
      flex: none;
      height: 14px;
      width: 14px;
    }
  `
})
export class ToolbarThemeComponent {
  private readonly config = inject(VexConfigService);
  private readonly settings = inject(SettingsService);
  private readonly snackbar = inject(MatSnackBar);
  private readonly translate = inject(TranslateService);

  readonly themes = inject(VEX_THEMES);
  readonly current = toSignal(this.config.select((config) => config.style.themeClassName));

  choose(className: string): void {
    const previous = this.current();
    if (className === previous) {
      return;
    }
    const theme = className.replace('vex-theme-', '');
    this.apply(className);
    this.settings.updateTheme(theme).subscribe({
      next: () => {
        const shared = this.settings.setting;
        if (shared) {
          this.settings.setting = { ...shared, site_theme: theme };
        }
      },
      error: () => {
        // Refused or offline: the previous theme comes back.
        if (previous) {
          this.apply(previous);
        }
        this.snackbar.open(this.translate.instant('studio_ops.common.error'), undefined, { duration: 5000 });
      }
    });
  }

  private apply(themeClassName: string): void {
    this.config.updateConfig({ style: { themeClassName } });
  }
}
