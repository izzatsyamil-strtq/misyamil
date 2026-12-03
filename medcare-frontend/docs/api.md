# MedCare CRM API — TypeScript Reference for the Svelte Frontend

This is the TypeScript reference for calling the MedCare CRM API gateway from this project
(Svelte 5 + TypeScript + Vite + axios).

- **Source of truth:** the backend guide [`migrated/docs/api.md`](../../migrated/docs/api.md).
  It explains every policy in full (JWT, data protection, caching, outages). This file turns that
  guide into TypeScript types, an axios client and one typed function per route.
- If this file and the backend guide disagree, the backend guide wins. If the backend guide and
  the server disagree, the server wins. Report any difference to the backend team.
- The code below is **reference code for this document**. Copy it into the files named in each
  heading when you build the API layer.

---

## Contents

1. [Read this first: differences from `DASHBOARD_BUILD_GUIDE.md`](#1-read-this-first-differences-from-dashboard_build_guidemd)
2. [Rules for frontend code](#2-rules-for-frontend-code)
3. [How auth works for this SPA](#3-how-auth-works-for-this-spa)
4. [File layout](#4-file-layout)
5. [Dev server setup (same origin)](#5-dev-server-setup-same-origin)
6. [`src/api/types.ts` — all request and response types](#6-srcapitypests--all-request-and-response-types)
7. [`src/api/errors.ts` — the error class](#7-srcapierrorsts--the-error-class)
8. [`src/api/http.ts` — the axios client](#8-srcapihttpts--the-axios-client)
9. [`src/api/jwt.tsx` — token helpers (Bearer mode only)](#9-srcapijwttsx--token-helpers-bearer-mode-only)
10. [`src/api/auth/auth.ts` — login, logout, current user](#10-srcapiauthauthts--login-logout-current-user)
11. [`src/api/dashboard/patients.ts`](#11-srcapidashboardpatientsts)
12. [`src/api/dashboard/appointments.ts`](#12-srcapidashboardappointmentsts)
13. [`src/api/dashboard/billing.ts`](#13-srcapidashboardbillingts)
14. [`src/api/dashboard/reports.ts`](#14-srcapidashboardreportsts)
15. [Helpers: money and dates](#15-helpers-money-and-dates)
16. [Using the API in Svelte 5 components](#16-using-the-api-in-svelte-5-components)
17. [Route → function map](#17-route--function-map)
18. [Error codes → UI behaviour](#18-error-codes--ui-behaviour)
19. [Checklist](#19-checklist)

---

## 1. Read this first: differences from `DASHBOARD_BUILD_GUIDE.md`

[`DASHBOARD_BUILD_GUIDE.md`](DASHBOARD_BUILD_GUIDE.md) describes a **generic** analytics backend.
The MedCare gateway works differently. When you call the MedCare API, follow **this** file, not
section 3, 7 (`types.ts`, `errors.ts`, `auth.svelte.ts`, `http.ts`, `dashboard.ts`,
`realtime.svelte.ts`) or 9 of the build guide.

| Topic | Build guide says | MedCare gateway actually does |
|---|---|---|
| Login body | `{ email, password, remember }` | `{ username, password }` |
| Login response | `{ access_token, token_type, expires_in, user }` | `{ data: { token, token_type, expires_at, expires_in, user } }` (wrapped in `data`) |
| `user` shape | `{ id, name, email, avatar_url, role }` | `{ id, tenant_id, username, full_name, role }`. No email, no avatar. |
| Success bodies | Plain JSON | Always wrapped: `{ data, meta? }` |
| Error bodies | `{ message, errors: { field: [...] } }` | `{ error: { code, message, details?: string[] } }` |
| Refresh token | `POST /api/auth/refresh` + refresh cookie, silent refresh, retry on 401 | **No refresh endpoint, no refresh token.** When the token expires the user logs in again. Never retry a `401`. |
| Where the token lives | Access token in memory, refresh token in a cookie | The login sets an **HttpOnly cookie** holding the JWT (`Path=/`, `SameSite=Lax`). Same-origin SPA: let the cookie do the work (section 3). |
| Logout | `204`, deny-list in Redis | `200 { data: { logged_out: true } }`. No deny-list: a copied Bearer token stays valid until it expires. |
| Dashboard endpoints | `/api/dashboard/analytics/*`, `/api/notifications`, `/api/system/announcement` | **Do not exist.** Available routes: section 17. |
| Realtime | Browser connects to RabbitMQ Web STOMP (`/ws`) | **No browser realtime.** RabbitMQ is server-internal only (server-to-server events). Do not open a STOMP/WebSocket connection; `@stomp/stompjs` is not used for MedCare. Reload data after writes instead. |
| Redis | Server side only | Same: server side only (short-lived list cache). The frontend never talks to Redis. |
| Pagination | — | None. Lists return all rows for the clinic. |

---

## 2. Rules for frontend code

1. **All HTTP goes through `src/api/http.ts`.** Components call the functions in `src/api/**`,
   never `axios` or `fetch` directly.
2. **Every function returns the unwrapped `data`** (and `meta` where a route has it).
   Errors are always thrown as `ApiError` (section 7).
3. **Never store the token** in `localStorage`, `sessionStorage`, IndexedDB or a readable cookie.
4. **Never log** tokens, passwords, request/response bodies or patient fields (`console.log`,
   error trackers, analytics). Log only `ApiError.code` and `ApiError.status`.
5. **Never send card numbers** (card number, CVV, expiry). The API does not accept them.
6. **Never send `tenant_id`.** The clinic always comes from the logged-in user's token.
7. **Send money as strings** (`'50.00'`), never as JS numbers you calculated.
8. **Decide by `ApiError.code` / `ApiError.status`**, never by message text.
9. Use `import type { ... }` for type-only imports (the Svelte TS config uses `verbatimModuleSyntax`).
10. Show `national_id` only as the API returns it (already masked).

---

## 3. How auth works for this SPA

Full explanation: backend guide sections 3 and 4. What it means here:

### 3.1 Mode A — same origin + HttpOnly cookie (**recommended, default**)

Use this when the SPA and `/api` are served from the same origin (production: one domain behind a
reverse proxy; development: the Vite proxy in section 5).

```text
login()  ──POST /api/auth/login──▶  server sets HttpOnly cookie "medcare_token" (the JWT)
                                     and returns { token, expires_at, expires_in, user }
         ◀──────────────────────────  we keep `user` and `expires_at` in memory,
                                      we IGNORE `token` (JS never touches it)

any call ──GET /api/patients───────▶  browser attaches the cookie automatically
                                      server verifies the JWT on every request

page reload ──GET /api/auth/me─────▶  200 → still logged in (cookie still valid)
                                      401 → show the login page

401 on any call ─────────────────────▶ clear in-memory user, show login page (NO retry)

logout() ──POST /api/auth/logout───▶  server clears the cookie and the session
```

- The JWT never enters JavaScript, so an XSS bug cannot steal it.
- After a page reload you do not know `expires_at` any more. That is fine: the next `401` sends the
  user to the login page.
- The legacy MedCare HTML pages use the same cookie. Logging in on one also logs in the other.

### 3.2 Mode B — Bearer token in memory (only for a different origin)

Use this only if the SPA must run on a different origin than the API.

- The backend team must add the SPA's exact origin to the server's CORS allow-list.
- Keep `token` **in memory only** (a module variable). Send `Authorization: Bearer <token>`.
- Set `withCredentials: false` so no cookies are involved.
- After a page reload the token is gone. There is no refresh endpoint, so the user logs in again.
- You can read `exp` from the token with `jwt-decode` (section 9). Never trust it for security.

### 3.3 Token facts you may need

| Fact | Value |
|---|---|
| Algorithm | HS256, verified by the server only. The browser never verifies or creates tokens. |
| Claims | `iss` = `"medcare-crm"`, `aud` = `"medcare-crm-web"`, `iat`, `nbf`, `exp` (Unix seconds), `jti`, `sub` (user id as **string**), `tid` (clinic id, number) |
| Lifetime | Set by the server, at most 24 h. Use `expires_in` from the login response. Never hard-code it. |
| Refresh | None |
| Roles | `admin`, `doctor`, `receptionist`. Doctors see only their own appointments. |

---

## 4. File layout

Files that already exist in this project are marked **(exists)**. The others are new files this
reference introduces.

```
src/api/
├── types.ts                  (new)    all API types              → section 6
├── errors.ts                 (new)    ApiError + toApiError()    → section 7
├── http.ts                   (new)    axios instance             → section 8
├── money.ts                  (new)    money/date helpers         → section 15
├── jwt.tsx                   (exists) token helpers, Mode B only → section 9
├── auth/
│   └── auth.ts               (exists) login / logout / me        → section 10
└── dashboard/
    ├── patients.ts           (exists)                            → section 11
    ├── appointments.ts       (exists)                            → section 12
    ├── billing.ts            (exists)                            → section 13
    └── reports.ts            (exists)                            → section 14
```

> **Note on `jwt.tsx`:** `tsconfig.app.json` includes only `src/**/*.ts`, `*.js` and `*.svelte`.
> A `.tsx` file is **not type-checked** by `svelte-check`, and the file contains no JSX. Rename it
> to `jwt.ts` when you fill it in. This guide calls it `jwt.ts` from here on.

Imports below are relative (`../types`), because this project has no `$lib` alias.

---

## 5. Dev server setup (same origin)

The PHP gateway expects paths that start with `/api`. In development, proxy `/api` from Vite to the
local PHP server so the browser sees one origin and the HttpOnly cookie works (Mode A).

Reference addition to `vite.config.ts`:

```ts
import { svelte } from '@sveltejs/vite-plugin-svelte';
import { defineConfig } from 'vite';

export default defineConfig({
  devtools: { apply: 'serve' },
  plugins: [svelte()],
  server: {
    proxy: {
      // Do NOT rewrite the path: the PHP gateway routes on /api/...
      '/api': { target: 'http://localhost:<php-port>', changeOrigin: true },
    },
  },
});
```

Replace `<php-port>` with the port the backend team gives you for the local PHP container.

- The auth cookie gets the `Secure` flag only on HTTPS, so it also works on `http://localhost` in development.
- Do **not** add a `/ws` proxy for MedCare (there is no browser realtime).
- In production, put the SPA and `/api` behind the same domain (reverse proxy) for the same reason.

---

## 6. `src/api/types.ts` — all request and response types

All JSON keys are `snake_case`, exactly as the server sends them.
Value types follow the database driver: **integer columns → `number`**, **money/decimal columns →
`string`** (for example `"120.00"`), nullable columns → `| null`.

```ts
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
  | 'bad_request'            // 400 body is not valid JSON / not a JSON object
  | 'invalid_credentials'    // 401 login failed (any reason, always generic)
  | 'unauthenticated'        // 401 token missing / invalid / expired
  | 'no_tenant'              // 403 session has no clinic
  | 'route_not_found'        // 404 unknown path, or non-numeric/zero {id}
  | 'not_found'              // 404 record missing or in another clinic
  | 'method_not_allowed'     // 405
  | 'create_failed'          // 409 patient not created (usually duplicate MRN)
  | 'invoice_state'          // 409 invoice is void or already fully paid
  | 'payload_too_large'      // 413 body > 64 KB
  | 'unsupported_media_type' // 415 POST body without Content-Type: application/json
  | 'validation_failed'      // 422 see details[]
  | 'internal_error'         // 500
  | 'service_unavailable';   // 503 retry later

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
  name: string;               // "MedCare CRM API"
  version: string;            // "v1"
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
  /** The JWT. Mode A: ignore it (the HttpOnly cookie is used). Mode B: keep in memory only. */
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

/** Claims inside the JWT (read-only, never verified in the browser). Mode B only. */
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
  /** May be null or "" when not given */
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

/** POST /api/patients and POST /api/appointments → data (HTTP 201) */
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
  /** Patient fields */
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
```

---

## 7. `src/api/errors.ts` — the error class

The server sends `{ error: { code, message, details? } }`. This maps every failure (server error,
network error, cancelled request, CSV-download error) into one `ApiError`.

```ts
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

  /** Worth retrying later (GET requests only — see section 18) */
  get isRetryable(): boolean {
    return this.status === 503 || this.status === 429 || this.code === 'network_error';
  }
}

/** True when the request was cancelled with an AbortController (component unmounted, filter changed) */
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
```

---

## 8. `src/api/http.ts` — the axios client

One axios instance for the whole app. It:

- uses the base path `/api` (same origin),
- maps every error to `ApiError`,
- calls one global "session expired" handler on `401 unauthenticated` / `403 no_tenant`,
- **does not refresh and does not retry** (the server has no refresh endpoint).

```ts
import axios, { type AxiosRequestConfig } from 'axios';
import { toApiError } from './errors';
import type { ApiSuccess } from './types';

/* ---------- auth mode (section 3) ---------- */

/** 'cookie' = Mode A (recommended). 'bearer' = Mode B (different origin only). */
const AUTH_MODE: 'cookie' | 'bearer' = 'cookie';

/** Mode B only: the token lives in this variable, never in storage. */
let bearerToken: string | null = null;
export function setBearerToken(token: string | null): void {
  bearerToken = AUTH_MODE === 'bearer' ? token : null;
}

/* ---------- session-expired hook ---------- */

let onSessionExpired: () => void = () => {};
/** Register once at app start, e.g. to clear the user and show the login page. */
export function setSessionExpiredHandler(handler: () => void): void {
  onSessionExpired = handler;
}

/* ---------- instance ---------- */

export const http = axios.create({
  baseURL: '/api',
  timeout: 15_000,
  headers: { Accept: 'application/json' },
  // Mode A: same-origin requests send the HttpOnly cookie. Mode B: no cookies at all.
  withCredentials: AUTH_MODE === 'cookie',
});

http.interceptors.request.use((config) => {
  if (AUTH_MODE === 'bearer' && bearerToken) {
    config.headers.set('Authorization', `Bearer ${bearerToken}`);
  }
  // axios sets "Content-Type: application/json" automatically for plain-object bodies.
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
    return Promise.reject(apiError);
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
```

Notes:

- **Never retry a `401`**, and never retry `POST /api/invoices/{id}/payments` automatically.
- Do not add an HTTP cache layer. The server sends `Cache-Control: no-store` on purpose.

---

## 9. `src/api/jwt.tsx` — token helpers (Bearer mode only)

Rename to `src/api/jwt.ts` (see section 4). **Not needed in Mode A**: there the token is in an
HttpOnly cookie that JavaScript cannot read.

```ts
import { jwtDecode } from 'jwt-decode';
import type { JwtClaims } from './types';

/** Read claims WITHOUT verifying. For UI timing only, never for security decisions. */
export function readClaims(token: string): JwtClaims | null {
  try {
    return jwtDecode<JwtClaims>(token);
  } catch {
    return null;
  }
}

/** Local expiry in ms. Uses expires_in (server clock), so a wrong device clock does not matter. */
export function localExpiryMs(expiresIn: number): number {
  return Date.now() + expiresIn * 1000;
}

/** True when less than `marginSec` seconds remain → send the user to log in again. */
export function isExpiringSoon(expiryMs: number | null, marginSec = 60): boolean {
  return expiryMs === null || Date.now() >= expiryMs - marginSec * 1000;
}
```

---

## 10. `src/api/auth/auth.ts` — login, logout, current user

| Function | Route | Returns |
|---|---|---|
| `getApiIndex()` | `GET /api` (public) | `ApiIndex` |
| `health()` | `GET /api/health` (public) | `HealthStatus` |
| `login(req)` | `POST /api/auth/login` (public) | `LoginResponse` |
| `logout()` | `POST /api/auth/logout` | `void` |
| `me(opts?)` | `GET /api/auth/me` | `UserProfile` |

```ts
import { getData, postData, setBearerToken, type RequestOptions } from '../http';
import type { ApiIndex, HealthStatus, LoginRequest, LoginResponse, LogoutResponse, UserProfile } from '../types';

export function getApiIndex(): Promise<ApiIndex> {
  return getData<ApiIndex>('/');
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
  setBearerToken(res.token); // no-op in Mode A (cookie); keeps it in memory in Mode B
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
```

Reference session state (Svelte 5 runes, file `src/api/auth/session.svelte.ts`, imported as
`./session.svelte.js`):

```ts
import { me } from './auth';
import { setSessionExpiredHandler } from '../http';
import type { UserProfile } from '../types';

export const session = $state<{ user: UserProfile | null; ready: boolean }>({ user: null, ready: false });

/** Call once in main.ts / App.svelte */
export async function initSession(): Promise<void> {
  setSessionExpiredHandler(() => { session.user = null; });   // App.svelte shows <Login/> when user is null
  try {
    session.user = await me();
  } catch {
    session.user = null;
  } finally {
    session.ready = true;
  }
}
```

---

## 11. `src/api/dashboard/patients.ts`

| Function | Route | Returns |
|---|---|---|
| `listPatients(params?, opts?)` | `GET /api/patients?q=&status=` | `{ data: PatientListItem[]; meta: PatientListMeta }` |
| `createPatient(body)` | `POST /api/patients` → 201 | `CreatedId` |
| `getPatient(id, opts?)` | `GET /api/patients/{id}` | `PatientDetail` |

```ts
import { cleanParams, getData, getWithMeta, postData, type RequestOptions } from '../http';
import type {
  CreatedId, CreatePatientRequest, PatientDetail, PatientListItem, PatientListMeta, PatientSearchParams,
} from '../types';

/** Sorted by last name, first name. May be served from a short server cache (≈1 min). */
export function listPatients(params?: PatientSearchParams, opts?: RequestOptions) {
  return getWithMeta<PatientListItem[], PatientListMeta>('/patients', cleanParams(params), opts);
}

/**
 * Errors:
 *  422 validation_failed → details e.g. "mrn is required.", "Invalid email format",
 *                          "Invalid phone format", "Invalid date of birth"
 *  409 create_failed     → usually a duplicate MRN in this clinic
 */
export function createPatient(body: CreatePatientRequest): Promise<CreatedId> {
  return postData<CreatedId>('/patients', body);
}

/** national_id is already masked by the server. 404 not_found = missing or another clinic. */
export function getPatient(id: number, opts?: RequestOptions): Promise<PatientDetail> {
  return getData<PatientDetail>(`/patients/${encodeURIComponent(String(id))}`, undefined, opts);
}
```

- Debounce the search box (~300 ms) and pass an `AbortSignal` so old searches are cancelled.
- After `createPatient`, call `listPatients` again. The server clears the cache, so the new
  patient appears at once.

---

## 12. `src/api/dashboard/appointments.ts`

| Function | Route | Returns |
|---|---|---|
| `listAppointments(params?, opts?)` | `GET /api/appointments?status=&visit_type=` | `{ data: AppointmentListItem[]; meta: AppointmentListMeta }` |
| `createAppointment(body)` | `POST /api/appointments` → 201 | `CreatedId` |
| `getAppointmentSummary(opts?)` | `GET /api/appointments/summary` | `AppointmentSummary` |

```ts
import { cleanParams, getData, getWithMeta, postData, type RequestOptions } from '../http';
import type {
  AppointmentListItem, AppointmentListMeta, AppointmentListParams, AppointmentSummary,
  CreateAppointmentRequest, CreatedId,
} from '../types';

/** Newest first. Doctors get only their own (meta.scope === 'doctor'). */
export function listAppointments(params?: AppointmentListParams, opts?: RequestOptions) {
  return getWithMeta<AppointmentListItem[], AppointmentListMeta>('/appointments', cleanParams(params), opts);
}

/**
 * 422 validation_failed, details can include:
 *  "Invalid patient.", "Invalid doctor.", "Invalid appointment date.", "Invalid visit type.",
 *  "Chief complaint must be valid text of 255 characters or fewer.", "Invalid consultation fee.",
 *  "Selected patient or doctor is not available for this clinic."
 * The server does NOT check double bookings.
 */
export function createAppointment(body: CreateAppointmentRequest): Promise<CreatedId> {
  return postData<CreatedId>('/appointments', body);
}

export function getAppointmentSummary(opts?: RequestOptions): Promise<AppointmentSummary> {
  return getData<AppointmentSummary>('/appointments/summary', undefined, opts);
}
```

An `<input type="datetime-local">` value (`"2026-12-10T09:30"`) can be sent unchanged as
`appointment_date`. It is read as clinic local time.

---

## 13. `src/api/dashboard/billing.ts`

| Function | Route | Returns |
|---|---|---|
| `listInvoices(params?, opts?)` | `GET /api/invoices?status=` | `{ data: InvoiceListItem[]; meta: InvoiceListMeta }` |
| `previewInvoiceTotal(body)` | `POST /api/invoices/preview-total` | `PreviewTotalResponse` |
| `recordPayment(invoiceId, body)` | `POST /api/invoices/{id}/payments` → 201 | `RecordPaymentResponse` |

```ts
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
 * The body type has no card fields on purpose. Never add any.
 */
export function recordPayment(invoiceId: number, body: RecordPaymentRequest): Promise<RecordPaymentResponse> {
  return postData<RecordPaymentResponse>(
    `/invoices/${encodeURIComponent(String(invoiceId))}/payments`,
    { amount: body.amount, payment_method: body.payment_method },   // whitelist: nothing else is sent
  );
}
```

---

## 14. `src/api/dashboard/reports.ts`

| Function | Route | Returns |
|---|---|---|
| `getRevenueReport(params?, opts?)` | `GET /api/reports/revenue?from=&to=` | `RevenueReport` |
| `downloadRevenueCsv(params?)` | `GET /api/reports/revenue/export?from=&to=` | `void` (saves `clinic_report.csv`) |

```ts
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
```

In Mode A a plain link also works, because the cookie is sent:
`<a href="/api/reports/revenue/export?from=2026-11-01&to=2026-11-30">Download CSV</a>`.
Never put the token in a URL.

CSV columns: `Doctor,Billed,Collected,Invoices` (invoice numbers joined with `"; "`).

---

## 15. Helpers: money and dates

Reference `src/api/money.ts`:

```ts
import type { DateTimeString, MoneyString } from './types';

/** "120.50" → 12050. String-based, no float rounding errors. */
export function toCents(value: MoneyString): number {
  const [whole, frac = ''] = value.trim().split('.');
  const sign = whole.startsWith('-') ? -1 : 1;
  return sign * (Math.abs(parseInt(whole, 10) || 0) * 100 + parseInt((frac + '00').slice(0, 2), 10));
}

/** 12050 → "120.50" (the format the API accepts for amounts) */
export function centsToMoney(cents: number): MoneyString {
  const sign = cents < 0 ? '-' : '';
  const abs = Math.abs(Math.round(cents));
  return `${sign}${Math.floor(abs / 100)}.${String(abs % 100).padStart(2, '0')}`;
}

/** Remaining balance of an invoice, in cents */
export function remainingCents(inv: { total_due: MoneyString; amount_paid: MoneyString }): number {
  return toCents(inv.total_due) - toCents(inv.amount_paid);
}

/** Display: 98.1 → "98.10" (for preview-total numbers and new_paid) */
export function formatAmount(value: number | MoneyString): string {
  return typeof value === 'number' ? value.toFixed(2) : centsToMoney(toCents(value));
}

/** Server datetime is clinic local time (Asia/Singapore, UTC+8, no DST) without an offset. */
export function parseClinicDateTime(value: DateTimeString): Date {
  return new Date(value.replace(' ', 'T') + '+08:00');
}

/** Token expiry (Unix SECONDS) → Date */
export function fromUnixSeconds(seconds: number): Date {
  return new Date(seconds * 1000);
}
```

Use `centsToMoney(...)` to build the `amount` string for `recordPayment`. Never use
`String(0.1 + 0.2)`.

---

## 16. Using the API in Svelte 5 components

Runes only (`$state`, `$derived`, `$effect`, `$props`). Cancel in-flight requests when inputs
change or the component unmounts.

### 16.1 List with filter (patients)

```svelte
<script lang="ts">
  import { listPatients } from '../api/dashboard/patients';
  import { isCanceled, type ApiError } from '../api/errors';
  import type { PatientListItem, PatientStatus } from '../api/types';

  let q = $state('');
  let status = $state<PatientStatus | ''>('');
  let rows = $state<PatientListItem[]>([]);
  let error = $state<ApiError | null>(null);
  let loading = $state(false);

  $effect(() => {
    const controller = new AbortController();
    const query = q;              // read reactive values synchronously so the effect tracks them
    const filter = status;
    const timer = setTimeout(async () => {
      loading = true;
      error = null;
      try {
        rows = (await listPatients({ q: query, status: filter }, { signal: controller.signal })).data;
      } catch (e) {
        if (!isCanceled(e)) error = e as ApiError;
      } finally {
        loading = false;
      }
    }, 300);                      // debounce

    return () => { clearTimeout(timer); controller.abort(); };
  });
</script>
```

### 16.2 Form with 422 details (record payment)

```svelte
<script lang="ts">
  import { recordPayment } from '../api/dashboard/billing';
  import { ApiError } from '../api/errors';

  let { invoiceId, onPaid }: { invoiceId: number; onPaid: () => void } = $props();

  let amount = $state('');
  let method = $state('cash');
  let pending = $state(false);
  let messages = $state<string[]>([]);

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (pending) return;                      // no double submit
    pending = true;
    messages = [];
    try {
      const res = await recordPayment(invoiceId, { amount: amount.trim(), payment_method: method });
      onPaid();                               // parent reloads listInvoices(); show res.reference_no
    } catch (e) {
      const err = e instanceof ApiError ? e : null;
      if (err?.code === 'validation_failed') messages = err.details;
      else if (err?.code === 'invoice_state' || err?.code === 'not_found') messages = [err.message];
      else messages = ['The payment status is unknown. Refresh the invoice before trying again.'];
      // never retry automatically
    } finally {
      pending = false;
    }
  }
</script>

<form onsubmit={submit}>
  <!-- inputs bound to amount / method; button disabled={pending} -->
</form>
```

---

## 17. Route → function map

| # | Method | Path | Auth | Function | File |
|---|---|---|---|---|---|
| 1 | GET | `/api` | public | `getApiIndex()` | `auth/auth.ts` |
| 2 | GET | `/api/health` | public | `health()` | `auth/auth.ts` |
| 3 | POST | `/api/auth/login` | public | `login(req)` | `auth/auth.ts` |
| 4 | POST | `/api/auth/logout` | JWT | `logout()` | `auth/auth.ts` |
| 5 | GET | `/api/auth/me` | JWT | `me()` | `auth/auth.ts` |
| 6 | GET | `/api/patients` | JWT | `listPatients(params)` | `dashboard/patients.ts` |
| 7 | POST | `/api/patients` | JWT | `createPatient(body)` | `dashboard/patients.ts` |
| 8 | GET | `/api/patients/{id}` | JWT | `getPatient(id)` | `dashboard/patients.ts` |
| 9 | GET | `/api/appointments` | JWT | `listAppointments(params)` | `dashboard/appointments.ts` |
| 10 | POST | `/api/appointments` | JWT | `createAppointment(body)` | `dashboard/appointments.ts` |
| 11 | GET | `/api/appointments/summary` | JWT | `getAppointmentSummary()` | `dashboard/appointments.ts` |
| 12 | GET | `/api/invoices` | JWT | `listInvoices(params)` | `dashboard/billing.ts` |
| 13 | POST | `/api/invoices/preview-total` | JWT | `previewInvoiceTotal(body)` | `dashboard/billing.ts` |
| 14 | POST | `/api/invoices/{id}/payments` | JWT | `recordPayment(id, body)` | `dashboard/billing.ts` |
| 15 | GET | `/api/reports/revenue` | JWT | `getRevenueReport(params)` | `dashboard/reports.ts` |
| 16 | GET | `/api/reports/revenue/export` | JWT | `downloadRevenueCsv(params)` | `dashboard/reports.ts` |

There are **no** update or delete routes, no refresh route, no notification/analytics routes and
no realtime channel.

---

## 18. Error codes → UI behaviour

| `ApiError.code` | Status | UI behaviour | Auto-retry? |
|---|---|---|---|
| `network_error` *(client)* | 0 | "Check your connection" | GET only, with backoff |
| `bad_request` | 400 | Bug in our request. Generic error. | No |
| `invalid_credentials` | 401 | Login form: "Username or password is incorrect." | No |
| `unauthenticated` | 401 | Handled globally: clear user, show login | **Never** |
| `no_tenant` | 403 | Handled globally: clear user, show login | **Never** |
| `route_not_found` | 404 | Bug in our URL. Generic error. | No |
| `not_found` | 404 | "Not found" (may belong to another clinic) | No |
| `method_not_allowed` | 405 | Bug in our request | No |
| `create_failed` | 409 | "This MRN may already exist." | No |
| `invoice_state` | 409 | Show `message`, reload the invoice list | No |
| `payload_too_large` | 413 | "Too much data" | No |
| `unsupported_media_type` | 415 | Bug: missing JSON content type | No |
| `validation_failed` | 422 | Show `details[]` next to the form | No |
| `internal_error` | 500 | Generic error | No |
| `service_unavailable` | 503 | "Service temporarily unavailable" | GET only: wait 1 s, 2 s, 4 s, then stop. **Never for payments.** |
| `unknown_error` *(client)* | any | Generic error | No |

Treat an HTTP `429` like `503` (no rate limit is published today, but one may be added).

When reporting a problem, send the time, route and `code`/`status`, **never** bodies, tokens or
patient data.

---

## 19. Checklist

- [ ] Calls go through `src/api/http.ts` only; no `axios`/`fetch` in components.
- [ ] Mode A (same origin + HttpOnly cookie) is used; the token is ignored in JS.
- [ ] Vite dev proxy forwards `/api` to PHP **without** rewriting the path.
- [ ] App start calls `me()`. A `401` shows the login page.
- [ ] No refresh logic and no `401` retry anywhere.
- [ ] `logout()` is called on sign-out, and in-memory user state is cleared.
- [ ] No token, password, body or patient field in `console.*`, error trackers or analytics.
- [ ] No STOMP/WebSocket connection for MedCare; data is reloaded after writes.
- [ ] Money sent as strings (`centsToMoney`); preview totals displayed, never recomputed.
- [ ] Pay button disabled while pending; payments never retried automatically.
- [ ] `422` `details` shown next to form fields.
- [ ] Search inputs debounced and cancelled with `AbortController`.
- [ ] Revenue report sends **both** `from` and `to`, or neither.
- [ ] `jwt.tsx` renamed to `jwt.ts` so it is type-checked (only needed for Mode B).
- [ ] No `tenant_id` and no card fields in any request.
