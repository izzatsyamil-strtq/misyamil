<?php

declare(strict_types=1);

/**
 * MedCare CRM - AppointmentManager (PHP 8.3 / PDO), used by the API gateway.
 *
 * Same rules as public/appointments.php (MED-102), moved into a service so the API can
 * reuse them. public/appointments.php is intentionally left unchanged (the frontend is
 * kept as-is). Switching the page to this class is a separate, structural change.
 *
 *  - Every query is scoped by tenant_id, including the patients/users JOINs (CLAUDE.md rule 1).
 *  - Doctors see only their own appointments; admin/receptionist see the whole clinic.
 *  - Scheduling checks that the patient and the (active) doctor belong to the tenant, with
 *    the same message for "missing" and "other clinic" (no enumeration).
 *  - clinical_notes and chief_complaint are never selected (data minimisation, CLAUDE.md rule 2).
 */

require_once __DIR__ . '/../config/db.php';

class AppointmentManager
{
    public const VISIT_TYPES = ['consultation', 'follow_up', 'lab_review', 'vaccination'];
    public const STATUSES    = ['scheduled', 'completed', 'cancelled', 'no_show'];

    /** appointments.chief_complaint is VARCHAR(255) (characters, utf8mb4). */
    private const COMPLAINT_MAX_CHARS = 255;

    /**
     * @throws InvalidArgumentException when no valid tenant/user is supplied (fail closed).
     */
    public function __construct(
        private readonly int $tenantId,
        private readonly int $userId,
        private readonly string $userRole,
    ) {
        if ($this->tenantId <= 0 || $this->userId <= 0) {
            throw new InvalidArgumentException('A valid tenant and user are required.');
        }
    }

    /**
     * List appointments, newest first. Unknown filter values are ignored (as on the page).
     *
     * @return list<array<string, mixed>>
     * @throws PDOException|RuntimeException
     */
    public function listAppointments(string $status = '', string $visitType = ''): array
    {
        [$scopeSql, $params] = $this->scope();

        $sql = 'SELECT a.id, a.patient_id, a.doctor_id, a.appointment_date, a.visit_type, a.status, '
             . 'a.consultation_fee, '
             . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
             . 'FROM appointments a '
             . 'JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id '
             . 'JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id'
             . $scopeSql;

        if (in_array($status, self::STATUSES, true)) {
            $sql     .= ' AND a.status = ?';
            $params[] = $status;
        }
        if (in_array($visitType, self::VISIT_TYPES, true)) {
            $sql     .= ' AND a.visit_type = ?';
            $params[] = $visitType;
        }

        $sql .= ' ORDER BY a.appointment_date DESC';

        return db_fetch_rows($sql, $params);
    }

    /**
     * Scheduled-appointment count and projected fees (the page's summary bar).
     *
     * @return array{scheduled_count: int, projected_fees: string}
     * @throws PDOException|RuntimeException
     */
    public function summary(): array
    {
        [$scopeSql, $params] = $this->scope();

        $sql = 'SELECT COUNT(*) AS scheduled_count, COALESCE(SUM(a.consultation_fee), 0) AS projected_fees '
             . 'FROM appointments a' . $scopeSql . " AND a.status = 'scheduled'";

        $row = db_fetch_one($sql, $params);

        return [
            'scheduled_count' => (int) ($row['scheduled_count'] ?? 0),
            // Kept as an exact decimal string (SUM of DECIMAL), formatted to 2 places.
            'projected_fees'  => number_format((float) ($row['projected_fees'] ?? 0), 2, '.', ''),
        ];
    }

    /**
     * Schedule an appointment.
     *
     * @param array<string, string> $input patient_id, doctor_id, appointment_date, visit_type,
     *                                     chief_complaint, consultation_fee
     * @return array{id: int}|array{errors: list<string>}|array{error: string}
     * @throws PDOException|RuntimeException
     */
    public function schedule(array $input): array
    {
        $intOpts   = ['options' => ['min_range' => 1]];
        $patientId = filter_var($input['patient_id'] ?? '', FILTER_VALIDATE_INT, $intOpts);
        $doctorId  = filter_var($input['doctor_id'] ?? '', FILTER_VALIDATE_INT, $intOpts);
        $apptDate  = self::parseDateTime($input['appointment_date'] ?? '');
        $visitType = $input['visit_type'] ?? '';
        $complaint = $input['chief_complaint'] ?? '';
        $fee       = self::parseFee($input['consultation_fee'] ?? '');

        $errors = [];
        if ($patientId === false) {
            $errors[] = 'Invalid patient.';
        }
        if ($doctorId === false) {
            $errors[] = 'Invalid doctor.';
        }
        if ($apptDate === null) {
            $errors[] = 'Invalid appointment date.';
        }
        if (!in_array($visitType, self::VISIT_TYPES, true)) {
            $errors[] = 'Invalid visit type.';
        }
        if (preg_match('/^.{0,' . self::COMPLAINT_MAX_CHARS . '}$/su', $complaint) !== 1) {
            $errors[] = 'Chief complaint must be valid text of ' . self::COMPLAINT_MAX_CHARS . ' characters or fewer.';
        }
        if ($fee === null) {
            $errors[] = 'Invalid consultation fee.';
        }

        if ($errors !== []) {
            return ['errors' => $errors];
        }

        $patientOk = db_fetch_one(
            'SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1',
            [$patientId, $this->tenantId]
        ) !== null;

        $doctorOk = db_fetch_one(
            "SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role = 'doctor' AND is_active = 1 LIMIT 1",
            [$doctorId, $this->tenantId]
        ) !== null;

        if (!$patientOk || !$doctorOk) {
            return ['error' => 'Selected patient or doctor is not available for this clinic.'];
        }

        // Single-table write: no transaction needed (CLAUDE.md rule 3 covers multi-table writes).
        db_execute(
            'INSERT INTO appointments '
            . '(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) '
            . "VALUES (?, ?, ?, ?, ?, 'scheduled', ?, ?)",
            [$this->tenantId, $patientId, $doctorId, $apptDate, $visitType, $complaint === '' ? null : $complaint, $fee]
        );

        return ['id' => db_last_insert_id()];
    }

    /**
     * Base WHERE clause shared by list and summary.
     *
     * @return array{0: string, 1: list<int>}
     */
    private function scope(): array
    {
        $sql    = ' WHERE a.tenant_id = ?';
        $params = [$this->tenantId];

        if ($this->userRole === 'doctor') {
            $sql     .= ' AND a.doctor_id = ?';
            $params[] = $this->userId;
        }

        return [$sql, $params];
    }

    /**
     * 'Y-m-d H:i:s' from HTML datetime-local or MySQL format, or null. '!' zeroes the seconds.
     */
    private static function parseDateTime(string $value): ?string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($dt !== false && $dt->format($format) === $value) {
                return $dt->format('Y-m-d H:i:s');
            }
        }

        return null;
    }

    /**
     * Exact DECIMAL(10,2) string ("12" -> "12.00"), or null. Rejects "1e3" and > 2 decimals.
     */
    private static function parseFee(string $value): ?string
    {
        if (preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $value, $m) !== 1) {
            return null;
        }

        return sprintf('%d.%s', (int) $m[1], str_pad($m[2] ?? '', 2, '0'));
    }
}
