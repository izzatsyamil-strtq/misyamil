import { getData, postData, setBearerToken, type RequestOptions } from '../http';
import type { ApiIndex, HealthStatus, LoginRequest, LoginResponse, LogoutResponse, UserProfile } from '../types';

export function getApiIndex(): Promise<ApiIndex> {
  return getData<ApiIndex>('');
}

/** Liveness only (no DB check). 200 does not guarantee other routes work. */
export function health(): Promise<HealthStatus> {
  return getData<HealthStatus>('/health');
}

/**
 * Errors:
 *  401 invalid_credentials → show ONE generic message ("Username or password is incorrect.")
 *  422 validation_failed   → username/password missing
 */
export async function login(req: LoginRequest): Promise<LoginResponse> {
  const body: LoginRequest = { username: req.username.trim(), password: req.password }; // never trim the password
  const res = await postData<LoginResponse>('/auth/login', body);
  setBearerToken(res.token, res.expires_in);   // in memory only
  return res;
}

/** Always clears local state, even if the request fails. */
export async function logout(): Promise<void> {
  try {
    await postData<LogoutResponse>('/auth/logout');
  } finally {
    setBearerToken(null);
  }
}

/** Call on app start: 200 → logged in, ApiError 401 → show login. */
export function me(opts?: RequestOptions): Promise<UserProfile> {
  return getData<UserProfile>('/auth/me', undefined, opts);
}
