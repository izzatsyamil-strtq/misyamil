<script lang="ts">
  import CalendarDays from '@lucide/svelte/icons/calendar-days';
  import Wallet from '@lucide/svelte/icons/wallet';
  import PageHeader from '../components/layout/PageHeader.svelte';
  import AppointmentFilters from '../components/appointments/AppointmentFilters.svelte';
  import AppointmentTable from '../components/appointments/AppointmentTable.svelte';
  import Alert from '../components/ui/Alert.svelte';
  import StateBox from '../components/ui/StateBox.svelte';
  import StatCard from '../components/ui/StatCard.svelte';
  import { listAppointments } from '../../api/dashboard/appointments';
  import { isCanceled } from '../../api/errors';
  import type {
    AppointmentListItem, AppointmentListMeta, AppointmentListParams,
  } from '../../api/types';
  import { describeError } from '../errors';
  import { formatCount, formatMoney } from '../format';

  let filters = $state<AppointmentListParams>({ status: '', visit_type: '' });
  let rows = $state.raw<AppointmentListItem[]>([]);
  let meta = $state.raw<AppointmentListMeta | null>(null);
  let loading = $state(true);
  let error = $state<string | null>(null);
  let reloadKey = $state(0);

  $effect(() => {
    const params: AppointmentListParams = {
      status: filters.status ?? '',
      visit_type: filters.visit_type ?? '',
    };
    void reloadKey;
    const controller = new AbortController();
    void load(params, controller.signal);
    return () => controller.abort();
  });

  async function load(params: AppointmentListParams, signal: AbortSignal): Promise<void> {
    loading = true;
    error = null;
    try {
      const res = await listAppointments(params, { signal });
      rows = res.data;
      meta = res.meta;
    } catch (e) {
      if (!isCanceled(e)) error = describeError(e);
    } finally {
      if (!signal.aborted) loading = false;
    }
  }
</script>

<PageHeader
  title="Appointments"
  subtitle={meta?.scope === 'doctor' ? 'Showing your own appointments' : 'All clinic appointments, newest first'}
>
  {#snippet actions()}
    <button type="button" class="btn btn-light btn-sm" onclick={() => reloadKey++}>Refresh</button>
  {/snippet}
</PageHeader>

<div class="dash-grid-2">
  <StatCard
    label="Scheduled (whole clinic)"
    value={meta ? formatCount(meta.summary.scheduled_count) : '—'}
    icon={CalendarDays}
    variant="info"
    loading={meta === null && loading}
  />
  <StatCard
    label="Projected fees (whole clinic)"
    value={meta ? formatMoney(meta.summary.projected_fees) : '—'}
    icon={Wallet}
    variant="success"
    loading={meta === null && loading}
  />
</div>

<section class="card">
  <div class="dash-card-body dash-stack">
    <AppointmentFilters bind:filters />

    {#if loading && rows.length === 0}
      <StateBox kind="loading" title="Loading appointments…" />
    {:else if error && rows.length === 0}
      <StateBox
        kind="error"
        title="Appointments could not be loaded"
        message={error}
        onRetry={() => reloadKey++}
      />
    {:else}
      {#if error}
        <Alert level="danger" message={error} wrap />
      {/if}
      <AppointmentTable {rows} />
    {/if}
  </div>
</section>
