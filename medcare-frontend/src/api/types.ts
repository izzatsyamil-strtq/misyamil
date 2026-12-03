/* ============================================================ Envelope */

/** Every successful JSON response: { data, meta? } */
export interface ApiSuccess<TData, TMeta = undefined> {
  data: TData;
  meta?: TMeta;
}

/** Every error JSON response */
export interface ApiErrorBody {
  error: {
    code: ApiErrorCode;
    message: string;
    /** Present mainly on 422. One human-readable message per problem. */
    details?: string[];
  };
}

/** Error codes sent by the server. Stable: switch on these, not on messages. */
export type ApiErrorCode =
  | 'bad_request'
  | 'invalid_credentials'
  | 'unauthenticated'
  | 'no_tenant'
  | 'route_not_found'
  | 'not_found'
  | 'method_not_allowed'
  | 'create_failed'
  | 'invoice_state'
  | 'payload_too_large'
  | 'unsupported_media_type'
  | 'validation_failed'
  | 'internal_error'
  | 'service_unavailable';

/* ============================================================ Common */

/** Money as sent by the server: decimal string with 2 places, e.g. "120.00" */
export type MoneyString = string;
/** "YYYY-MM-DD" */
export type DateString = string;
/** "YYYY-MM-DD HH:MM:SS", clinic local time (Asia/Singapore, UTC+8), no offset */
export type DateTimeString = string;
/** Unix timestamp in SECONDS */
export type UnixSeconds = number;

export type Role = 'admin' | 'doctor' | 'receptionist';

/* ============================================================ Public / meta */

/** GET /api */
export interface ApiIndex {
  name: string;
  version: string;
  routes: { method: 'GET' | 'POST'; path: string; auth: boolean }[];
}

/** GET /api/health */
export interface HealthStatus {
  status: 'ok';
}

/* ============================================================ Auth */

/** POST /api/auth/login body */
export interface LoginRequest {
  username: string;
  /** Sent exactly as typed: never trim, lower-case or hash it. */
  password: string;
}

/** GET /api/auth/me, and `user` in the login response */
export interface UserProfile {
  id: number;
  tenant_id: number;
  username: string;
  full_name: string;
  role: Role;
}

/** POST /api/auth/login → data */
export interface LoginResponse {
  /** The JWT. Kept in memory only (see http.ts). */
  token: string;
  token_type: 'Bearer';
  expires_at: UnixSeconds;
  /** Seconds until expiry. Prefer this over expires_at if the device clock may be wrong. */
  expires_in: number;
  user: UserProfile;
}

/** POST /api/auth/logout → data */
export interface LogoutResponse {
  logged_out: true;
}

/** Claims inside the JWT (read-only, never verified in the browser). */
export interface JwtClaims {
  iss: 'medcare-crm';
  aud: 'medcare-crm-web';
  iat: UnixSeconds;
  nbf: UnixSeconds;
  exp: UnixSeconds;
  jti: string;
  /** User id as a STRING, e.g. "7" */
  sub: string;
  /** Clinic (tenant) id */
  tid: number;
}

/* ============================================================ Patients */

export type PatientStatus = 'active' | 'pending' | 'inactive' | 'archived';
export type Gender = 'M' | 'F' | 'O';

/** GET /api/patients query */
export interface PatientSearchParams {
  /** Part of first/last name, or the exact MRN. Plain text (no wildcards). */
  q?: string;
  /** Omit or '' for all statuses. */
  status?: PatientStatus | '';
}

/** One row of GET /api/patients. No national_id, address or insurance_policy_no. */
export interface PatientListItem {
  id: number;
  tenant_id: number;
  mrn: string;
  first_name: string;
  last_name: string;
  dob: DateString | null;
  gender: Gender;
  phone: string | null;
  email: string | null;
  insurance_provider: string | null;
  status: PatientStatus;
  /** first_name + " " + last_name */
  full_name: string;
}

/** GET /api/patients → meta */
export interface PatientListMeta {
  count: number;
  /** Counts within the returned rows */
  status_counts: { active: number; pending: number };
}

/** GET /api/patients/{id} → data. New fields may be added: ignore unknown keys. */
export interface PatientDetail extends PatientListItem {
  /** ALWAYS masked by the server: only the last 4 characters visible, e.g. "*****0000"; "" if none */
  national_id: string;
  address: string | null;
  insurance_policy_no: string | null;
  created_at: DateTimeString;
  updated_at: DateTimeString | null;
}

/** POST /api/patients body. Send strings. Unknown fields are ignored by the server. */
export interface CreatePatientRequest {
  /** Required. Unique inside the clinic. Max 32 chars. */
  mrn: string;
  /** Required. Max 80 chars. */
  first_name: string;
  /** Required. Max 80 chars. */
  last_name: string;
  /** "YYYY-MM-DD", a real calendar date */
  dob?: DateString;
  /** Anything else is saved as 'O' */
  gender?: Gender;
  /** Sensitive. Collect only if the screen needs it. Never log it. Max 32 chars. */
  national_id?: string;
  /** 7–18 chars: digits and '-', optional leading '+' */
  phone?: string;
  email?: string;
  address?: string;
  /** Max 100 chars */
  insurance_provider?: string;
  /** Max 64 chars */
  insurance_policy_no?: string;
}

/** POST /api/patients → data (HTTP 201) */
export interface CreatedId {
  id: number;
}

