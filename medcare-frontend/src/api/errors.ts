import axios from 'axios';
import type { ApiErrorBody, ApiErrorCode } from './types';

/** Client-side codes added by the frontend. They never come from the server. */
export type ClientErrorCode = 'network_error' | 'unknown_error';

export class ApiError extends Error {
  readonly status: number;                        // HTTP status, 0 = no response
  readonly code: ApiErrorCode | ClientErrorCode;
  readonly details: string[];                     // show next to the form on 422

  constructor(status: number, code: ApiErrorCode | ClientErrorCode, message: string, details: string[] = []) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.details = details;
  }

  /** 401 unauthenticated / 403 no_tenant → session is gone, show the login page */
  get isSessionError(): boolean {
    return this.code === 'unauthenticated' || this.code === 'no_tenant';
  }

  /** Worth retrying later (GET requests only). */
  get isRetryable(): boolean {
    return this.status === 503 || this.status === 429 || this.code === 'network_error';
  }
}

/** True when the request was cancelled with an AbortController */
export function isCanceled(error: unknown): boolean {
  return axios.isCancel(error) || (error instanceof DOMException && error.name === 'AbortError');
}

function isErrorBody(value: unknown): value is ApiErrorBody {
  return (
    typeof value === 'object' && value !== null &&
    'error' in value && typeof (value as ApiErrorBody).error?.code === 'string'
  );
}

/** Convert anything thrown by axios into an ApiError. Never logs the body. */
export async function toApiError(error: unknown): Promise<ApiError> {
  if (error instanceof ApiError) return error;

  if (axios.isAxiosError(error)) {
    const status = error.response?.status ?? 0;
    if (status === 0) {
      return new ApiError(0, 'network_error', 'Network error. Please check your connection.');
    }

    let body: unknown = error.response?.data;

    // CSV downloads use responseType 'blob': the JSON error arrives as a Blob.
    if (body instanceof Blob) {
      try { body = JSON.parse(await body.text()); } catch { body = undefined; }
    }

    if (isErrorBody(body)) {
      return new ApiError(status, body.error.code, body.error.message, body.error.details ?? []);
    }
    return new ApiError(status, 'unknown_error', `Request failed (${status}).`);
  }

  return new ApiError(0, 'unknown_error', 'Unexpected error.');
}
