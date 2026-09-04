import { ChangeDetectionStrategy, Component, Input } from '@angular/core';
import { CommonModule } from '@angular/common';
import { TranslateModule } from '@ngx-translate/core';
import { assetStatusLabel, statusChipClass } from '../assets.constants';

/** Coloured status chip used by the asset detail and portfolio overview. */
@Component({
  selector: 'vex-asset-status-chip',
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
export class AssetStatusChipComponent {
  @Input({ required: true }) status: string | null | undefined = null;

  get chipClass(): string {
    return statusChipClass(this.status);
  }

  get labelKey(): string {
    return assetStatusLabel(this.status) || 'assets.common.unknown';
  }
}
