<script lang="ts">
  import StateBox from '../ui/StateBox.svelte';
  import type { RevenueByDoctor } from '../../../api/types';
  import { formatCents, formatCount } from '../../format';

  interface Props {
    doctors: RevenueByDoctor[];
  }

  let { doctors }: Props = $props();

  // Totals are summed from the *_cents fields, so no float maths.
  const sums = $derived(
    doctors.reduce(
      (acc, row) => ({
        billed: acc.billed + row.billed_cents,
        collected: acc.collected + row.collected_cents,
        invoices: acc.invoices + row.invoices.length,
      }),
      { billed: 0, collected: 0, invoices: 0 },
    ),
  );
</script>

{#if doctors.length === 0}
  <StateBox kind="empty" title="No revenue to show" message="No invoices match this period." />
{:else}
  <div class="table-wrap">
    <table class="dash-table">
      <thead>
        <tr>
          <th scope="col">Doctor</th>
          <th scope="col" class="num">Invoices</th>
          <th scope="col" class="num">Billed</th>
          <th scope="col" class="num">Collected</th>
          <th scope="col" class="num">Outstanding</th>
        </tr>
      </thead>
      <tbody>
        {#each doctors as row (row.doctor)}
          <tr>
            <td>{row.doctor}</td>
            <td class="num">{formatCount(row.invoices.length)}</td>
            <td class="num">{row.billed}</td>
            <td class="num">{row.collected}</td>
            <td class="num">{formatCents(row.billed_cents - row.collected_cents)}</td>
          </tr>
        {/each}
      </tbody>
      <tfoot>
        <tr>
          <td>Total</td>
          <td class="num">{formatCount(sums.invoices)}</td>
          <td class="num">{formatCents(sums.billed)}</td>
          <td class="num">{formatCents(sums.collected)}</td>
          <td class="num">{formatCents(sums.billed - sums.collected)}</td>
        </tr>
      </tfoot>
    </table>
  </div>
{/if}
