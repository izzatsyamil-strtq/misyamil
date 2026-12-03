# MED-101 Fix Output: Patient Search Tenant Leak & "Pending" Status Filter

- **Ticket**: [MED-101](MED-101_bug_patient_search_tenant_leak.md)
- **Status**: Fix applied, **not executed or verified**. Manual verification is left to the reviewer (steps below).
- **Files changed**: `classes/PatientManager.php` (only `searchPatients()`)
- **Files reviewed, not changed**: `public/patients.php`, `config/db.php`, `logs/app.log`, `docs/architecture.md`
- **Scope**: Bug fix only. No new features, no refactor, no PHP 8 migration work.

---

## 1. Request Trace (entry point → business logic → DB)

```
GET public/patients.php?q=Chua&status=pending
  │  $tenant_id = current_tenant_id()            → 1 (from $_SESSION)
  │  $keyword   = $_GET['q']                     → 'Chua'
  │  $status    = $_GET['status']                → 'pending'
  ▼
PatientManager::searchPatients($keyword, $status)   (classes/PatientManager.php)
  │  builds SQL by string concatenation
  ▼
db_query($sql) → mysql_query()                      (config/db.php)
```

`public/patients.php` only forwards the raw values. Both defects are in the SQL that `searchPatients()` builds.

---

## 2. Root Cause

### Bug 1: Cross-tenant leak (SQL operator precedence)

Original code:

```php
$sql .= " AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua'";
```

Generated SQL:

```sql
WHERE tenant_id = 1 AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua'
```

In SQL, `AND` binds tighter than `OR`, so MySQL evaluates this as:

```sql
WHERE (tenant_id = 1 AND first_name LIKE '%Chua%')
   OR last_name LIKE '%Chua%'      -- no tenant check
   OR mrn = 'Chua'                 -- no tenant check
```

Any patient in **any** tenant whose `last_name` or `mrn` matches is returned. That is how `MRN-2001` Liam Chua (`tenant_id = 2`) appeared. It matches the evidence in `logs/app.log` line 4:

```
[WARN] Search query returned 2 rows for tenant_id=1 keyword="Chua" (expected 1; tenant_id=2 row leaked)
```

This breaks architecture rule #1 (*Multi-Tenant Isolation*) in `docs/architecture.md`.

### Bug 2: `status=pending` ignored (PHP loose comparison)

Original code:

```php
if ($status != '' && $status != 0) {
```

`$status != 0` compares a string with an integer:

| Expression | PHP 5.6 / 7.x | PHP 8.0+ |
|---|---|---|
| `'pending' == 0` | `TRUE` (`'pending'` is cast to int `0`) | `FALSE` (`0` is compared as the string `'0'`) |
| `'pending' != 0` | `FALSE` → **filter skipped** | `TRUE` → filter applied |

On production (PHP 5.6), every non-numeric status (`pending`, `active`, `inactive`) made the condition `FALSE`, so the `AND status = ...` clause was never added and all statuses came back. On PHP 8.3 the same code behaves differently, which is the regression the acceptance criteria warn about.

---

## 3. The Fix

```diff
         if ($keyword != '') {
             $safe = db_escape($keyword);
-            // INTENTIONAL BUG: Missing parentheses around OR conditions -> cross-tenant leak!
-            $sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
+            // MED-101 FIX: OR conditions grouped in parentheses so tenant_id scoping always applies.
+            $sql .= " AND (first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "')";
         }
 
-        // INTENTIONAL PHP 8.0 COMPARISON TRAP:
-        // ...
-        if ($status != '' && $status != 0) {
+        // MED-101 FIX: Legacy callers pass '' or '0' meaning "all statuses".
+        // Strict string comparison replaces the loose ($status != 0) check, which made
+        // 'pending' == 0 TRUE on PHP 5.6 (filter skipped) but FALSE on PHP 8.0+.
+        if ((string)$status !== '' && (string)$status !== '0') {
             $sql .= " AND status = '" . db_escape($status) . "'";
         }
```

The method docblock was also updated so it no longer describes the bug as present.

### Why these changes

1. **Parentheses** group the three keyword alternatives into one condition, so `tenant_id = N AND (...)` always holds. Existing escaping (`db_escape`), ordering and selected columns are unchanged.
2. **`(string)$status !== ...`** turns the check into a strict string-to-string comparison. It gives the same result on PHP 5.6 and 8.3 because no numeric type juggling happens.
   - The `(string)` cast covers `$status` being `null` (no `?status=` in the URL, since `$_GET['status']` is undefined) or a caller passing integer `0`. Both are treated as "all statuses", which matches legacy behaviour.

