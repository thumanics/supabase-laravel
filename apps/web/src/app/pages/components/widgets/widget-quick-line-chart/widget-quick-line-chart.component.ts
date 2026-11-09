import {
  ChangeDetectionStrategy,
  Component,
  OnInit,
  input
} from '@angular/core';
import {
  ApexOptions,
  VexChartComponent
} from '@vex/components/vex-chart/vex-chart.component';
import { defaultChartOptions } from '@vex/utils/default-chart-options';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { NgClass } from '@angular/common';

@Component({
  selector: 'vex-widget-quick-line-chart',
  templateUrl: './widget-quick-line-chart.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [NgClass, MatIconModule, VexChartComponent, MatButtonModule]
})
export class WidgetQuickLineChartComponent implements OnInit {
  readonly icon = input.required<string>();
  readonly value = input.required<string>();
  readonly label = input.required<string>();
  readonly iconClass = input<string>();
  readonly options = input<ApexOptions>(
    defaultChartOptions({
      chart: {
        type: 'area',
        height: 100
      }
    })
  );
  readonly series = input<ApexNonAxisChartSeries | ApexAxisChartSeries>([]);

  ngOnInit() {}
}
