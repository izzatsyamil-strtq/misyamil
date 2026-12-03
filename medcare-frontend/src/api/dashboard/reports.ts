import { cleanParams, getData, http, type RequestOptions } from '../http';
import type { RevenueReport, RevenueReportParams } from '../types';

/**
 * The date filter applies ONLY when BOTH from and to are given (YYYY-MM-DD, inclusive, by issued date).
 * Only one given → report covers all dates. Void invoices are excluded.
 * 422 details: "from must be a date in YYYY-MM-DD format.", "to must be ...", "from must not be after to."
 * Use the *_cents fields for any maths; the string fields are for display.
 */
export function getRevenueReport(params?: RevenueReportParams, opts?: RequestOptions): Promise<RevenueReport> {
  return getData<RevenueReport>('/reports/revenue', cleanParams(params), opts);
}

/** Errors come back as JSON (handled by toApiError, which reads the Blob). */
export async function downloadRevenueCsv(params?: RevenueReportParams): Promise<void> {
  const res = await http.get<Blob>('/reports/revenue/export', {
    params: cleanParams(params),
    responseType: 'blob',
    headers: { Accept: 'text/csv' },
  });

  const url = URL.createObjectURL(res.data);
  const a = document.createElement('a');
  a.href = url;
  a.download = 'clinic_report.csv';
  a.click();
  URL.revokeObjectURL(url);
}
