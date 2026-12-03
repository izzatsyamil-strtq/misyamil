<script lang="ts">
  import { onMount } from 'svelte';
  import AppShell from './dashboard/components/layout/AppShell.svelte';
  import AppointmentsPage from './dashboard/pages/AppointmentsPage.svelte';
  import BillingPage from './dashboard/pages/BillingPage.svelte';
  import DashboardPage from './dashboard/pages/DashboardPage.svelte';
  import LoginPage from './dashboard/pages/LoginPage.svelte';
  import NotFoundPage from './dashboard/pages/NotFoundPage.svelte';
  import PatientsPage from './dashboard/pages/PatientsPage.svelte';
  import ReportsPage from './dashboard/pages/ReportsPage.svelte';
  import { DEFAULT_ROUTE } from './dashboard/navigation';
  import { navigate, router } from './dashboard/router.svelte.js';
  import { restoreSession, session, signOut } from './dashboard/session.svelte.js';

  onMount(() => {
    void restoreSession();
  });

  // Route guard, mirrors the routes in app/Config/routes.php:
  //  /logout            → sign out, then /login
  //  signed-out users   → always /login
  //  signed-in users    → never /login or /, they land on DEFAULT_ROUTE
  $effect(() => {
    if (session.status === 'loading') return;
    const path = router.path;

    if (path === '/logout') {
      if (session.status === 'signed-in') void signOut();
      else navigate('/login', true);
      return;
    }

    if (session.status === 'signed-out') {
      if (path !== '/login') navigate('/login', true);
    } else if (path === '/login' || path === '/') {
      navigate(DEFAULT_ROUTE, true);
    }
  });
</script>

{#if session.status === 'loading'}
  <div class="app-loading">
    <span class="spinner" role="status" aria-label="Loading"></span>
  </div>
{:else if session.status === 'signed-out'}
  <LoginPage />
{:else}
  <AppShell>
    {#if router.path === '/dashboard'}
      <DashboardPage />
    {:else if router.path === '/patients'}
      <PatientsPage />
    {:else if router.path === '/appointments'}
      <AppointmentsPage />
    {:else if router.path === '/billing'}
      <BillingPage />
    {:else if router.path === '/reports'}
      <ReportsPage />
    {:else}
      <NotFoundPage />
    {/if}
  </AppShell>
{/if}
