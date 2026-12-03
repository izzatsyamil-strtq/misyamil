<script lang="ts">
  import StatusBadge from '../ui/StatusBadge.svelte';
  import StateBox from '../ui/StateBox.svelte';
  import type { Gender, PatientListItem } from '../../../api/types';
  import { humanize, patientStatusTone } from '../../labels';

  interface Props {
    rows: PatientListItem[];
  }

  let { rows }: Props = $props();

  const GENDER_LABELS: Record<Gender, string> = { M: 'Male', F: 'Female', O: 'Other' };
</script>

{#if rows.length === 0}
  <StateBox kind="empty" title="No patients found" message="Try a different name, MRN or status." />
{:else}
  <div class="table-wrap">
    <table class="dash-table">
      <thead>
        <tr>
          <th scope="col">MRN</th>
          <th scope="col">Name</th>
          <th scope="col">Date of birth</th>
          <th scope="col">Gender</th>
          <th scope="col">Phone</th>
          <th scope="col">Insurance</th>
          <th scope="col">Status</th>
        </tr>
      </thead>
      <tbody>
        {#each rows as patient (patient.id)}
          <tr>
            <td>{patient.mrn}</td>
            <td>{patient.full_name}</td>
            <td>{patient.dob ?? '—'}</td>
            <td>{GENDER_LABELS[patient.gender] ?? '—'}</td>
            <td>{patient.phone ?? '—'}</td>
            <td>{patient.insurance_provider ?? '—'}</td>
            <td>
              <StatusBadge label={humanize(patient.status)} tone={patientStatusTone(patient.status)} />
            </td>
          </tr>
        {/each}
      </tbody>
    </table>
  </div>
{/if}
