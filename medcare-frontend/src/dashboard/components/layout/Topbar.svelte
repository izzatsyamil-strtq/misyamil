<script lang="ts">
  import LogOut from '@lucide/svelte/icons/log-out';
  import { session, signOut } from '../../session.svelte.js';

  let busy = $state(false);

  // The App's route guard sends the user to /login once the session is cleared.
  async function onSignOut(): Promise<void> {
    if (busy) return;
    busy = true;
    await signOut();
  }
</script>

<header class="topbar">
  <div class="topbar-left"></div>
  <div class="topbar-right">
    {#if session.user}
      <span class="topbar-user">
        <strong>{session.user.full_name}</strong>
        <span class="role-tag">{session.user.role}</span>
      </span>
    {/if}
    <button type="button" class="btn btn-light btn-sm" onclick={onSignOut} disabled={busy}>
      <LogOut size={16} strokeWidth={1.75} />
      Sign out
    </button>
  </div>
</header>
