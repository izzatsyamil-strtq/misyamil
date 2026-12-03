<script lang="ts">
  import ApexChart from './ApexChart.svelte';
  import { readPalette, revenueByDoctorOptions } from '../../charts';
  import type { RevenueByDoctor } from '../../../api/types';

  interface Props {
    doctors: RevenueByDoctor[];
  }

  let { doctors }: Props = $props();

  const options = $derived(revenueByDoctorOptions(doctors, readPalette()));
</script>

<section class="card">
  <div class="card-header">
    <h2 class="dash-card-title">Billed vs collected by doctor</h2>
  </div>
  <div class="dash-card-body">
    {#if doctors.length === 0}
      <p class="dash-hint">No invoices in this period.</p>
    {:else}
      <ApexChart {options} label="Column chart of billed and collected amounts for each doctor" />
    {/if}
  </div>
</section>
