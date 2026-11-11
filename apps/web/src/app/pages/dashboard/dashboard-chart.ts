import { DashboardLoginDay } from './admin-dashboard.service';

export interface ChartBar {
  date: string;
  count: number;
  /** Height of the bar, in percent of the scale. */
  height: number;
  /** Only the highest bar carries its value. */
  peak: boolean;
}

export interface BarChart {
  bars: ChartBar[];
  /** Top of the scale: a round number at or above the highest value. */
  scale: number;
  /** The highest day, null when every day is at zero. */
  peak: ChartBar | null;
  total: number;
}

/** The next "round" number (1, 2 or 5 times a power of ten), at least 4. */
export function niceScale(max: number): number {
  if (max <= 4) {
    return 4;
  }

  const magnitude = 10 ** Math.floor(Math.log10(max));
  const step = [1, 2, 5, 10].find((factor) => factor * magnitude >= max) ?? 10;

  return step * magnitude;
}

/**
 * One bar per day. The first of the highest days is the peak, the only bar
 * that is labelled; no bar is one when nobody signed in.
 */
export function buildBarChart(days: DashboardLoginDay[]): BarChart {
  const max = days.reduce((highest, day) => Math.max(highest, day.count), 0);
  const scale = niceScale(max);
  const peakIndex = max > 0 ? days.findIndex((day) => day.count === max) : -1;

  const bars = days.map((day, index) => ({
    date: day.date,
    count: day.count,
    height: Math.round((day.count / scale) * 1000) / 10,
    peak: index === peakIndex
  }));

  return {
    bars,
    scale,
    peak: peakIndex >= 0 ? bars[peakIndex] : null,
    total: days.reduce((sum, day) => sum + day.count, 0)
  };
}

/** A `YYYY-MM-DD` day as a local date (never shifted by the time zone). */
export function parseDay(date: string): Date {
  const [year, month, day] = date.split('-').map(Number);

  return new Date(year, (month || 1) - 1, day || 1);
}
