<script lang="ts">
  import StatusBadge from '../ui/StatusBadge.svelte';
  import StateBox from '../ui/StateBox.svelte';
  import type { AppointmentListItem } from '../../../api/types';
  import { formatClinicDateTime, formatMoney } from '../../format';
  import { appointmentStatusTone, humanize } from '../../labels';

  interface Props {
    rows: AppointmentListItem[];
  }

  let { rows }: Props = $props();
</script>

{#if rows.length === 0}
  <StateBox kind="empty" title="No appointments found" message="Try different filters." />
{:else}
  <div class="table-wrap">
    <table class="dash-table">
      <thead>
        <tr>
          <th scope="col">Date and time</th>
          <th scope="col">Patient</th>
          <th scope="col">MRN</th>
          <th scope="col">Doctor</th>
          <th scope="col">Visit type</th>
          <th scope="col" class="num">Fee</th>
          <th scope="col">Status</th>
        </tr>
      </thead>
      <tbody>
        {#each rows as appointment (appointment.id)}
          <tr>
            <td>{formatClinicDateTime(appointment.appointment_date)}</td>
            <td>{appointment.first_name} {appointment.last_name}</td>
            <td>{appointment.mrn}</td>
            <td>{appointment.doctor_name}</td>
            <td>{humanize(appointment.visit_type)}</td>
            <td class="num">{formatMoney(appointment.consultation_fee)}</td>
            <td>
              <StatusBadge
                label={humanize(appointment.status)}
                tone={appointmentStatusTone(appointment.status)}
              />
            </td>
          </tr>
        {/each}
      </tbody>
    </table>
  </div>
{/if}
