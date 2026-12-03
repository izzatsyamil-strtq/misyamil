<script lang="ts">
  import X from '@lucide/svelte/icons/x';

  type AlertLevel = 'info' | 'success' | 'warning' | 'danger';

  interface Props {
    level?: AlertLevel;
    message: string;
    /** wrap = show the full text on several lines instead of one line with "…" */
    wrap?: boolean;
    onDismiss?: () => void;
  }

  let { level = 'info', message, wrap = false, onDismiss }: Props = $props();
</script>

<div class="alert alert-{level}" role={level === 'danger' || level === 'warning' ? 'alert' : 'status'}>
  <span class="alert-text" class:wrap title={wrap ? undefined : message}>{message}</span>
  {#if onDismiss}
    <button type="button" class="alert-close" aria-label="Dismiss" onclick={onDismiss}>
      <X size={16} />
    </button>
  {/if}
</div>
