import { login, logout, me } from '../api/auth/auth';
import { setSessionExpiredHandler } from '../api/http';
import type { UserProfile } from '../api/types';

export type SessionStatus = 'loading' | 'signed-out' | 'signed-in';

class SessionState {
  status = $state<SessionStatus>('loading');
  user = $state.raw<UserProfile | null>(null);
}

export const session = new SessionState();

// A 401 on any call (token expired, or revoked) drops the user back to the login page.
setSessionExpiredHandler(() => {
  session.user = null;
  session.status = 'signed-out';
});

/** Called once at app start. A 401 from GET /auth/me means "show the login page". */
export async function restoreSession(): Promise<void> {
  try {
    session.user = await me();
    session.status = 'signed-in';
  } catch {
    session.user = null;
    session.status = 'signed-out';
  }
}

/** Throws ApiError on failure (401 invalid_credentials, 422 validation_failed, network). */
export async function signIn(username: string, password: string): Promise<void> {
  const res = await login({ username, password });
  session.user = res.user;
  session.status = 'signed-in';
}

/** Always clears local state, even when the server call fails. */
export async function signOut(): Promise<void> {
  try {
    await logout();
  } catch {
    // The local state is cleared below regardless.
  } finally {
    session.user = null;
    session.status = 'signed-out';
  }
}
