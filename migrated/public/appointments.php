<?php

declare(strict_types=1);

/**
 * MedCare CRM - Appointments Page (migrated to PHP 8.3).
 * MED-102: Follow-up quick filter, scheduled-fee summary bar, cross-tenant validation on scheduling.
 *
 * PHP 8.3 migration (the earlier version was written to run on both PHP 5.6 and 8.3):
 *  - declare(strict_types=1), typed helper functions, __DIR__ includes.
 *  - The page-local PDO connection (appt_pdo()) is replaced by the shared connection in
 *    config/db.php (MED-102 open question 3). That connection uses charset utf8mb4 instead
 *    of the 3-byte utf8, which matches the utf8mb4 tables. It also has the same
 *    EMULATE_PREPARES=false settings and proper DB_PORT handling.
 *  - appt_input() -> request_string(); htmlspecialchars() -> e() (includes/helpers.php).
 *  - DB errors are logged via db_log_error() (SQLSTATE + driver code + SQL template only,
 *    never bound values/PII). Connection failures (RuntimeException from db_connect(),
 *    which a PDOException-only catch missed) are handled too.
 *  - Fails closed when the session has no valid tenant.
 *
 * Bug fixes found during the migration:
 *  - appt_parse_datetime(): DateTime::createFromFormat() without '!' fills missing
 *    fields from the current time, so "2026-12-02T09:30" was stored with the current
 *    *seconds* (e.g. 09:30:47). Now it is reset to 09:30:00.
 *  - Consultation fee: is_numeric() accepted "1e3" (stored as 1000.00) and more than
 *    2 decimals (silently rounded). Now it must be a plain amount with at most 2 decimals.
 *  - Chief complaint length is counted in UTF-8 characters without relying on
 *    ext-mbstring (not required by composer.json). Invalid UTF-8 is rejected.
 */

require_once __DIR__ . '/../includes/auth.php';    // also loads config/db.php + config/config.php
require_once __DIR__ . '/../includes/helpers.php'; // e(), request_string()

require_login();

const APPT_VISIT_TYPES = ['consultation', 'follow_up', 'lab_review', 'vaccination'];
const APPT_STATUSES    = ['scheduled', 'completed', 'cancelled', 'no_show'];

/** appointments.chief_complaint is VARCHAR(255) (characters, utf8mb4). */
const APPT_COMPLAINT_MAX_CHARS = 255;

/**
 * Parse an appointment date (HTML datetime-local or MySQL format).
 * Returns 'Y-m-d H:i:s', or null if the value is not a real date/time in one of those formats.
 */
function appt_parse_datetime(string $value): ?string
{
    foreach (['Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) {
        // '!' resets fields not in the format (e.g. seconds) to 0 instead of "now".
        $dt = DateTimeImmutable::createFromFormat('!' . $format, $value);
        if ($dt !== false && $dt->format($format) === $value) {
            return $dt->format('Y-m-d H:i:s');
        }
    }

    return null;
}

/**
 * Validate a consultation fee for DECIMAL(10,2). Returns the exact string to bind, or null.
 */
function appt_parse_fee(string $value): ?string
{
    if (preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $value, $m) !== 1) {
        return null;
    }

    return sprintf('%d.%s', (int) $m[1], str_pad($m[2] ?? '', 2, '0'));
}

/**
 * True when $value is valid UTF-8 of at most $max characters.
 */
function appt_text_fits(string $value, int $max): bool
{
    return preg_match('/^.{0,' . $max . '}$/su', $value) === 1;
}

/**
 * Build a filter link preserving the other active filter.
 */
function appt_filter_url(string $status, string $visitType): string
{
    $query = array_filter(
        ['status' => $status, 'visit_type' => $visitType],
        static fn (string $v): bool => $v !== ''
    );

    return 'appointments.php' . ($query === [] ? '' : '?' . http_build_query($query));
}

$tenantId = current_tenant_id();
$userId   = current_user_id();
$userRole = current_user_role();
$notice   = '';

