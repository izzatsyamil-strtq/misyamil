<script lang="ts">
  import Receipt from '@lucide/svelte/icons/receipt';
  import Wallet from '@lucide/svelte/icons/wallet';
  import PageHeader from '../components/layout/PageHeader.svelte';
  import InvoiceFilters from '../components/billing/InvoiceFilters.svelte';
  import InvoiceTable from '../components/billing/InvoiceTable.svelte';
  import Alert from '../components/ui/Alert.svelte';
  import StateBox from '../components/ui/StateBox.svelte';
  import StatCard from '../components/ui/StatCard.svelte';
  import { remainingCents } from '../../api/money';
  import { listInvoices } from '../../api/dashboard/billing';
  import { isCanceled } from '../../api/errors';
  import type { InvoiceListItem, InvoiceListMeta, InvoiceListParams } from '../../api/types';
  import { describeError } from '../errors';
  import { formatCents, formatCount } from '../format';

  let filters = $state<InvoiceListParams>({ status: '' });
  let rows = $state.raw<InvoiceListItem[]>([]);
  let meta = $state.raw<InvoiceListMeta | null>(null);
  let loading = $state(true);
  let error = $state<string | null>(null);
  let reloadKey = $state(0);

  /** Balance of the invoices in this list. Void invoices are not owed, so they are skipped. */
  const balanceCents = $derived(
    rows.reduce((sum, invoice) => (invoice.status === 'void' ? sum : sum + remainingCents(invoice)), 0),
  );

  $effect(() => {
    const params: InvoiceListParams = { status: filters.status ?? '' };
    void reloadKey;
    const controller = new AbortController();
    void load(params, controller.signal);
    return () => controller.abort();
  });

  async function load(params: InvoiceListParams, signal: AbortSignal): Promise<void> {
    loading = true;
    error = null;
    try {
      const res = await listInvoices(params, { signal });
      rows = res.data;
      meta = res.meta;
    } catch (e) {
      if (!isCanceled(e)) error = describeError(e);
    } finally {
      if (!signal.aborted) loading = false;
    }
  }
</script>

<PageHeader title="Billing" subtitle="Invoices, highest amount due first">
  {#snippet actions()}
    <button type="button" class="btn btn-light btn-sm" onclick={() => reloadKey++}>Refresh</button>
  {/snippet}
</PageHeader>

<div class="dash-grid-2">
  <StatCard
    label="Invoices in list"
    value={meta ? formatCount(meta.count) : '—'}
    icon={Receipt}
    variant="primary"
    loading={meta === null && loading}
  />
  <StatCard
    label="Balance in list"
    value={formatCents(balanceCents)}
    icon={Wallet}
    variant="warning"
    loading={meta === null && loading}
  />
</div>

<section class="card">
  <div class="dash-card-body dash-stack">
    <InvoiceFilters bind:filters />

    {#if loading && rows.length === 0}
      <StateBox kind="loading" title="Loading invoices…" />
    {:else if error && rows.length === 0}
      <StateBox kind="error" title="Invoices could not be loaded" message={error} onRetry={() => reloadKey++} />
    {:else}
      {#if error}
        <Alert level="danger" message={error} wrap />
      {/if}
      <InvoiceTable {rows} />
    {/if}
  </div>
</section>
