import {
  ChangeDetectionStrategy,
  Component,
  Input,
  OnInit
} from '@angular/core';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { NgClass, NgIf } from '@angular/common';

@Component({
    selector: 'vex-widget-quick-value-center',
    templateUrl: './widget-quick-value-center.component.html',
    changeDetection: ChangeDetectionStrategy.OnPush,
    imports: [
        NgClass,
        MatIconModule,
        NgIf,
        MatButtonModule,
        MatTooltipModule
    ]
})
export class WidgetQuickValueCenterComponent implements OnInit {
  @Input({ required: true }) icon!: string;
  @Input({ required: true }) value!: string;
  @Input({ required: true }) label!: string;
  /** Trend in %, shown only when given. */
  @Input() change?: number | null;
  @Input() helpText?: string;
  @Input() iconClass?: string;

  ngOnInit() {}
}