// Fail closed: a session with no valid tenant/user must never reach appointment data.
if ($tenantId <= 0 || $userId <= 0) {
    http_response_code(403);
    exit('Access denied: no clinic tenant is associated with this session.');
}

// ---------------------------------------------------------------------------
// POST: schedule appointment
// ---------------------------------------------------------------------------
if (request_string($_SERVER, 'REQUEST_METHOD') === 'POST'
    && request_string($_POST, 'action') === 'schedule'
) {
    $intOpts   = ['options' => ['min_range' => 1]];
    $patientId = filter_var(request_string($_POST, 'patient_id'), FILTER_VALIDATE_INT, $intOpts);
    $doctorId  = filter_var(request_string($_POST, 'doctor_id'), FILTER_VALIDATE_INT, $intOpts);
    $apptDate  = appt_parse_datetime(request_string($_POST, 'appointment_date'));
    $visitType = request_string($_POST, 'visit_type');
    $complaint = request_string($_POST, 'chief_complaint');
    $fee       = appt_parse_fee(request_string($_POST, 'consultation_fee'));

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
    if (!in_array($visitType, APPT_VISIT_TYPES, true)) {
        $errors[] = 'Invalid visit type.';
    }
    if (!appt_text_fits($complaint, APPT_COMPLAINT_MAX_CHARS)) {
        $errors[] = 'Chief complaint must be valid text of ' . APPT_COMPLAINT_MAX_CHARS . ' characters or fewer.';
    }
    if ($fee === null) {
        $errors[] = 'Invalid consultation fee.';
    }

    if ($errors !== []) {
        $notice = implode(' ', $errors);
    } else {
        $sql = '';
        try {
            // MED-102: patient must belong to the logged-in tenant.
            $sql = 'SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1';
            $patientOk = db_fetch_one($sql, [$patientId, $tenantId]) !== null;

            // MED-102: doctor must belong to the logged-in tenant, be active and have role 'doctor'.
            $sql = "SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role = 'doctor' AND is_active = 1 LIMIT 1";
            $doctorOk = db_fetch_one($sql, [$doctorId, $tenantId]) !== null;

            if (!$patientOk || !$doctorOk) {
                // Same message whether the record is missing or belongs to another clinic (no enumeration).
                $notice = 'Selected patient or doctor is not available for this clinic.';
            } else {
                // Single-table write: no transaction needed (CLAUDE.md rule 3 covers multi-table writes).
                $sql = 'INSERT INTO appointments '
                     . '(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) '
                     . "VALUES (?, ?, ?, ?, ?, 'scheduled', ?, ?)";
                db_execute($sql, [
                    $tenantId,
                    $patientId,
                    $doctorId,
                    $apptDate,
                    $visitType,
                    $complaint === '' ? null : $complaint,
                    $fee,
                ]);
                $notice = 'Appointment scheduled.';
            }
        } catch (PDOException $e) {
            db_log_error('appointments.php schedule', $e, $sql);
            $notice = 'Could not schedule appointment.';
        } catch (RuntimeException $e) {
            // Connection failure from db_connect(); already logged there.
            $notice = 'Could not schedule appointment.';
        }
    }
}

// ---------------------------------------------------------------------------
// GET: filters (allow-listed)
// ---------------------------------------------------------------------------
$filterStatus = request_string($_GET, 'status');
if (!in_array($filterStatus, APPT_STATUSES, true)) {
    $filterStatus = '';
}
$filterVisitType = request_string($_GET, 'visit_type');
if (!in_array($filterVisitType, APPT_VISIT_TYPES, true)) {
    $filterVisitType = '';
}

// Doctors see only their own appointments; admin/receptionist see the whole clinic.
$doctorScope = $userRole === 'doctor';

$appointments = [];
$summary      = ['scheduled_count' => 0, 'projected_fees' => 0.0];

