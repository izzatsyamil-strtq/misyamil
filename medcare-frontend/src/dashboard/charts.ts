import type ApexCharts from 'apexcharts';
import type { RevenueByDoctor } from '../api/types';

/** Colours come from the CSS tokens in app.css, so they follow the theme. */
export interface Palette {
  primary: string;
  success: string;
  warning: string;
  grid: string;
  label: string;
  font: string;
}

function cssVar(name: string, fallback: string): string {
  const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return value || fallback;
}

export function readPalette(): Palette {
  return {
    primary: cssVar('--primary', '#7958d3'),
    success: cssVar('--success', '#5ec269'),
    warning: cssVar('--warning', '#efbc50'),
    grid: cssVar('--chart-grid', '#ebedf1'),
    label: cssVar('--chart-label', '#8486a4'),
    font: cssVar('--font-sans', 'sans-serif'),
  };
}

const money = (value: number): string =>
  value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** Grouped columns: billed vs collected per doctor. Charts use *_cents / 100 for display only. */
export function revenueByDoctorOptions(rows: RevenueByDoctor[], p: Palette): ApexCharts.ApexOptions {
  return {
    chart: {
      type: 'bar',
      height: 320,
      background: 'transparent',
      foreColor: p.label,
      fontFamily: p.font,
      toolbar: { show: false },
    },
    series: [
      { name: 'Billed', data: rows.map((row) => row.billed_cents / 100) },
      { name: 'Collected', data: rows.map((row) => row.collected_cents / 100) },
    ],
    xaxis: { categories: rows.map((row) => row.doctor) },
    colors: [p.primary, p.success],
    plotOptions: { bar: { columnWidth: '45%', borderRadius: 4 } },
    dataLabels: { enabled: false },
    stroke: { show: true, width: 2, colors: ['transparent'] },
    grid: { borderColor: p.grid, strokeDashArray: 4 },
    legend: { position: 'bottom' },
    yaxis: { labels: { formatter: (value: number) => money(value) } },
    tooltip: { y: { formatter: (value: number) => money(value) } },
    noData: { text: 'No revenue data for this period' },
  };
}

/** Donut: how much of the billed amount is collected vs still outstanding. */
export function collectionSplitOptions(
  collectedCents: number,
  outstandingCents: number,
  p: Palette,
): ApexCharts.ApexOptions {
  return {
    chart: {
      type: 'donut',
      height: 320,
      background: 'transparent',
      foreColor: p.label,
      fontFamily: p.font,
    },
    series: [collectedCents / 100, outstandingCents / 100],
    labels: ['Collected', 'Outstanding'],
    colors: [p.success, p.warning],
    legend: { position: 'bottom' },
    dataLabels: { enabled: false },
    plotOptions: { pie: { donut: { size: '68%' } } },
    stroke: { width: 0 },
    tooltip: { y: { formatter: (value: number) => money(value) } },
    noData: { text: 'No revenue data for this period' },
  };
}
