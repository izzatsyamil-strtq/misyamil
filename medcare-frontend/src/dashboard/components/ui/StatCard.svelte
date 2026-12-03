<script lang="ts">
  import type { IconComponent } from '../../navigation';

  type Variant = 'primary' | 'info' | 'success' | 'danger' | 'warning';

  interface Props {
    label: string;
    value: string;
    icon: IconComponent;
    variant?: Variant;
    loading?: boolean;
  }

  let { label, value, icon: Icon, variant = 'primary', loading = false }: Props = $props();
</script>

<div class="card stat-card">
  <div class="stat-icon stat-icon--{variant}">
    <Icon size={28} strokeWidth={1.75} />
  </div>
  <div class="stat-content">
    <p class="stat-label">{label}</p>
    {#if loading}
      <span class="skeleton skeleton-value"></span>
    {:else}
      <p class="stat-value">{value}</p>
    {/if}
  </div>
</div>
