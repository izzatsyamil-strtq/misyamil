<script lang="ts">
  import type { InvoiceListParams, InvoiceStatus } from '../../../api/types';
  import { humanize } from '../../labels';

  interface Props {
    filters: InvoiceListParams;
  }

  let { filters = $bindable() }: Props = $props();

  const STATUSES: (InvoiceStatus | '')[] = ['', 'unpaid', 'partial', 'paid', 'void'];
</script>

<div class="dash-filter-bar">
  <div class="form-group">
    <label class="form-label" for="invoice-status">Status</label>
    <select id="invoice-status" class="form-control" bind:value={filters.status}>
      {#each STATUSES as status (status)}
        <option value={status}>{status === '' ? 'All statuses' : humanize(status)}</option>
      {/each}
    </select>
  </div>
</div>
