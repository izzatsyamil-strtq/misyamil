<script lang="ts">
  import PageHeader from '../components/layout/PageHeader.svelte';
  import ReportDateFilter from '../components/reports/ReportDateFilter.svelte';
  import RevenueTotalsCards from '../components/reports/RevenueTotalsCards.svelte';
  import DoctorRevenueTable from '../components/reports/DoctorRevenueTable.svelte';
  import ExportCsvButton from '../components/reports/ExportCsvButton.svelte';
  import RevenueByDoctorChart from '../components/charts/RevenueByDoctorChart.svelte';
  import CollectionSplitChart from '../components/charts/CollectionSplitChart.svelte';
  import Alert from '../components/ui/Alert.svelte';
  import StateBox from '../components/ui/StateBox.svelte';
  import { getRevenueReport } from '../../api/dashboard/reports';
  import { isCanceled } from '../../api/errors';
  import type { RevenueReport, RevenueReportParams } from '../../api/types';
  import { describeError } from '../errors';

  /** Dates typed in the inputs (not applied yet) */
  let from = $state('');
  let to = $state('');
  /** Dates the report is showing */
  let query = $state<RevenueReportParams>({});

  let report = $state.raw<RevenueReport | null>(null);
  let loading = $state(true);
  let error = $state<string | null>(null);
  let reloadKey = $state(0);

  const period = $derived(
    report?.from && report?.to ? `${report.from} to ${report.to}` : 'All dates',
  );

  $effect(() => {
    const params: RevenueReportParams = { from: query.from, to: query.to };
    void reloadKey;
    const controller = new AbortController();
    void load(params, controller.signal);
    return () => controller.abort();
  });

  async function load(params: RevenueReportParams, signal: AbortSignal): Promise<void> {
    loading = true;
    error = null;
    try {
      report = await getRevenueReport(params, { signal });
    } catch (e) {
      if (!isCanceled(e)) error = describeError(e);
    } finally {
      if (!signal.aborted) loading = false;
    }
  }

  function apply(): void {
    query = { from, to };
  }

  function clear(): void {
    from = '';
    to = '';
    query = {};
  }
</script>

<PageHeader title="Revenue report" subtitle={period}>
  {#snippet actions()}
    <ExportCsvButton params={query} />
  {/snippet}
</PageHeader>

<section class="card">
  <div class="dash-card-body">
    <ReportDateFilter bind:from bind:to onApply={apply} onClear={clear} />
  </div>
</section>

{#if loading && !report}
  <StateBox kind="loading" title="Loading report…" />
{:else if error && !report}
  <StateBox kind="error" title="The report could not be loaded" message={error} onRetry={() => reloadKey++} />
{:else if report}
  {#if error}
    <Alert level="danger" message={error} wrap />
  {/if}

  <RevenueTotalsCards totals={report.totals} />

  <div class="dash-grid-2">
    <RevenueByDoctorChart doctors={report.doctors} />
    <CollectionSplitChart totals={report.totals} />
  </div>

  <section class="card">
    <div class="card-header">
      <h2 class="dash-card-title">By doctor</h2>
    </div>
    <div class="dash-card-body">
      <DoctorRevenueTable doctors={report.doctors} />
    </div>
  </section>
{/if}
