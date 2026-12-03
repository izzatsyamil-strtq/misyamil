# MED-102 — Fixing Output: Follow-Up Summary & Cross-Tenant Validation

- **Ticket**: [MED-102_change_request_appointment_reminder.md](MED-102_change_request_appointment_reminder.md)
- **File changed**: `public/appointments.php`
- **Files reviewed**: `public/appointments.php`, `config/db.php`, `includes/helpers.php`, `includes/auth.php`, `logs/app.log`, `docs/architecture.md`, `docs/coding-standards.md`, `database/schema.sql`
- **Verification status**: ⚠️ **Not executed.** No lint, PHPUnit run or manual test has been done (the code was not to be run, per instructions). Nothing in this document claims tests passed.

---

## 1. Ticket Summary

| Item | Requirement |
|---|---|
| Summary bar | Total scheduled appointments and total projected consultation fees for the current clinic |
| Quick filter | Show only `visit_type = 'follow_up'` |
| Security (QA audit) | `POST /appointments.php?action=schedule` must check that `patient_id` and `doctor_id` belong to the logged-in `tenant_id` |

---

## 2. Confirmed Findings (original code, before the fix)

Line numbers refer to the **original** `public/appointments.php`.

| # | Location | Finding | Severity |
|---|---|---|---|
| F1 | `appointments.php:16-17, 23` | `patient_id` and `doctor_id` are cast to int but never checked against `tenant_id`. The foreign keys only check that the row exists, not which tenant owns it. A clinic 1 user can book clinic 2's patient or doctor, and the listing JOIN (`:38-39`) then shows that patient's MRN and name on clinic 1's screen. This is the same type of tenant leak as the one recorded in `logs/app.log:4`. | **High** — security/compliance |
| F2 | `appointments.php:18-26` | The INSERT is built by pasting strings together with `db_escape()`. That breaks coding standard #2 ("never interpolate variables into SQL"). | High |
| F3 | `appointments.php:18-21` | No validation: `visit_type` is not allow-listed, the date is not checked, and the fee may be negative. Because `db.php:33` sets `sql_mode = 'NO_ENGINE_SUBSTITUTION'` (non-strict), invalid ENUM or date values are **silently saved** as `''` or `0000-00-00 00:00:00`. | High — data integrity |
| F4 | `appointments.php:20` → `helpers.php` `sanitize_input()` | Calls `get_magic_quotes_gpc()`, which was **removed in PHP 8.0**. On PHP 8.3 every scheduling POST would fail with a fatal error. | **Blocker** for PHP 8.3 |
| F5 | `config/db.php:23-69` | The whole wrapper uses `mysql_*`, which was **removed in PHP 7.0**. | **Blocker** for PHP 8.3 |
| F6 | `appointments.php:15` | Reads `$_POST['action']` without `isset()`. On PHP 8 this gives "Undefined array key" warnings for POSTs that don't send it. | Medium |
| F7 | `appointments.php:15` | No CSRF token and no role check on a state-changing POST. | Medium |
| F8 | `appointments.php:35, 43` | The GET `status` filter is not allow-listed. It is escaped, so the risk is low. | Low |
| F9 | `appointments.php:36` | `SELECT a.*` pulls `clinical_notes` (sensitive) into memory even though the page never shows it. | Low — data minimisation |

## 3. Hypotheses (not verified)

- **H1**: Production may already contain appointments whose `patient_id` or `doctor_id` belongs to another tenant, because F1 has been open in production. Not checked, since no database was queried. See the audit queries in §7.
- **H2**: `logs/app.log:4` (a tenant leak in patient search) points to tenant scoping being a systemic issue, not something limited to this page. MED-101 covers the search case.

---

## 4. Missing Information & Clarifications

The questions below were raised with Operations/QA **before** implementation. The answers given are listed.

