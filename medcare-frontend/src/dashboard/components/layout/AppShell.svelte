<script lang="ts">
  import type { Snippet } from 'svelte';
  import Sidebar from './Sidebar.svelte';
  import Topbar from './Topbar.svelte';
  import { APP_NAME } from '../../navigation';

  interface Props {
    children: Snippet;
  }

  let { children }: Props = $props();

  const year = new Date().getFullYear();
</script>

<div class="app-layout">
  <Sidebar />
  <div class="app-main">
    <Topbar />
    <main class="page-content" id="main-content">
      {@render children()}
    </main>
    <footer class="footer">© {year} {APP_NAME}. All rights reserved.</footer>
  </div>
</div>
