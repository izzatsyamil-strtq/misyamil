<script lang="ts">
  import PageHeader from '../components/layout/PageHeader.svelte';
  import PatientFilters from '../components/patients/PatientFilters.svelte';
  import PatientTable from '../components/patients/PatientTable.svelte';
  import Alert from '../components/ui/Alert.svelte';
  import StateBox from '../components/ui/StateBox.svelte';
  import { listPatients } from '../../api/dashboard/patients';
  import { isCanceled } from '../../api/errors';
  import type { PatientListItem, PatientListMeta, PatientSearchParams } from '../../api/types';
  import { describeError } from '../errors';
  import { formatCount } from '../format';

  let filters = $state<PatientSearchParams>({ q: '', status: '' });
  let rows = $state.raw<PatientListItem[]>([]);
  let meta = $state.raw<PatientListMeta | null>(null);
  let loading = $state(true);
  let error = $state<string | null>(null);
  let reloadKey = $state(0);

  // Debounced search: typing does not send a request per key press, and old requests are cancelled.
  $effect(() => {
    const params: PatientSearchParams = { q: filters.q?.trim() ?? '', status: filters.status ?? '' };
    void reloadKey;
    const controller = new AbortController();
    const timer = setTimeout(() => void load(params, controller.signal), 300);
    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  });

  async function load(params: PatientSearchParams, signal: AbortSignal): Promise<void> {
    loading = true;
    error = null;
    try {
      const res = await listPatients(params, { signal });
      rows = res.data;
      meta = res.meta;
    } catch (e) {
      if (!isCanceled(e)) error = describeError(e);
    } finally {
      if (!signal.aborted) loading = false;
    }
  }
</script>

<PageHeader title="Patients" subtitle={meta ? `${formatCount(meta.count)} patients` : 'Loading patients…'}>
  {#snippet actions()}
    <button type="button" class="btn btn-light btn-sm" onclick={() => reloadKey++}>Refresh</button>
  {/snippet}
</PageHeader>

<section class="card">
  <div class="dash-card-body dash-stack">
    <PatientFilters bind:filters />

    {#if loading && rows.length === 0}
      <StateBox kind="loading" title="Loading patients…" />
    {:else if error && rows.length === 0}
      <StateBox kind="error" title="Patients could not be loaded" message={error} onRetry={() => reloadKey++} />
    {:else}
      {#if error}
        <Alert level="danger" message={error} wrap />
      {/if}
      <PatientTable {rows} />
    {/if}
  </div>
</section>
