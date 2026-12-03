<script lang="ts">
  import PageHeader from '../components/layout/PageHeader.svelte';
  import DashboardStats from '../components/dashboard/DashboardStats.svelte';
  import RevenueByDoctorChart from '../components/charts/RevenueByDoctorChart.svelte';
  import CollectionSplitChart from '../components/charts/CollectionSplitChart.svelte';
  import Alert from '../components/ui/Alert.svelte';
  import StateBox from '../components/ui/StateBox.svelte';
  import { getAppointmentSummary } from '../../api/dashboard/appointments';
  import { listInvoices } from '../../api/dashboard/billing';
  import { listPatients } from '../../api/dashboard/patients';
  import { getRevenueReport } from '../../api/dashboard/reports';
  import type { RevenueReport } from '../../api/types';
  import { settle } from '../errors';
  import { formatMoney } from '../format';

  interface Summary {
    report: RevenueReport | null;
    patients: number | null;
    scheduled: number | null;
    unpaid: number | null;
  }

  let summary = $state.raw<Summary>({ report: null, patients: null, scheduled: null, unpaid: null });
  let problems = $state.raw<string[]>([]);
  let loading = $state(true);
  let reloadKey = $state(0);

  $effect(() => {
    void reloadKey;
    const controller = new AbortController();
    void load(controller.signal);
    return () => controller.abort();
  });

  /** Each card loads on its own: one failing endpoint does not hide the others. */
  async function load(signal: AbortSignal): Promise<void> {
    loading = true;
    const [report, patients, appointments, unpaid] = await Promise.allSettled([
      getRevenueReport(undefined, { signal }),
      listPatients(undefined, { signal }),
      getAppointmentSummary({ signal }),
      listInvoices({ status: 'unpaid' }, { signal }),
    ]);
    if (signal.aborted) return;

    const failures: string[] = [];
    const reportValue = settle(report, failures);
    const patientsValue = settle(patients, failures);
    const appointmentsValue = settle(appointments, failures);
    const unpaidValue = settle(unpaid, failures);

    summary = {
      report: reportValue,
      patients: patientsValue ? patientsValue.meta.count : null,
      scheduled: appointmentsValue ? appointmentsValue.scheduled_count : null,
      unpaid: unpaidValue ? unpaidValue.meta.count : null,
    };
    problems = failures;
    loading = false;
  }
</script>

<PageHeader title="Dashboard" subtitle="Clinic overview">
  {#snippet actions()}
    <button type="button" class="btn btn-light btn-sm" onclick={() => reloadKey++} disabled={loading}>
      Refresh
    </button>
  {/snippet}
</PageHeader>

<DashboardStats
  patients={summary.patients}
  scheduled={summary.scheduled}
  unpaid={summary.unpaid}
  outstanding={summary.report ? formatMoney(summary.report.totals.outstanding) : null}
  {loading}
/>

{#each problems as message}
  <Alert level="warning" {message} wrap />
{/each}

<div class="dash-grid-2">
  {#if summary.report}
    <RevenueByDoctorChart doctors={summary.report.doctors} />
    <CollectionSplitChart totals={summary.report.totals} />
  {:else if loading}
    <StateBox kind="loading" title="Loading revenue…" />
  {:else}
    <StateBox
      kind="error"
      title="Revenue charts are unavailable"
      message="The revenue report could not be loaded."
      onRetry={() => reloadKey++}
    />
  {/if}
</div>
