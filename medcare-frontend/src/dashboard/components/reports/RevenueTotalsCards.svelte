<script lang="ts">
  import Receipt from '@lucide/svelte/icons/receipt';
  import TriangleAlert from '@lucide/svelte/icons/triangle-exclamation-point';
  import Wallet from '@lucide/svelte/icons/wallet';
  import StatCard from '../ui/StatCard.svelte';
  import type { RevenueTotals } from '../../../api/types';
  import { formatMoney } from '../../format';

  interface Props {
    totals: RevenueTotals;
  }

  let { totals }: Props = $props();
</script>

<div class="dash-grid-4">
  <StatCard label="Billed" value={formatMoney(totals.billed)} icon={Receipt} variant="primary" />
  <StatCard label="Collected" value={formatMoney(totals.collected)} icon={Wallet} variant="success" />
  <StatCard
    label="Outstanding"
    value={formatMoney(totals.outstanding)}
    icon={TriangleAlert}
    variant="warning"
  />
</div>
