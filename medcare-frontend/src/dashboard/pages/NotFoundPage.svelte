<script lang="ts">
  import PageHeader from '../components/layout/PageHeader.svelte';
  import StateBox from '../components/ui/StateBox.svelte';
</script>

<PageHeader title="Page not found" />

<section class="card">
  <div class="dash-card-body">
    <StateBox kind="empty" title="This page does not exist." message="Use the sidebar to open a page." />
  </div>
</section>
