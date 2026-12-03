<script lang="ts">
  import { APP_NAME } from '../../navigation';

  interface Props {
    showName?: boolean;
  }

  let { showName = true }: Props = $props();

  const uid = $props.id();
</script>

<span class="brand-logo">
  <svg class="brand-mark" viewBox="0 0 32 32" aria-hidden="true">
    <defs>
      <linearGradient id="brand-gradient-{uid}" x1="0" y1="0" x2="1" y2="1">
        <stop offset="0" stop-color="#356bf6" />
        <stop offset="1" stop-color="#7958d3" />
      </linearGradient>
    </defs>
    <rect width="32" height="32" rx="8" fill="url(#brand-gradient-{uid})" />
    <rect x="8" y="17" width="4" height="7" rx="1.5" fill="#fff" />
    <rect x="14" y="12" width="4" height="12" rx="1.5" fill="#fff" />
    <rect x="20" y="8" width="4" height="16" rx="1.5" fill="#fff" />
  </svg>
  {#if showName}
    <span class="brand-name">{APP_NAME}</span>
  {/if}
</span>