| # | Question | Raised with | Decision |
|---|---|---|---|
| Q1 | Should cancelled / `no_show` appointments be left out of the projected fee summary? | Operations | **Count `status = 'scheduled'` only.** Cancelled, no_show and completed are left out. |
| Q2 | Should doctors see only their own appointments, or the whole clinic's? | Operations | **Doctors see only their own** (`doctor_id = current user`). Admin and receptionist see the whole clinic. |
| Q3 | Use PDO directly, or stay compatible with `db.php` until migration? | QA / Tech lead | **PDO in `appointments.php` only**, with syntax that works on both PHP 5.6 and 8.3. `db.php` and `helpers.php` stay as they are for the other pages. |
| Q4 | Besides tenant ownership, what else must be true when scheduling? | QA | **The doctor must have `role = 'doctor'` and `is_active = 1`.** |
| Q4 (not selected) | Patient must be `active`; no past dates; role gate (admin/receptionist only) + CSRF token | QA | **Not in scope.** Not implemented. Recommended as follow-ups (§8). |

Assumption made without explicit confirmation:
- The summary bar shows overall totals and **ignores** the list filters (status / follow-up), because the ticket says "for the current clinic". For doctors, the totals cover only their own appointments, in line with Q2.

---

## 5. Impact & Security Assessment

| Area | Assessment |
|---|---|
| **Who is affected** | Every tenant. Any logged-in user (any role) could create appointments pointing at another clinic's patients or doctors. |
| **Confidentiality** | Patient MRN and name (PII) from another tenant could show up in the wrong clinic's appointment list. This breaks *Multi-Tenant Isolation* (`docs/architecture.md:23`). |
| **Integrity** | Cross-tenant references, plus invalid ENUM/date values saved silently (F3), damage appointment, utilisation and revenue reports (`reports.php`) and any invoices created from these appointments. |
| **Availability (PHP 8.3)** | Before the fix, the scheduling POST crashed on PHP 8.3 (F4, F5). |
| **Compliance** | PII exposure across tenants is a privacy incident that may need to be reported, depending on what the H1 audit finds. |
| **Exploitability** | Low skill: change a hidden or numeric form field. Needs a valid login. |
| **Overall rating** | **High** |

---

## 6. Fix Implemented

Line numbers refer to the **updated** `public/appointments.php`.

### 6.1 Security (POST `action=schedule`)

| Change | Location | Addresses |
|---|---|---|
| `isset`-safe input reader `appt_input()` (missing keys and arrays become `''`) | `:44-46`, `:66` | F6 |
| IDs checked with `FILTER_VALIDATE_INT` (min 1) | `:68-70` | F3 |
| Date parsed and round-trip checked (`datetime-local` or MySQL format) | `appt_parse_datetime()` `:51-60` | F3 |
| `visit_type` checked against the schema ENUM (strict `in_array`) | `:88` | F3 |
| Complaint limited to 255 characters; fee must be a number from 0 to 99,999,999.99 | `:91-96` | F3 |
| **Patient must belong to the tenant** — `SELECT … WHERE id = ? AND tenant_id = ?` | `:105` | **F1** |
| **Doctor must belong to the tenant, have `role='doctor'` and `is_active=1`** | `:110-113` | **F1**, Q4 |
| Same message whether the record is missing or in another tenant (no enumeration) | `:116-118` | F1 |
| Prepared INSERT through PDO (`ERRMODE_EXCEPTION`, `EMULATE_PREPARES = false`) | `:26-38`, `:121-133` | F2 |
| `PDOException` caught; only the SQLSTATE is logged (no SQL, no parameters, no PII) | `:136-140` | PII logging rule |
| `sanitize_input()` call removed | — | **F4** |
| `require config/db.php` and `helpers.php` removed; no `mysql_*` calls on this page | `:12` | **F5** |

### 6.2 Listing & feature work

| Change | Location | Addresses |
|---|---|---|
| Doctor scope: `AND a.doctor_id = ?` when the role is `doctor` | `:157-169` | Q2 |
| Summary query: `COUNT(*)` and `SUM(consultation_fee)` where `status = 'scheduled'` | `:175-184` | Requirement 1–2, Q1 |
| Follow-up quick filter (`?visit_type=follow_up`), keeps any active status filter | `:150-153`, `:242-255` | Requirement 3 |
| `status` and `visit_type` GET filters allow-listed | `:147-153` | F8 |
| JOINs tenant-scoped (`p.tenant_id = a.tenant_id`, `u.tenant_id = a.tenant_id`) so old cross-tenant rows can't leak PII | `:191-192` | F1 (defence in depth) |
| Columns listed explicitly; `clinical_notes` no longer fetched | `:188-190` | F9 |
| Output escaping kept; `APP_NAME` escaped, tenant id cast to int | template | XSS hygiene |

