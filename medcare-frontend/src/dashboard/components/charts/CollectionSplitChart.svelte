<script lang="ts">
  import ApexChart from './ApexChart.svelte';
  import { collectionSplitOptions, readPalette } from '../../charts';
  import type { RevenueTotals } from '../../../api/types';

  interface Props {
    totals: RevenueTotals;
  }

  let { totals }: Props = $props();

  const options = $derived(
    collectionSplitOptions(totals.collected_cents, totals.outstanding_cents, readPalette()),
  );
  const empty = $derived(totals.billed_cents === 0);
</script>

<section class="card">
  <div class="card-header">
    <h2 class="dash-card-title">Collected vs outstanding</h2>
  </div>
  <div class="dash-card-body">
    {#if empty}
      <p class="dash-hint">No invoices in this period.</p>
    {:else}
      <ApexChart {options} label="Donut chart of collected and outstanding revenue" />
    {/if}
  </div>
</section>
