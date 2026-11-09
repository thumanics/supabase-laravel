import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  NgZone,
  OnChanges,
  OnDestroy,
  OnInit,
  SimpleChanges,
  inject,
  input,
  viewChild
} from '@angular/core';
import { asapScheduler } from 'rxjs';
// @ts-ignore
import ApexCharts from 'apexcharts';

export interface ApexOptions {
  annotations?: ApexAnnotations;
  chart?: ApexChart;
  colors?: any[];
  dataLabels?: ApexDataLabels;
  fill?: ApexFill;
  grid?: ApexGrid;
  labels?: string[] | number[];
  legend?: ApexLegend;
  markers?: ApexMarkers;
  noData?: ApexNoData;
  plotOptions?: ApexPlotOptions;
  responsive?: ApexResponsive[];
  series?: ApexAxisChartSeries | ApexNonAxisChartSeries;
  states?: ApexStates;
  stroke?: ApexStroke;
  subtitle?: ApexTitleSubtitle;
  theme?: ApexTheme;
  title?: ApexTitleSubtitle;
  tooltip?: ApexTooltip;
  xaxis?: ApexXAxis;
  yaxis?: ApexYAxis | ApexYAxis[];
}

@Component({
  selector: 'vex-chart',
  template: ` <div #chart></div> `,
  changeDetection: ChangeDetectionStrategy.OnPush,
  standalone: true
})
export class VexChartComponent implements OnInit, OnChanges, OnDestroy {
  private ngZone = inject(NgZone);

  readonly options = input<ApexOptions>({});
  readonly series = input<ApexAxisChartSeries | ApexNonAxisChartSeries>([]);
  readonly autoUpdateSeries = input(true);
  public chart?: ApexCharts;
  private readonly chartElement = viewChild<ElementRef>('chart');

  private destroyed = false;

  ngOnInit() {
    asapScheduler.schedule(() => {
      this._createElement();
    });
  }

  /**
   * The chart was never destroyed with the component: ApexCharts kept its
   * window-resize listener and redrew charts detached from the page (after
   * leaving the analytics page), logging "translate(NaN, 0)" errors.
   */
  ngOnDestroy(): void {
    this.destroyed = true;
    this.chart?.destroy();
    this.chart = undefined;
  }

  ngOnChanges(changes: SimpleChanges): void {
    asapScheduler.schedule(() => {
      if (this.destroyed) {
        return;
      }
      if (
        this.autoUpdateSeries() &&
        Object.keys(changes).filter((c) => c !== 'series').length === 0
      ) {
        this.chart?.updateSeries(this.series(), true);
        return;
      }

      this._createElement();
    });
  }

  public render(): void {
    this.chart?.render();
  }

  private _createElement() {
    if (this.destroyed) {
      return;
    }
    const series = this.series();
    if (series) {
      this.options().series = series;
    }

    if (this.chart) {
      this.chart.destroy();
    }

    // Skip rendering if series is empty or invalid
    if (!series || (Array.isArray(series) && series.length === 0)) {
      return;
    }

    // Validate series data to prevent NaN errors
    const hasValidData = this.validateSeriesData(series);
    if (!hasValidData) {
      return;
    }

    this.ngZone.runOutsideAngular(() => {
      const chartElement = this.chartElement();
      if (!chartElement) {
        return;
      }

      this.chart = new ApexCharts(
        chartElement.nativeElement,
        this.options()
      );

      this.render();
    });
  }

  private validateSeriesData(
    series: ApexAxisChartSeries | ApexNonAxisChartSeries
  ): boolean {
    if (!series || !Array.isArray(series)) {
      return false;
    }

    // For non-axis charts (pie, donut, radialBar) - series is number[]
    if (series.length > 0 && typeof series[0] === 'number') {
      return series.every(
        (val) => typeof val === 'number' && !isNaN(val as number)
      );
    }

    // For axis charts - series is { name: string, data: any[] }[]
    return series.every((s: any) => {
      if (!s.data || !Array.isArray(s.data)) {
        return false;
      }
      // Empty data array is valid but chart shouldn't render
      if (s.data.length === 0) {
        return false;
      }
      // Check for NaN values in data
      return s.data.every((d: any) => {
        if (typeof d === 'number') {
          return !isNaN(d);
        }
        if (typeof d === 'object' && d !== null) {
          // For {x, y} format
          const yVal = d.y;
          const xVal = d.x;
          return (
            (typeof yVal !== 'number' || !isNaN(yVal)) &&
            (typeof xVal !== 'number' || !isNaN(xVal))
          );
        }
        return true;
      });
    });
  }
}
