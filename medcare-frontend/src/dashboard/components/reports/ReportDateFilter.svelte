<script lang="ts">
  interface Props {
    from?: string;
    to?: string;
    onApply: () => void;
    onClear: () => void;
  }

  let { from = $bindable(''), to = $bindable(''), onApply, onClear }: Props = $props();

  // The API filters by date only when BOTH dates are given.
  const bothGiven = $derived(from !== '' && to !== '');
  const oneGiven = $derived((from !== '') !== (to !== ''));
</script>

<div class="dash-filter-bar">
  <div class="form-group">
    <label class="form-label" for="report-from">From</label>
    <input id="report-from" class="form-control" type="date" bind:value={from} />
  </div>
  <div class="form-group">
    <label class="form-label" for="report-to">To</label>
    <input id="report-to" class="form-control" type="date" bind:value={to} />
  </div>
  <button type="button" class="btn btn-primary" onclick={onApply} disabled={!bothGiven}>Apply</button>
  <button type="button" class="btn btn-light" onclick={onClear}>Clear</button>
</div>
{#if oneGiven}
  <p class="dash-hint">Enter both dates to filter. With only one date, the report covers all dates.</p>
{/if}
