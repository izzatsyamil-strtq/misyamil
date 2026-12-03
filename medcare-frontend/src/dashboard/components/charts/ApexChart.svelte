<script lang="ts">
  import ApexCharts from 'apexcharts';

  interface Props {
    /** Full ApexCharts options. Pass a new object when the data changes. */
    options: ApexCharts.ApexOptions;
    /** Accessible name for the chart */
    label: string;
  }

  let { options, label }: Props = $props();

  let container = $state<HTMLDivElement>();
  let chart: ApexCharts | null = null;

  // Create the chart once, then push later option changes into it.
  $effect(() => {
    const node = container;
    const next = options;
    if (!node) return;
    if (chart) {
      void chart.updateOptions(next, false, true);
      return;
    }
    chart = new ApexCharts(node, next);
    void chart.render();
  });

  // Destroy the chart when the component unmounts.
  $effect(() => {
    return () => {
      chart?.destroy();
      chart = null;
    };
  });
</script>

<div class="chart-box" role="img" aria-label={label} bind:this={container}></div>
