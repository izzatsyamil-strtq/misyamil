# MedCare CRM - Legacy Architecture Notes

## Overview
MedCare CRM (`v5.7.2-legacy`) is a multi-tenant clinic management application originally built on **PHP 5.6** and **MySQL 5.7**.
Each clinic is isolated by a `tenant_id` stored in `$_SESSION['tenant_id']` at login.

## Entry Points (`public/`)
- `public/index.php` — Session login/logout and main menu.
- `public/patients.php` — Patient directory, search, and inline patient creation.
- `public/appointments.php` — Appointment listing and scheduling.
- `public/billing.php` — Invoice list, total preview, and payment recording.
- `public/reports.php` — Clinic revenue and doctor utilization report with CSV export.

## Core Layers
- `config/config.php` — Global constants (`TAX_RATE`, DB credentials, `APP_VERSION`).
- `config/db.php` — Procedural `mysql_*` wrapper using a global `$db_conn` resource.
- `includes/auth.php` — Session guard, `md5()` authentication, `current_tenant_id()`.
- `includes/helpers.php` — Input sanitization, regex validation (`ereg`/`eregi`), invoice math, `mcrypt` note encryption, file logging.
- `classes/PatientManager.php` — Patient search, lookup, and creation.
- `classes/BillingManager.php` — Invoice listing and payment recording.

## API Gateway (PHP 8.3 target)
A JSON API sits alongside the HTML pages, which are unchanged. Both use the same login, tenant scope and domain classes.

- `docker/apache/api-gateway.conf` rewrites `/api` and `/api/*` to `public/api.php` (front controller).
- `routes/routes.php` is the only route table. `classes/ApiRouter.php` matches routes, `includes/api.php` handles JSON I/O, CORS and the error envelope, and `controllers/` maps HTTP requests onto the managers.
- Auth: `POST /api/auth/login` uses `auth_api_login()` in `includes/auth.php`. It returns a JWT, also set as the HttpOnly cookie. Every other route except `GET /api` and `GET /api/health` is guarded by `require_api_login()`, which accepts `Authorization: Bearer <token>` or the cookie.
- Tenant scope always comes from the verified token or session (`current_tenant_id()`), never from request input.

| Method | Path | Source page | Backed by |
|---|---|---|---|
| POST | `/api/auth/login` *(public)* | `index.php` | `auth_api_login()` |
| POST | `/api/auth/logout` | `index.php` | `auth_logout()` |
| GET | `/api/auth/me` | `index.php` | session profile |
| GET | `/api/patients?q=&status=` | `patients.php` | `PatientManager::searchPatients()` |
| POST | `/api/patients` | `patients.php` | `PatientManager::createPatient()` |
| GET | `/api/patients/{id}` | — | `PatientManager::getPatientById()` (`national_id` masked) |
| GET | `/api/appointments?status=&visit_type=` | `appointments.php` | `AppointmentManager` (doctor-scoped for doctors) |
| POST | `/api/appointments` | `appointments.php` | `AppointmentManager::schedule()` |
| GET | `/api/appointments/summary` | `appointments.php` | `AppointmentManager::summary()` |
| GET | `/api/invoices?status=` | `billing.php` | `BillingManager::listInvoices()` |
| POST | `/api/invoices/preview-total` | `billing.php` | `calculate_invoice_total()` |
| POST | `/api/invoices/{id}/payments` | `billing.php` | `BillingManager::recordPayment()` (atomic) |
| GET | `/api/reports/revenue?from=&to=` | `reports.php` | `ReportManager::revenueReport()` |
| GET | `/api/reports/revenue/export?from=&to=` | `reports.php` | CSV export |
| GET | `/api/health` *(public)* | — | liveness, no DB |

Responses: `{"data": ..., "meta"?: ...}` or `{"error": {"code", "message", "details"?}}`. Request bodies must be `application/json`. The API never accepts card numbers.

`AppointmentManager` and `ReportManager` copy the inline logic of `appointments.php` and `reports.php`. Switching those pages over to the classes is a separate structural change.

## Critical Compliance & Security Boundaries
1. **Multi-Tenant Isolation**: Every query on `patients`, `appointments`, `invoices`, `payments`, and `audit_logs` MUST scope strictly to the authenticated `tenant_id`.
2. **PCI DSS & PII**: Patient `national_id`, DOB, clinical notes, and payment card details MUST NEVER be logged in plain text or pasted into external AI prompts, embeddings, or chat logs.
3. **Database Integrity**: Payment recording (`payments` insert + `invoices` update) must be atomic.

## Resilience (PHP 8.3 target)
- `config/CircuitBreaker.php` — per-dependency circuit breakers (`mysql`, `redis`, `rabbitmq`), CLOSED → OPEN → HALF_OPEN.
  State is shared across Apache workers via APCu (file-store fallback; per-process in CLI/tests) and holds counters and timestamps only — no tenant data or PII.
- `mysql`: `db_connect()` uses a bounded connect timeout (`DB_CONNECT_TIMEOUT`) and, while the circuit is open, throws `CircuitOpenException` (a `RuntimeException`) without contacting the server. Only connection-class errors count; deadlocks and constraint violations never trip it.
- `redis` / `rabbitmq`: while open, the cache falls through to MySQL and event publishing returns `false`, without paying the connect timeout. Payment atomicity (boundary 3) is unaffected: events are published only after commit.
