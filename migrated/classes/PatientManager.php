<?php

declare(strict_types=1);

/**
 * MedCare CRM - PatientManager (migrated from PHP 5.6 to PHP 8.3 / PDO).
 *
 * Public contract is unchanged so callers in public/ keep working:
 *   new PatientManager(int $tenantId)
 *   searchPatients(?string $keyword = '', ?string $status = ''): list<array>
 *   getPatientById(int $patientId): ?array
 *   createPatient(array $data): array{id: int}|array{error: string}
 *
 * PHP 8 compatibility:
 *  - PHP 4-style constructor PatientManager() (no longer a constructor since PHP 8.0) -> __construct().
 *  - `var $tenant_id` -> typed, readonly, promoted property.
 *  - Undeclared dynamic property $this->last_query (deprecated PHP 8.2) -> declared ?string $lastQuery.
 *  - each() (removed PHP 8.0) -> foreach.
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed PHP 7.0) -> PDO wrappers from config/db.php.
 *
 * Bug fixes:
 *  - MED-101 BUG 1 (tenant leak): every query is scoped by a bound :tenant_id, the keyword
 *    OR-group is parenthesised, and all user input is bound as parameters (no string-built SQL).
 *  - MED-101 BUG 2 (loose comparison): status '' / '0' / null mean "all statuses" and are
 *    compared strictly, so behaviour no longer depends on PHP 5.6 vs 8.x `'pending' == 0`.
 *  - PII: the registration log entry no longer dumps the raw payload (national_id, address, ...).
 *  - Empty DOB is stored as NULL instead of '0000-00-00' (invalid under strict SQL modes).
 *    A malformed DOB is rejected with ['error' => 'Invalid date of birth'].
 *
 * Cache & queue (config/redis.php, config/rabbitmq.php; both fail open):
 *  - searchPatients() is cached per tenant in Redis (CACHE_TTL). The keyword is hashed in
 *    the key. DB errors are logged and return [] as before, but are never cached.
 *  - getPatientById() is NOT cached: SELECT * includes national_id (CLAUDE.md rule 2).
 *  - createPatient() invalidates the tenant's patient cache and publishes `patient.created`
 *    to RabbitMQ with identifiers only (patient_id, tenant_id).
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../config/rabbitmq.php';

class PatientManager
{
    /** Columns returned by searchPatients(); national_id/address deliberately excluded. */
    private const SEARCH_COLUMNS = 'id, tenant_id, mrn, first_name, last_name, dob, gender, phone, email, insurance_provider, status';

    /** Status values that legacy callers/bookmarks use to mean "all statuses". */
    private const ALL_STATUSES = ['', '0'];

    private const VALID_GENDERS = ['M', 'F', 'O'];
    private const DEFAULT_GENDER = 'O';

    /** Redis namespace invalidated together whenever this tenant's patients change. */
    private const CACHE_NAMESPACE = 'patients';

    /** SQL template (placeholders only, never bound values) of the last search, for debugging. */
    private ?string $lastQuery = null;

    /**
     * @throws InvalidArgumentException when no valid tenant is supplied (fail closed).
     */
    public function __construct(private readonly int $tenantId)
    {
        if ($this->tenantId <= 0) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }
    }

    public function getLastQuery(): ?string
    {
        return $this->lastQuery;
    }

    /**
     * Search the current tenant's patients by keyword (first name, last name, exact MRN)
     * and optional status. Results are ordered by last name, first name and carry `full_name`.
     *
     * Nullable params: public/patients.php passes raw $_GET values, which may be absent.
     *
     * @return list<array<string, mixed>>
     */
    public function searchPatients(?string $keyword = '', ?string $status = ''): array
    {
        $keyword ??= '';
        $status  ??= '';

        $sql    = 'SELECT ' . self::SEARCH_COLUMNS . ' FROM patients WHERE tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($keyword !== '') {
            // MED-101: OR conditions grouped so tenant_id scoping always applies.
            // Distinct placeholder names: native prepares (EMULATE_PREPARES=false) cannot reuse one.
            $sql .= ' AND (first_name LIKE :kw_first OR last_name LIKE :kw_last OR mrn = :kw_mrn)';
            $like = '%' . $this->escapeLike($keyword) . '%';
            $params['kw_first'] = $like;
            $params['kw_last']  = $like;
            $params['kw_mrn']   = $keyword;
        }

        // MED-101: strict check replaces the legacy loose `$status != 0`.
        if (!in_array($status, self::ALL_STATUSES, true)) {
            $sql .= ' AND status = :status';
            $params['status'] = $status;
        }

        $sql .= ' ORDER BY last_name ASC, first_name ASC';

        $this->lastQuery = $sql;

        // Legacy contract kept: on DB error log (SQL template only, no bound values) and
        // return []. The catch sits outside cache_remember() so an error is never cached.
        // RuntimeException from db_connect() still propagates to the page.
        try {
            $rows = cache_remember(
                $this->tenantId,
                self::CACHE_NAMESPACE,
                'search',
                [$keyword, in_array($status, self::ALL_STATUSES, true) ? '' : $status],
                static fn (): array => db_fetch_rows($sql, $params),
            );
        } catch (PDOException $e) {
            db_log_error('query', $e, $sql);
            $rows = [];
        }

        $formatted = [];
        foreach ($rows as $patient) {
            $patient['full_name'] = $patient['first_name'] . ' ' . $patient['last_name'];
            $formatted[] = $patient;
        }

        return $formatted;
    }

    /**
     * Fetch one patient belonging to the current tenant, or null if not found / other tenant.
     *
     * @return array<string, mixed>|null
     */
    public function getPatientById(int $patientId): ?array
    {
        $sql = 'SELECT * FROM patients WHERE id = :id AND tenant_id = :tenant_id LIMIT 1';

        return db_fetch_assoc(db_query($sql, [
            'id'        => $patientId,
            'tenant_id' => $this->tenantId,
        ]));
    }

    /**
     * Register a patient under the current tenant. Any tenant_id in $data is ignored.
     *
     * @param array<string, mixed> $data Typically $_POST.
     * @return array{id: int}|array{error: string}
     */
    public function createPatient(array $data): array
    {
        $email = $this->field($data, 'email');
        $phone = $this->field($data, 'phone');

        if ($email !== '' && !validate_email_legacy($email)) {
            return ['error' => 'Invalid email format'];
        }
        if ($phone !== '' && !validate_phone_legacy($phone)) {
            return ['error' => 'Invalid phone format'];
        }

        $dob    = $this->field($data, 'dob');
        $gender = $this->field($data, 'gender');

        // The connection's non-strict sql_mode (config/db.php) would silently store a
        // malformed date as '0000-00-00', so reject it here.
        if ($dob !== '' && !$this->isValidDate($dob)) {
            return ['error' => 'Invalid date of birth'];
        }

        $sql = 'INSERT INTO patients '
             . '(tenant_id, mrn, first_name, last_name, dob, gender, national_id, phone, email, address, insurance_provider, insurance_policy_no, status) '
             . 'VALUES (:tenant_id, :mrn, :first_name, :last_name, :dob, :gender, :national_id, :phone, :email, :address, :insurance_provider, :insurance_policy_no, :status)';

        $result = db_query($sql, [
            'tenant_id'           => $this->tenantId,
            'mrn'                 => $this->field($data, 'mrn'),
            'first_name'          => $this->field($data, 'first_name'),
            'last_name'           => $this->field($data, 'last_name'),
            // Empty DOB -> NULL ('0000-00-00' is rejected under strict SQL modes).
            'dob'                 => $dob !== '' ? $dob : null,
            // Unknown/empty gender -> schema default instead of an invalid ENUM value.
            'gender'              => in_array($gender, self::VALID_GENDERS, true) ? $gender : self::DEFAULT_GENDER,
            'national_id'         => $this->field($data, 'national_id'),
            'phone'               => $phone,
            'email'               => $email,
            'address'             => $this->field($data, 'address'),
            'insurance_provider'  => $this->field($data, 'insurance_provider'),
            'insurance_policy_no' => $this->field($data, 'insurance_policy_no'),
            'status'              => 'active',
        ]);

        // false covers DB errors including duplicate MRN within the tenant (uq_tenant_mrn).
        if ($result === false) {
            return ['error' => 'Failed to create patient'];
        }

        $newId = db_last_insert_id();

        // After the write: drop this tenant's cached searches, then notify consumers.
        // Both fail open; a cache/broker outage never fails the registration.
        cache_invalidate($this->tenantId, self::CACHE_NAMESPACE);
        queue_publish('patient.created', $this->tenantId, ['patient_id' => $newId]);

        // CLAUDE.md rule 2: identifiers only, never the raw payload (national_id, address, contact details).
        log_crm_event('info', 'Patient created', [
            'patient_id' => $newId,
            'tenant_id'  => $this->tenantId,
        ]);

        return ['id' => $newId];
    }

    /**
     * Read a trimmed string field from request data. Missing keys and non-scalar values
     * (e.g. `field[]=` arrays) become '' instead of raising warnings/TypeErrors on PHP 8.
     *
     * @param array<string, mixed> $data
     */
    private function field(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) ? sanitize_input((string) $value) : '';
    }

    /**
     * True only for a real calendar date in Y-m-d form (rejects 1990-02-30, 31/12/1990, ...).
     */
    private function isValidDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Escape LIKE wildcards so the keyword is matched literally (MySQL/MariaDB default escape '\').
     */
    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
