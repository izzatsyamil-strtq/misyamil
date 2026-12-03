<script lang="ts">
  import Eye from '@lucide/svelte/icons/eye';
  import EyeOff from '@lucide/svelte/icons/eye-off';
  import BrandLogo from '../components/layout/BrandLogo.svelte';
  import Alert from '../components/ui/Alert.svelte';
  import { ApiError } from '../../api/errors';
  import { describeError } from '../errors';
  import { signIn } from '../session.svelte.js';
  import { APP_NAME } from '../navigation';

  let username = $state('');
  let password = $state('');
  let showPassword = $state(false);
  let submitting = $state(false);
  let error = $state<string | null>(null);

  const year = new Date().getFullYear();

  async function onSubmit(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (submitting) return;
    error = null;

    // The password is sent exactly as typed (never trimmed).
    if (!username.trim() || !password) {
      error = 'Please enter your username and password.';
      return;
    }

    submitting = true;
    try {
      await signIn(username, password);
    } catch (e) {
      // One generic message for wrong credentials: never say which field was wrong.
      error =
        e instanceof ApiError && e.code === 'invalid_credentials'
          ? 'Username or password is incorrect.'
          : describeError(e);
    } finally {
      submitting = false;
    }
  }
</script>

<div class="auth-page">
  <div class="card auth-card">
    <div class="auth-brand"><BrandLogo /></div>
    <h1 class="auth-title">Welcome back</h1>
    <p class="auth-subtitle">Sign in to {APP_NAME}.</p>

    {#if error}
      <Alert level="danger" message={error} wrap />
    {/if}

    <form onsubmit={onSubmit} novalidate>
      <div class="form-group">
        <label class="form-label" for="login-username">Username</label>
        <input
          id="login-username"
          class="form-control"
          type="text"
          name="username"
          autocomplete="username"
          required
          bind:value={username}
        />
      </div>

      <div class="form-group">
        <label class="form-label" for="login-password">Password</label>
        <div class="input-group">
          <input
            id="login-password"
            class="form-control"
            type={showPassword ? 'text' : 'password'}
            name="password"
            autocomplete="current-password"
            required
            bind:value={password}
          />
          <button
            type="button"
            class="input-action"
            aria-label={showPassword ? 'Hide password' : 'Show password'}
            onclick={() => (showPassword = !showPassword)}
          >
            {#if showPassword}
              <EyeOff size={18} />
            {:else}
              <Eye size={18} />
            {/if}
          </button>
        </div>
      </div>

      <button type="submit" class="btn btn-primary btn-block" disabled={submitting}>
        {#if submitting}
          <span class="spinner spinner-sm spinner-light" aria-hidden="true"></span>
        {/if}
        {submitting ? 'Signing in…' : 'Sign in'}
      </button>
    </form>

    <p class="auth-footer">© {year} {APP_NAME}</p>
  </div>
</div>
