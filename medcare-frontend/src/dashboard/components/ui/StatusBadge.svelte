<script lang="ts">
  import type { Tone } from '../../labels';

  interface Props {
    label: string;
    tone: Tone;
  }

  let { label, tone }: Props = $props();
</script>

<span class="badge badge-{tone}">{label}</span>
