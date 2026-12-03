<script lang="ts">
  import {
    APPOINTMENT_STATUSES, VISIT_TYPES,
    type AppointmentListParams, type AppointmentStatus, type VisitType,
  } from '../../../api/types';
  import { humanize } from '../../labels';

  interface Props {
    filters: AppointmentListParams;
  }

  let { filters = $bindable() }: Props = $props();

  const statuses: (AppointmentStatus | '')[] = ['', ...APPOINTMENT_STATUSES];
  const visitTypes: (VisitType | '')[] = ['', ...VISIT_TYPES];
</script>

<div class="dash-filter-bar">
  <div class="form-group">
    <label class="form-label" for="appointment-status">Status</label>
    <select id="appointment-status" class="form-control" bind:value={filters.status}>
      {#each statuses as status (status)}
        <option value={status}>{status === '' ? 'All statuses' : humanize(status)}</option>
      {/each}
    </select>
  </div>
  <div class="form-group">
    <label class="form-label" for="appointment-visit">Visit type</label>
    <select id="appointment-visit" class="form-control" bind:value={filters.visit_type}>
      {#each visitTypes as visit (visit)}
        <option value={visit}>{visit === '' ? 'All visit types' : humanize(visit)}</option>
      {/each}
    </select>
  </div>
</div>