/* ============================================================ Appointments */

export type AppointmentStatus = 'scheduled' | 'completed' | 'cancelled' | 'no_show';
export type VisitType = 'consultation' | 'follow_up' | 'lab_review' | 'vaccination';

export const APPOINTMENT_STATUSES: readonly AppointmentStatus[] = ['scheduled', 'completed', 'cancelled', 'no_show'];
export const VISIT_TYPES: readonly VisitType[] = ['consultation', 'follow_up', 'lab_review', 'vaccination'];

/** GET /api/appointments query */
export interface AppointmentListParams {
  status?: AppointmentStatus | '';
  visit_type?: VisitType | '';
}

/** One row of GET /api/appointments (newest first). No clinical notes, no chief complaint. */
export interface AppointmentListItem {
  id: number;
  patient_id: number;
  doctor_id: number;
  appointment_date: DateTimeString;
  visit_type: VisitType;
  status: AppointmentStatus;
  consultation_fee: MoneyString;
  /** Patient fields */
  mrn: string;
  first_name: string;
  last_name: string;
  doctor_name: string;
}

/** GET /api/appointments/summary → data, and meta.summary of the list */
export interface AppointmentSummary {
  scheduled_count: number;
  projected_fees: MoneyString;
}

/** GET /api/appointments → meta */
export interface AppointmentListMeta {
  count: number;
  /** Ignores the list filters */
  summary: AppointmentSummary;
  /** 'doctor' = only this doctor's appointments; 'clinic' = whole clinic */
  scope: 'doctor' | 'clinic';
}

/** POST /api/appointments body. Send every value as a string. */
export interface CreateAppointmentRequest {
  /** Positive integer, patient of this clinic */
  patient_id: string;
  /** Positive integer, ACTIVE doctor of this clinic */
  doctor_id: string;
  /** "YYYY-MM-DDTHH:MM" (input type="datetime-local"), "YYYY-MM-DD HH:MM", or with ":SS". Clinic local time. */
  appointment_date: string;
  visit_type: VisitType;
  /** >= 0, up to 8 digits, max 2 decimals: "80", "80.5", "80.50" */
  consultation_fee: string;
  /** Optional, max 255 chars */
  chief_complaint?: string;
}

/* ============================================================ Billing */

export type InvoiceStatus = 'unpaid' | 'partial' | 'paid' | 'void';

/** GET /api/invoices query */
export interface InvoiceListParams {
  status?: InvoiceStatus | '';
}

/** One row of GET /api/invoices (highest total_due first). No card data. */
export interface InvoiceListItem {
  id: number;
  tenant_id: number;
  invoice_no: string;
  patient_id: number;
  appointment_id: number | null;
  subtotal: MoneyString;
  /** Percent as a decimal string, e.g. "10.00" */
  discount_percent: string;
  insurance_coverage: MoneyString;
  tax_amount: MoneyString;
  total_due: MoneyString;
  amount_paid: MoneyString;
  payment_method: string | null;
  status: InvoiceStatus;
  issued_date: DateString;
  paid_at: DateTimeString | null;
  first_name: string;
  last_name: string;
  mrn: string;
}

/** GET /api/invoices → meta */
export interface InvoiceListMeta {
  count: number;
}

/** POST /api/invoices/preview-total body (non-negative decimal strings) */
export interface PreviewTotalRequest {
  subtotal: string;
  /** 0–100 */
  discount_percent: string;
  /** Optional, defaults to "0" */
  insurance_coverage?: string;
}

/** POST /api/invoices/preview-total → data. JSON NUMBERS (not strings). total_due can be negative. */
export interface PreviewTotalResponse {
  subtotal: number;
  discount_amount: number;
  insurance_coverage: number;
  tax_amount: number;
  total_due: number;
}

/** POST /api/invoices/{id}/payments body. NEVER add card fields. */
export interface RecordPaymentRequest {
  /** > 0, up to 8 digits, max 2 decimals, not more than the remaining balance. STRING. */
  amount: string;
  /** 1–32 chars: letters, digits, space, '_' or '-'. E.g. "cash", "card", "bank_transfer" */
  payment_method: string;
}

/** POST /api/invoices/{id}/payments → data (HTTP 201) */
export interface RecordPaymentResponse {
  reference_no: string;
  /** Total paid on the invoice after this payment (JSON number) */
  new_paid: number;
  status: 'partial' | 'paid';
}

/* ============================================================ Reports */

/** GET /api/reports/revenue[/export] query. The filter applies ONLY when both are given. */
export interface RevenueReportParams {
  from?: DateString;
  to?: DateString;
}

export interface RevenueTotals {
  billed_cents: number;
  collected_cents: number;
  outstanding_cents: number;
  billed: MoneyString;
  collected: MoneyString;
  outstanding: MoneyString;
}

export interface RevenueByDoctor {
  /** Doctor name, or "Unassigned" */
  doctor: string;
  billed_cents: number;
  collected_cents: number;
  /** Invoice numbers counted for this doctor */
  invoices: string[];
  billed: MoneyString;
  collected: MoneyString;
}

/** GET /api/reports/revenue → data */
export interface RevenueReport {
  /** null when no date filter was applied */
  from: DateString | null;
  to: DateString | null;
  totals: RevenueTotals;
  /** Sorted by billed amount, highest first */
  doctors: RevenueByDoctor[];
}