// Base scope shared by list and summary.
$scopeSql    = ' WHERE a.tenant_id = ?';
$scopeParams = [$tenantId];
if ($doctorScope) {
    $scopeSql     .= ' AND a.doctor_id = ?';
    $scopeParams[] = $userId;
}

$sql = '';
try {
    // Summary bar: scheduled appointments only (cancelled / no_show / completed excluded).
    // Independent of the quick filters so it always shows the clinic (or doctor) totals.
    $sql = 'SELECT COUNT(*) AS scheduled_count, COALESCE(SUM(a.consultation_fee), 0) AS projected_fees '
         . 'FROM appointments a' . $scopeSql . " AND a.status = 'scheduled'";
    $row = db_fetch_one($sql, $scopeParams);
    if ($row !== null) {
        $summary['scheduled_count'] = (int) $row['scheduled_count'];
        // SUM() of a DECIMAL comes back from PDO as a string.
        $summary['projected_fees']  = (float) $row['projected_fees'];
    }

    // Listing. Joins are also tenant-scoped so any legacy cross-tenant rows cannot leak
    // another clinic's patient/doctor details. Explicit columns: clinical_notes not fetched.
    $sql = 'SELECT a.id, a.appointment_date, a.visit_type, a.status, a.consultation_fee, '
         . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
         . 'FROM appointments a '
         . 'JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id '
         . 'JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id'
         . $scopeSql;
    $params = $scopeParams;

    if ($filterStatus !== '') {
        $sql     .= ' AND a.status = ?';
        $params[] = $filterStatus;
    }
    if ($filterVisitType !== '') {
        $sql     .= ' AND a.visit_type = ?';
        $params[] = $filterVisitType;
    }
    $sql .= ' ORDER BY a.appointment_date DESC';

    $appointments = db_fetch_rows($sql, $params);
} catch (PDOException $e) {
    db_log_error('appointments.php list', $e, $sql);
    $notice = ($notice !== '' ? $notice . ' ' : '') . 'Could not load appointments.';
} catch (RuntimeException $e) {
    http_response_code(503);
    $notice = ($notice !== '' ? $notice . ' ' : '') . 'Could not load appointments.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Appointments - <?= e(APP_NAME) ?></title>
</head>
<body>
    <h1>Appointments (Clinic Tenant #<?= $tenantId ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="billing.php">Billing</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice !== ''): ?>
        <p><strong><?= e($notice) ?></strong></p>
    <?php endif; ?>

    <div class="summary-bar" style="border:1px solid #999; padding:8px; margin-bottom:12px;">
        <strong><?= $doctorScope ? 'My scheduled appointments' : 'Scheduled appointments' ?>:</strong>
        <?= $summary['scheduled_count'] ?>
        &nbsp;|&nbsp;
        <strong>Projected consultation fees:</strong>
        $<?= number_format($summary['projected_fees'], 2) ?>
        &nbsp;|&nbsp;
        <?php if ($filterVisitType === 'follow_up'): ?>
            <strong>Follow-ups only</strong>
            (<a href="<?= e(appt_filter_url($filterStatus, '')) ?>">show all types</a>)
        <?php else: ?>
            <a href="<?= e(appt_filter_url($filterStatus, 'follow_up')) ?>">Follow-ups only</a>
        <?php endif; ?>
    </div>

    <table border="1" cellpadding="6">
        <tr>
            <th>Date</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Doctor</th>
            <th>Type</th>
            <th>Fee</th>
            <th>Status</th>
        </tr>
        <?php foreach ($appointments as $a): ?>
        <tr>
            <td><?= e($a['appointment_date']) ?></td>
            <td><?= e($a['mrn']) ?></td>
            <td><?= e($a['first_name'] . ' ' . $a['last_name']) ?></td>
            <td><?= e($a['doctor_name']) ?></td>
            <td><?= e($a['visit_type']) ?></td>
            <td>$<?= number_format((float) $a['consultation_fee'], 2) ?></td>
            <td><?= e($a['status']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
