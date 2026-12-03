<script lang="ts">
  import type { PatientSearchParams, PatientStatus } from '../../../api/types';
  import { humanize } from '../../labels';

  interface Props {
    filters: PatientSearchParams;
  }

  let { filters = $bindable() }: Props = $props();

  const STATUSES: (PatientStatus | '')[] = ['', 'active', 'pending', 'inactive', 'archived'];
</script>

<div class="dash-filter-bar">
  <div class="form-group">
    <label class="form-label" for="patient-search">Search</label>
    <input
      id="patient-search"
      class="form-control dash-search"
      type="search"
      placeholder="Name or MRN"
      autocomplete="off"
      bind:value={filters.q}
    />
  </div>
  <div class="form-group">
    <label class="form-label" for="patient-status">Status</label>
    <select id="patient-status" class="form-control" bind:value={filters.status}>
      {#each STATUSES as status (status)}
        <option value={status}>{status === '' ? 'All statuses' : humanize(status)}</option>
      {/each}
    </select>
  </div>
</div>
