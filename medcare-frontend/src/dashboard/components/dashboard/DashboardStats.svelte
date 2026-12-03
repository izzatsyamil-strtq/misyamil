<script lang="ts">
  import CalendarDays from '@lucide/svelte/icons/calendar-days';
  import Receipt from '@lucide/svelte/icons/receipt';
  import Users from '@lucide/svelte/icons/users';
  import Wallet from '@lucide/svelte/icons/wallet';
  import StatCard from '../ui/StatCard.svelte';
  import { formatCount } from '../../format';

  interface Props {
    /** null = not loaded (shown as "—") */
    patients: number | null;
    scheduled: number | null;
    unpaid: number | null;
    outstanding: string | null;
    loading: boolean;
  }

  let { patients, scheduled, unpaid, outstanding, loading }: Props = $props();

  const count = (value: number | null): string => (value === null ? '—' : formatCount(value));
</script>

<div class="dash-grid-4">
  <StatCard label="Patients" value={count(patients)} icon={Users} variant="primary" {loading} />
  <StatCard label="Scheduled appointments" value={count(scheduled)} icon={CalendarDays} variant="info" {loading} />
  <StatCard label="Unpaid invoices" value={count(unpaid)} icon={Receipt} variant="danger" {loading} />
  <StatCard
    label="Outstanding balance"
    value={outstanding ?? '—'}
    icon={Wallet}
    variant="warning"
    {loading}
  />
</div>
