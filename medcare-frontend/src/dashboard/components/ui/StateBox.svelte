<script lang="ts">
  interface Props {
    kind: 'loading' | 'empty' | 'error';
    title: string;
    message?: string;
    onRetry?: () => void;
  }

  let { kind, title, message, onRetry }: Props = $props();
</script>

<div class="state-box" role={kind === 'error' ? 'alert' : 'status'}>
  {#if kind === 'loading'}
    <span class="spinner" aria-hidden="true"></span>
  {/if}
  <p class="state-box-title">{title}</p>
  {#if message}
    <p class="state-box-text">{message}</p>
  {/if}
  {#if onRetry}
    <button type="button" class="btn btn-light btn-sm" onclick={onRetry}>Try again</button>
  {/if}
</div>
