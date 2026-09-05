import { ChangeDetectionStrategy, Component, Input } from '@angular/core';
import { CommonModule } from '@angular/common';
import { TranslateModule } from '@ngx-translate/core';

/**
 * A coloured chip whose classes and label key the caller resolves.
 *
 * Severity, alert status and report status all read as the same object on
 * screen, so they share one component rather than three near-identical copies.
 * `AssetStatusChipComponent` stays separate: it resolves its own colours from
 * an asset status and is used in a dozen places with a single input.
 */
@Component({
  selector: 'vex-semantic-chip',
  standalone: true,
  imports: [CommonModule, TranslateModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <span
      class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium leading-5 whitespace-nowrap"
      [ngClass]="chipClass">
      {{ labelKey | translate }}
    </span>
  `
})
export class SemanticChipComponent {
  /** Tailwind classes, from one of the `*ChipClass` helpers in the constants. */
  @Input({ required: true }) chipClass = '';

  /** Translation key, from one of the `*Label` helpers in the constants. */
  @Input({ required: true }) labelKey = 'assets.common.unknown';
}
