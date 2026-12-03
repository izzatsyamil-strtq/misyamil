<script lang="ts">
  import type { Snippet } from 'svelte';

  interface Props {
    title: string;
    subtitle?: string;
    /** Optional buttons shown on the right */
    actions?: Snippet;
  }

  let { title, subtitle, actions }: Props = $props();
</script>

<div class="dash-page-header">
  <div class="page-title-box">
    <h1 class="page-title">{title}</h1>
    {#if subtitle}
      <p class="text-muted">{subtitle}</p>
    {/if}
  </div>
  {#if actions}
    <div class="dash-page-actions">
      {@render actions()}
    </div>
  {/if}
</div>
