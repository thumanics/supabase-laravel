import { Component, Input, Output, EventEmitter, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { MatTooltipModule } from '@angular/material/tooltip';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { Menu, MenuDescription } from 'src/app/interfaces/Menu';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { stagger40ms } from '@vex/animations/stagger.animation';

@Component({
  selector: 'vex-menu-card',
  standalone: true,
  imports: [CommonModule, MatIconModule, MatTooltipModule, TranslateModule],
  templateUrl: './menu-card.component.html',
  styleUrls: ['./menu-card.component.scss'],
  animations: [fadeInUp400ms, stagger40ms]
})
export class MenuCardComponent {
  @Input() menus: Menu[] = [];
  @Output() menuClick = new EventEmitter<Menu>();

  private translate = inject(TranslateService);

  onMenuClick(menu: Menu): void {
    if (menu.disable === 1) {
      this.menuClick.emit(menu);
    }
  }

  /**
   * Get the description for the current locale
   */
  getMenuDescription(menu: Menu): string | null {
    if (!menu.description) {
      return null;
    }

    const currentLang = this.translate.currentLang || 'fr';
    const descriptions = menu.description as MenuDescription;

    // Return description for current language, fallback to French, then null
    return descriptions[currentLang as keyof MenuDescription] ||
           descriptions['fr'] ||
           null;
  }

  getMenuColor(menu: Menu): string {
    return menu.disable === 1 ? menu.color : '#9ca3af';
  }

  getMenuGradient(menu: Menu): string {
    if (menu.disable !== 1) {
      return 'linear-gradient(to right, #9ca3af, #d1d5db)';
    }
    const baseColor = menu.color || '#3b82f6';
    return `linear-gradient(to right, ${baseColor}, ${this.adjustColor(baseColor, 20)})`;
  }

  getMenuBackground(menu: Menu): string {
    if (menu.disable !== 1) {
      return '#f3f4f6';
    }
    const baseColor = menu.color || '#3b82f6';
    return `${baseColor}15`;
  }

  getIconColor(menu: Menu): string {
    if (menu.disable !== 1) {
      return '#9ca3af';
    }
    return menu.color || '#3b82f6';
  }

  private adjustColor(hex: string, percent: number): string {
    const num = parseInt(hex.replace('#', ''), 16);
    const amt = Math.round(2.55 * percent);
    const R = (num >> 16) + amt;
    const G = ((num >> 8) & 0x00ff) + amt;
    const B = (num & 0x0000ff) + amt;
    return (
      '#' +
      (
        0x1000000 +
        (R < 255 ? (R < 1 ? 0 : R) : 255) * 0x10000 +
        (G < 255 ? (G < 1 ? 0 : G) : 255) * 0x100 +
        (B < 255 ? (B < 1 ? 0 : B) : 255)
      )
        .toString(16)
        .slice(1)
    );
  }
}
