import { cleanParams, getWithMeta, postData, type RequestOptions } from '../http';
import type {
  InvoiceListItem, InvoiceListMeta, InvoiceListParams, PreviewTotalRequest, PreviewTotalResponse,
  RecordPaymentRequest, RecordPaymentResponse,
} from '../types';

/** Highest total_due first. May be served from a short server cache (≈1 min). */
export function listInvoices(params?: InvoiceListParams, opts?: RequestOptions) {
  return getWithMeta<InvoiceListItem[], InvoiceListMeta>('/invoices', cleanParams(params), opts);
}

/**
 * Nothing is saved. Values come back as JSON numbers; total_due can be negative.
 * The formula is under review with Finance: always display the server's numbers, never recompute.
 */
export function previewInvoiceTotal(body: PreviewTotalRequest): Promise<PreviewTotalResponse> {
  return postData<PreviewTotalResponse>('/invoices/preview-total', body);
}

/**
 * NOT idempotent: two calls = two payments.
 *  - Disable the Pay button while pending.
 *  - NEVER retry automatically (not on 503, not on timeout/network error).
 *  - On timeout/network error: reload listInvoices() and check amount_paid before allowing another try.
 * Errors: 404 not_found, 409 invoice_state (void / already fully paid),
 *         422 validation_failed ("Payment exceeds remaining balance of 48.10", "Invalid payment method", ...),
 *         503 service_unavailable (nothing was saved).
 */
export function recordPayment(invoiceId: number, body: RecordPaymentRequest): Promise<RecordPaymentResponse> {
  return postData<RecordPaymentResponse>(
    `/invoices/${encodeURIComponent(String(invoiceId))}/payments`,
    { amount: body.amount, payment_method: body.payment_method },   // whitelist: nothing else is sent
  );
}