### Status condition: before vs after

| Input `$status` | Old on PHP 5.6 | Old on PHP 8.3 | **New (5.6 and 8.3)** |
|---|---|---|---|
| `null` (param missing) | all | all | **all** |
| `''` | all | all | **all** |
| `'0'` | all | all | **all** |
| `0` (int) | all | all | **all** |
| `'pending'` | all ❌ | `AND status='pending'` | **`AND status='pending'`** |
| `'active'` | all ❌ | `AND status='active'` | **`AND status='active'`** |
| `'inactive'` | all ❌ | `AND status='inactive'` | **`AND status='inactive'`** |

---

## 4. Expected SQL After the Fix

`tenant_id = 1`, `?q=Chua`:

```sql
SELECT ... FROM patients
WHERE tenant_id = 1 AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua')
ORDER BY last_name ASC, first_name ASC
```

`tenant_id = 1`, `?status=pending`:

```sql
SELECT ... FROM patients
WHERE tenant_id = 1 AND status = 'pending'
ORDER BY last_name ASC, first_name ASC
```

### Expected results against `database/seed.sql`

| Scenario (`tenant_id = 1`) | Expected rows |
|---|---|
| `?q=Chua` | `MRN-1001` Daniel Chua only (1 row) |
| `?status=pending` | `MRN-1003` Raymond Koh only (1 row) |
| `?status=` or `?status=0` | `MRN-1001`, `MRN-1002`, `MRN-1003`, `MRN-1004` (4 rows, all statuses) |
| `?q=MRN-2001` | 0 rows (belongs to tenant 2) |
| `?q=Chua&status=pending` | 0 rows |

---

## 5. Manual Verification Steps (not run, left to the reviewer)

1. Log in as `admin_sunrise` (`tenant_id = 1`) on the PHP 5.6 container.
2. Open `public/patients.php?q=Chua` and confirm 1 row (`MRN-1001`), with the Tenant column showing `1` only.
3. Open `public/patients.php?status=pending` and confirm 1 row (`MRN-1003`) and `Pending: 1`.
4. Open `public/patients.php?status=0` and `?status=` and confirm all 4 tenant-1 patients.
5. Open `public/patients.php?q=MRN-2001` and confirm 0 rows.
6. Optionally inspect `$manager->last_query` (or the MySQL general log) to confirm the parentheses are in the generated SQL.
7. Repeat the status-comparison checks on PHP 8.3. Note that the full page will not run there yet (see section 6).

---

## 6. Out of Scope / Follow-ups (deliberately not changed)

As instructed, no logic beyond the bug fix was added. These issues were seen and should be raised separately:

| Item | Location | Notes |
|---|---|---|
| **Regression tests not added** | — | The acceptance criteria and `docs/coding-standards.md` §6 ask for PHPUnit tests. None were written, per the "no new code beyond the fix" instruction. Suggested cases: (a) `tenant_id=1` + `q=Chua` returns only tenant-1 rows; (b) `q=MRN-2001` as tenant 1 returns 0 rows; (c) `status=pending` returns only `MRN-1003`; (d) `status=''` / `'0'` / `null` return all 4 tenant-1 rows; (e) the same assertions on PHP 5.6 and 8.3. |
| PHP 8 blockers | `PatientManager.php`, `config/db.php` | PHP 4 constructor, `each()`, dynamic `$this->last_query`, `mysql_*` extension. The page cannot run on PHP 8.3 until these are migrated, so "identical on 8.3" can only be checked for the comparison logic itself. |
| SQL built by concatenation | `searchPatients()` | Escaped with `mysql_real_escape_string`, but should move to PDO prepared statements (coding standards §2). |
| Undefined index warnings | `public/patients.php` lines 20, 30–31 | `$_GET['q']`, `$_GET['status']`, `$_POST['action']` without `isset()`. |
| PII in logs | `createPatient()`; `logs/app.log` line 3 | Full payload including `national_id` is logged, which breaks architecture rule #2. `logs/app.log` line 1 also logs card input. |

---

## 7. Review Checklist

- [x] Tenant scoping (`tenant_id = N`) applies to every keyword alternative.
- [x] `status=pending` adds the status filter on PHP 5.6 and PHP 8.3.
- [x] `status=''`, `'0'`, and a missing parameter still return all statuses.
- [x] Existing escaping, columns, and ordering are unchanged (unlike `patches/flawed_ai_patch_MED-101.diff`, which dropped escaping, removed tenant scoping, and renamed columns).
- [ ] Manual verification run by the reviewer.
- [ ] Regression tests (follow-up).
