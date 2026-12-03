import { ApiError, isCanceled } from '../api/errors';

/** Short, safe text for the UI. Never shows raw bodies, tokens or patient data. */
export function describeError(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.code === 'network_error') return 'Network error. Please check your connection.';
    if (error.status === 503 || error.status === 429) {
      return 'Service temporarily unavailable. Please try again shortly.';
    }
    if (error.code === 'validation_failed' && error.details.length > 0) return error.details.join(' ');
    if (error.code === 'not_found') return 'The requested record was not found.';
    return error.message || 'Something went wrong. Please try again.';
  }
  return 'Something went wrong. Please try again.';
}

/**
 * Unwrap one Promise.allSettled result. Returns the value, or null after recording a message
 * for a real failure. Cancelled requests (component left the page) are ignored.
 */
export function settle<T>(result: PromiseSettledResult<T>, problems: string[]): T | null {
  if (result.status === 'fulfilled') return result.value;
  if (!isCanceled(result.reason)) problems.push(describeError(result.reason));
  return null;
}
