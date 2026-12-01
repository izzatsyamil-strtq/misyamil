# MedCare CRM — Golden Rules

Sources: `training/docs/architecture.md` (Critical Compliance & Security Boundaries) and `training/docs/coding-standards.md` (Target PHP 8.x Standards). If a rule here conflicts with those docs, the docs win. Flag the conflict; don't settle it on your own.

---

## 1. Multi-Tenant Data Isolation (Invariant)

**Invariant:** A request authenticated for tenant A must never read, write, count, export or log a row that belongs to tenant B.

Tenant-scoped tables: `patients`, `appointments`, `invoices`, `payments`, `audit_logs`.

### Rules
1. **Every query on a tenant-scoped table filters on `tenant_id`.** This covers `SELECT`, `UPDATE`, `DELETE`, `COUNT`/aggregates, sub-queries and report/CSV export queries. No exceptions for "admin" or "internal" helpers unless the requirement is written down.
2. **`tenant_id` comes only from the authenticated session.** In legacy code that is `$_SESSION['tenant_id']` via `current_tenant_id()` (`includes/auth.php`). Never take it from `$_GET`, `$_POST`, `$_REQUEST`, cookies, hidden form fields or the request body.
3. **Repository methods take an explicit `int $tenantId` argument.** They do not read the session themselves. The controller/entry point resolves the tenant once and passes it down.
4. **Wrap `OR` conditions in parentheses** so the tenant filter cannot be bypassed:
   ```sql
   -- WRONG: returns other tenants' rows that match email
   WHERE tenant_id = :tenant_id AND name LIKE :q OR email LIKE :q
   -- RIGHT
   WHERE tenant_id = :tenant_id AND (name LIKE :q OR email LIKE :q)
   ```
5. **Lookups by primary key are still tenant-scoped.** `WHERE id = :id AND tenant_id = :tenant_id`. An ID that exists for another tenant is "not found" and must never be returned.
6. **JOINs scope every tenant-scoped table**, e.g. `... JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id WHERE a.tenant_id = :tenant_id`.
7. **INSERTs always set `tenant_id`** from the session-derived value, and writes to `audit_logs` record the same tenant.
8. **Only parameterised PDO queries** (`?` or named placeholders, `ATTR_EMULATE_PREPARES => false`). Never interpolate `tenant_id` or any other value into SQL, even when it has been cast to `int`.
9. **Payment recording is atomic.** The `payments` insert and the `invoices` update run inside one `beginTransaction()` / `commit()` / `rollBack()` block, and both statements are tenant-scoped.

### Review checklist (run against every changed query)
- [ ] Is there a `tenant_id = :tenant_id` predicate on each tenant-scoped table?
- [ ] Is every `OR` inside parentheses?
- [ ] Does the tenant value come from the session, never from request input?
- [ ] Is a PHPUnit test asserting that tenant B's data is invisible to tenant A?

---

## 2. PCI DSS & PII Protection

**Protected data:** patient `national_id`, date of birth, clinical notes, payment card data (PAN, CVV, expiry), and `email` / `phone`.

### Rules
1. **Never log protected data in plain text.** This covers file logs, `error_log()`, `var_dump`/`print_r` output, exception messages, debug output and test output. Redact before logging, e.g. `national_id` → `******1234`, card → last 4 only, email/phone masked.
2. **Fix raw-payload logging when you find it.** Any logger call that dumps `$_POST`, `$_REQUEST`, full row arrays or request bodies is a finding. Fix it with an allow-list of safe fields, not a deny-list.
3. **Never paste real protected data into AI prompts, embeddings, chat logs, commit messages, PR descriptions or issue comments.** When quoting code or a DB row, replace values with obvious placeholders (`<NATIONAL_ID>`, `4111********1111`).
4. **Never store or log full card numbers or CVV.** If card data appears in the schema or code, report it as a compliance finding. Don't move it as-is into the migrated code.
5. **Test fixtures use synthetic data only.** No production or legacy-DB dumps in `tests/`, fixtures or seed files.
6. **Credentials and crypto:** replace `md5()` with `password_hash()` / `password_verify()`. Treat `mcrypt` note encryption as a finding that needs a supported replacement (e.g. `sodium_*` / `openssl_*`). Never commit secrets (`.env`, DB passwords) and never echo them in output.
7. **Error responses shown to users** must not reveal SQL, stack traces or protected fields.

---

## 3. Verification & Reporting Discipline

1. **Cite exact `file:line`** for every finding, e.g. `classes/PatientManager.php:42`. Base it on a file you have actually read in this session. If you have not opened the file, do not cite a line.
2. **Separate your conclusions into three labelled sections:**
   - **Confirmed Findings**: verified by reading the code and/or running it. Include the `file:line` and the evidence (the offending snippet or command output).
   - **Hypotheses**: plausible but not verified (e.g. "may leak cross-tenant rows if `$q` contains…"). Say what would confirm or rule it out.
   - **Missing Requirements / Open Questions**: behaviour the docs don't define (e.g. whether a super-admin role may read across tenants). Don't invent an answer.
3. **Never claim tests, linters or static analysis passed unless you ran them and saw the output.** Quote the command and the relevant result lines (pass/fail counts). If you could not run them (no DB, missing dependency, no permission), say "not run" and give the reason.
4. **Every bug fix and refactored service gets a PHPUnit test.** For tenant-isolation fixes the test must seed two tenants and assert no cross-tenant leakage.
5. **Keep changes small and separate:** PHP 8.3 compatibility fixes (`mysql_*` → PDO, `ereg` → `preg_match`, `md5` → `password_hash`) go in different commits from structural refactors.