### 6.3 Compatibility notes

- No PHP 7+ only syntax (`??`, scalar/return type hints). `declare(strict_types=1)` was left out because this is a page script that still has to run on PHP 5.6, not an extracted class.
- `config/db.php` is still loaded indirectly through `includes/auth.php`. On PHP 8.3 that file only *defines* functions that wrap `mysql_*`. It doesn't fail unless one of them is **called**, and this page calls none.
- **Behaviour change:** this page's PDO connection uses the server's default `sql_mode` (strict in MySQL 5.7), not the legacy `NO_ENGINE_SUBSTITUTION`. Inputs are validated before the INSERT, so no change is expected for valid data.

---

## 7. Data Audit (recommended before release — not executed)

```sql
-- Appointments referencing a patient from another tenant
SELECT a.id, a.tenant_id, a.patient_id, p.tenant_id AS patient_tenant
FROM appointments a
JOIN patients p ON p.id = a.patient_id
WHERE p.tenant_id <> a.tenant_id;

-- Appointments referencing a doctor from another tenant, or a non-doctor user
SELECT a.id, a.tenant_id, a.doctor_id, u.tenant_id AS doctor_tenant, u.role
FROM appointments a
JOIN users u ON u.id = a.doctor_id
WHERE u.tenant_id <> a.tenant_id OR u.role <> 'doctor';
```

After the fix, rows returned here **no longer appear** in the appointments list (because of the tenant-scoped JOINs). Operations should decide whether to correct them or cancel them.

---

## 8. Remaining Risks & Follow-Ups

| # | Item | Recommendation |
|---|---|---|
| R1 | No CSRF token on the scheduling POST | New ticket: add a session-bound CSRF token |
| R2 | No role check: any role (including doctor) can POST a schedule | Confirm with Operations; restrict to admin/receptionist if agreed |
| R3 | Patient `status` (inactive/archived) not checked | Confirm with Operations |
| R4 | Past appointment dates accepted | Confirm with Operations |
| R5 | The page has no scheduling form, only the POST handler | Clarify whether a UI form is in scope for MED-102 |
| R6 | `helpers.php` `sanitize_input()` still breaks on PHP 8 for other callers | Track under the PHP 8.3 migration (separate commit, per coding standard #7) |
| R7 | No automated tests | Add PHPUnit tests (see §9) |

---

## 9. Test Plan (to be executed — not yet run)

| # | Scenario | Expected |
|---|---|---|
| T1 | Tenant 1 user schedules a tenant 1 patient with a tenant 1 active doctor | "Appointment scheduled." Row has `tenant_id = 1`, `status = 'scheduled'` |
| T2 | Tenant 1 user submits a `patient_id` owned by tenant 2 | "Selected patient or doctor is not available for this clinic." No row inserted |
| T3 | Tenant 1 user submits a `doctor_id` owned by tenant 2 | Same as T2 |
| T4 | `doctor_id` is a receptionist, or an inactive doctor, in tenant 1 | Same as T2 |
| T5 | `visit_type = 'surgery'`, fee `-10`, date `2026-13-45`, complaint of 300 characters | A validation message for each; no row inserted |
| T6 | POST without an `action` key (PHP 8.3) | No warning or notice; page loads the listing |
| T7 | `patient_id[]=1` (array injection) | "Invalid patient."; no PHP warning |
| T8 | Summary with scheduled, cancelled, no_show and completed rows | Count and fee sum cover `scheduled` only |
| T9 | Doctor login | List and summary show only that doctor's appointments |
| T10 | Receptionist clicks "Follow-ups only" | Only `follow_up` rows; summary totals unchanged |
| T11 | `?status=' OR 1=1 --` | Filter ignored; normal listing |
| T12 | `php -l public/appointments.php` on the PHP 5.6 and 8.3 containers | No syntax errors |
