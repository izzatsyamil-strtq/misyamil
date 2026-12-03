# MedCare CRM — Claude Project Instructions

## Project Context
- Legacy source: `legacy-project/training/` (MedCare CRM `v5.7.2-legacy`, PHP 5.6, MySQL 5.7 / MariaDB 12).
- Migration target: `migrated/` running **PHP 8.3** with `declare(strict_types=1);` and **PDO**.
- Database: Each trainee uses `traineeXX` with `medcare_legacy_XX` (legacy) and `medcare_php8_XX` (target). Never use `root`.

## Non-Negotiable Security & Compliance Rules
1. **Multi-Tenant Isolation**: Every SQL query on `patients`, `appointments`, `invoices`, `payments`, and `audit_logs` MUST scope strictly to `tenant_id` with proper parentheses around `OR` conditions.
2. **PCI DSS & PII Protection**: Never include raw card numbers, `national_id`, or unredacted PII in prompts, logs, or test outputs. Fix any logger calls that dump raw payloads.
3. **Database Access**: Use PDO prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`) and transactions (`beginTransaction` / `commit` / `rollBack`) for multi-table writes.
4. **Password Hashing**: Create hashes only through `auth_hash_password()` in `includes/auth.php` (Argon2id via `PASSWORD_ARGON2ID`, bcrypt cost 12 fallback) and check them with `password_verify()`. Never use `md5()`/`sha1()` to create a password hash. Legacy MD5 rows are checked read-only and upgraded on the next successful login; never bulk-rewrite stored hashes. `users.password_hash` must stay `VARCHAR(255)`.

## Engineering & Review Discipline
- Cite exact `file:line` references for all findings.
- Separate **Confirmed Findings** from **Hypotheses** and **Missing Requirements**.
- Keep PHP 8.3 compatibility fixes separate from structural refactoring commits.
- Never claim tests or static analysis passed unless you ran them and observed the output.