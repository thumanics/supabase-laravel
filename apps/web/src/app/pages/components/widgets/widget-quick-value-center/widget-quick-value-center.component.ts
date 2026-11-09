import {
  ChangeDetectionStrategy,
  Component,
  Input,
  OnInit,
  input
} from '@angular/core';
import { MatTooltipModule } from '@angular/material/tooltip';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { NgClass } from '@angular/common';

@Component({
  selector: 'vex-widget-quick-value-center',
  templateUrl: './widget-quick-value-center.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [NgClass, MatIconModule, MatButtonModule, MatTooltipModule]
})
export class WidgetQuickValueCenterComponent implements OnInit {
  readonly icon = input.required<string>();
  readonly value = input.required<string>();
  readonly label = input.required<string>();
  /** Trend in %, shown only when given. */
  @Input() change?: number | null;
  @Input() helpText?: string;
  readonly iconClass = input<string>();

  ngOnInit() {}
}
