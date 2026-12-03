import axios, { type AxiosRequestConfig } from 'axios';
import { ApiError, toApiError } from './errors';
import { isExpiringSoon, localExpiryMs } from './jwt';
import type { ApiSuccess } from './types';

/* ---------- base URL ---------- */

/**
 * Same origin as the SPA. In development the Vite dev server proxies /api to BACKEND_URL
 * (medcare-frontend/.env, read by vite.config.ts). In production, serve the SPA and /api
 * from one domain behind a reverse proxy.
 */
export const API_BASE_URL = '/api';

/* ---------- JWT (Bearer, kept in memory only) ---------- */

let bearerToken: string | null = null;
let bearerExpiryMs: number | null = null;

/** Store the JWT from the login response in memory. Pass null to forget it. Never persist it. */
export function setBearerToken(token: string | null, expiresInSec?: number): void {
  bearerToken = token;
  bearerExpiryMs = token && expiresInSec !== undefined ? localExpiryMs(expiresInSec) : null;
}

/* ---------- session-expired hook ---------- */

let onSessionExpired: () => void = () => {};
/** Register once at app start, e.g. to clear the user and show the login page. */
export function setSessionExpiredHandler(handler: () => void): void {
  onSessionExpired = handler;
}

/* ---------- instance ---------- */

export const http = axios.create({
  baseURL: API_BASE_URL,
  timeout: 15_000,
  headers: { Accept: 'application/json' },
  withCredentials: false,
});

http.interceptors.request.use((config) => {
  if (bearerToken) {
    // Token is past its expiry: do not send it, the user has to log in again (no refresh endpoint).
    if (isExpiringSoon(bearerExpiryMs, 0)) {
      setBearerToken(null);
      onSessionExpired();
      throw new ApiError(401, 'unauthenticated', 'Your session has expired. Please log in again.');
    }
    config.headers.set('Authorization', `Bearer ${bearerToken}`);
  }
  return config;
});

http.interceptors.response.use(
  (response) => response,
  async (error: unknown) => {
    const apiError = await toApiError(error);
    // The login route returns 401 invalid_credentials: that is NOT a session expiry.
    if (apiError.isSessionError) {
      setBearerToken(null);
      onSessionExpired();
    }
    return Promise.reject(apiError);   // never retried: the server has no refresh endpoint
  },
);

/* ---------- typed helpers that unwrap { data, meta } ---------- */

export interface RequestOptions {
  /** Cancel when the component unmounts or a filter changes */
  signal?: AbortSignal;
}

export async function getData<T>(url: string, params?: object, opts: RequestOptions = {}): Promise<T> {
  const res = await http.get<ApiSuccess<T>>(url, { params, signal: opts.signal });
  return res.data.data;
}

export async function getWithMeta<T, M>(
  url: string,
  params?: object,
  opts: RequestOptions = {},
): Promise<{ data: T; meta: M }> {
  const res = await http.get<ApiSuccess<T, M>>(url, { params, signal: opts.signal });
  return { data: res.data.data, meta: res.data.meta as M };
}

export async function postData<T>(url: string, body?: object, opts: RequestOptions = {}): Promise<T> {
  const config: AxiosRequestConfig = { signal: opts.signal };
  const res = await http.post<ApiSuccess<T>>(url, body, config);
  return res.data.data;
}

/** Drop '' / undefined values so the query string stays clean */
export function cleanParams<T extends object>(params: T | undefined): Partial<T> {
  const out: Partial<T> = {};
  for (const [key, value] of Object.entries(params ?? {})) {
    if (value !== undefined && value !== '') (out as Record<string, unknown>)[key] = value;
  }
  return out;
}
