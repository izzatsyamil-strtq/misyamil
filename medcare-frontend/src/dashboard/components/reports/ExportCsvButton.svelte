<script lang="ts">
  import Download from '@lucide/svelte/icons/download';
  import { downloadRevenueCsv } from '../../../api/dashboard/reports';
  import type { RevenueReportParams } from '../../../api/types';
  import { describeError } from '../../errors';

  interface Props {
    /** Same dates as the on-screen report */
    params: RevenueReportParams;
  }

  let { params }: Props = $props();

  let busy = $state(false);
  let error = $state<string | null>(null);

  async function onExport(): Promise<void> {
    if (busy) return;
    busy = true;
    error = null;
    try {
      await downloadRevenueCsv(params);
    } catch (e) {
      error = describeError(e);
    } finally {
      busy = false;
    }
  }
</script>

<div class="dash-page-actions">
  <button type="button" class="btn btn-light" onclick={onExport} disabled={busy}>
    <Download size={16} strokeWidth={1.75} />
    {busy ? 'Preparing CSV…' : 'Export CSV'}
  </button>
  {#if error}
    <span class="form-error">{error}</span>
  {/if}
</div>
