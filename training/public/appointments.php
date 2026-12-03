<?php
/**
 * MedCare CRM - Appointments Page
 * MED-102: Follow-up quick filter, scheduled-fee summary bar, cross-tenant validation on scheduling.
 *
 * Compatible with PHP 5.6 and PHP 8.3:
 *  - Uses PDO prepared statements (no mysql_* calls, no string-built SQL).
 *  - Does not call sanitize_input() (relies on get_magic_quotes_gpc(), removed in PHP 8.0).
 *  - No PHP 7+ only syntax (??, scalar type hints, return types).
 */

require_once dirname(__FILE__) . '/../includes/auth.php'; // also loads config/config.php

require_login();
$tenant_id = current_tenant_id();
$user_id   = current_user_id();
$user_role = current_user_role();
$notice    = '';

$allowed_visit_types = array('consultation', 'follow_up', 'lab_review', 'vaccination');
$allowed_statuses    = array('scheduled', 'completed', 'cancelled', 'no_show');

/**
 * Shared PDO connection for this page (ERRMODE_EXCEPTION, native prepares).
 */
function appt_pdo() {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST
             . ((defined('DB_PORT') && DB_PORT !== '' && DB_PORT !== false) ? ';port=' . DB_PORT : '')
             . ';dbname=' . DB_NAME . ';charset=utf8';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, array(
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ));
    }
    return $pdo;
}

/**
 * Read a scalar string from an input array; arrays / missing keys become ''.
 */
function appt_input($source, $key) {
    return (isset($source[$key]) && is_string($source[$key])) ? trim($source[$key]) : '';
}

/**
 * Parse an appointment date (HTML datetime-local or MySQL format). Returns 'Y-m-d H:i:s' or false.
 */
function appt_parse_datetime($value) {
    $formats = array('Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s');
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        if ($dt !== false && $dt->format($format) === $value) {
            return $dt->format('Y-m-d H:i:s');
        }
    }
    return false;
}

// ---------------------------------------------------------------------------
// POST: schedule appointment
// ---------------------------------------------------------------------------
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST'
    && appt_input($_POST, 'action') === 'schedule') {

    $int_opts   = array('options' => array('min_range' => 1));
    $patient_id = filter_var(appt_input($_POST, 'patient_id'), FILTER_VALIDATE_INT, $int_opts);
    $doctor_id  = filter_var(appt_input($_POST, 'doctor_id'), FILTER_VALIDATE_INT, $int_opts);
    $appt_date  = appt_parse_datetime(appt_input($_POST, 'appointment_date'));
    $visit_type = appt_input($_POST, 'visit_type');
    $complaint  = appt_input($_POST, 'chief_complaint');
    $fee_raw    = appt_input($_POST, 'consultation_fee');

    $complaint_len = function_exists('mb_strlen') ? mb_strlen($complaint, 'UTF-8') : strlen($complaint);

    $errors = array();
    if ($patient_id === false) {
        $errors[] = 'Invalid patient.';
    }
    if ($doctor_id === false) {
        $errors[] = 'Invalid doctor.';
    }
    if ($appt_date === false) {
        $errors[] = 'Invalid appointment date.';
    }
    if (!in_array($visit_type, $allowed_visit_types, true)) {
        $errors[] = 'Invalid visit type.';
    }
    if ($complaint_len > 255) {
        $errors[] = 'Chief complaint must be 255 characters or fewer.';
    }
    if (!is_numeric($fee_raw) || (float)$fee_raw < 0 || (float)$fee_raw > 99999999.99) {
        $errors[] = 'Invalid consultation fee.';
    }

    if (!empty($errors)) {
        $notice = implode(' ', $errors);
    } else {
        try {
            $pdo = appt_pdo();

            // MED-102: patient must belong to the logged-in tenant.
            $stmt = $pdo->prepare('SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1');
            $stmt->execute(array($patient_id, $tenant_id));
            $patient_ok = ($stmt->fetchColumn() !== false);

            // MED-102: doctor must belong to the logged-in tenant, be active and have role 'doctor'.
            $stmt = $pdo->prepare(
                "SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role = 'doctor' AND is_active = 1 LIMIT 1"
            );
            $stmt->execute(array($doctor_id, $tenant_id));
            $doctor_ok = ($stmt->fetchColumn() !== false);

            if (!$patient_ok || !$doctor_ok) {
                // Same message whether the record is missing or belongs to another clinic (no enumeration).
                $notice = 'Selected patient or doctor is not available for this clinic.';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO appointments '
                  . '(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) '
                  . "VALUES (?, ?, ?, ?, ?, 'scheduled', ?, ?)"
                );
                $stmt->execute(array(
                    $tenant_id,
                    $patient_id,
                    $doctor_id,
                    $appt_date,
                    $visit_type,
                    ($complaint === '' ? null : $complaint),
                    number_format((float)$fee_raw, 2, '.', ''),
                ));
                $notice = 'Appointment scheduled.';
            }
        } catch (PDOException $e) {
            // Log error code only - no SQL parameters / PII.
            error_log('[DB ERROR] appointments.php schedule failed: SQLSTATE ' . $e->getCode());
            $notice = 'Could not schedule appointment.';
        }
    }
}

// ---------------------------------------------------------------------------
// GET: filters (allow-listed)
// ---------------------------------------------------------------------------
$filter_status = appt_input($_GET, 'status');
if (!in_array($filter_status, $allowed_statuses, true)) {
    $filter_status = '';
}
$filter_visit_type = appt_input($_GET, 'visit_type');
if (!in_array($filter_visit_type, $allowed_visit_types, true)) {
    $filter_visit_type = '';
}

// Doctors see only their own appointments; admin/receptionist see the whole clinic.
$doctor_scope = ($user_role === 'doctor');

$appointments = array();
$summary      = array('scheduled_count' => 0, 'projected_fees' => 0.0);

try {
    $pdo = appt_pdo();

    // Base scope shared by list and summary.
    $scope_sql    = ' WHERE a.tenant_id = ?';
    $scope_params = array($tenant_id);
    if ($doctor_scope) {
        $scope_sql     .= ' AND a.doctor_id = ?';
        $scope_params[] = $user_id;
    }

    // Summary bar: scheduled appointments only (cancelled / no_show / completed excluded).
    // Independent of the quick filters so it always shows the clinic (or doctor) totals.
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS scheduled_count, COALESCE(SUM(a.consultation_fee), 0) AS projected_fees '
      . 'FROM appointments a' . $scope_sql . " AND a.status = 'scheduled'"
    );
    $stmt->execute($scope_params);
    $row = $stmt->fetch();
    if ($row) {
        $summary['scheduled_count'] = (int)$row['scheduled_count'];
        $summary['projected_fees']  = (float)$row['projected_fees'];
    }

    // Listing. Joins are also tenant-scoped so any legacy cross-tenant rows cannot leak
    // another clinic's patient/doctor details. Explicit columns: clinical_notes not fetched.
    $sql = 'SELECT a.id, a.appointment_date, a.visit_type, a.status, a.consultation_fee, '
         . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
         . 'FROM appointments a '
         . 'JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id '
         . 'JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id'
         . $scope_sql;
    $params = $scope_params;

    if ($filter_status !== '') {
        $sql     .= ' AND a.status = ?';
        $params[] = $filter_status;
    }
    if ($filter_visit_type !== '') {
        $sql     .= ' AND a.visit_type = ?';
        $params[] = $filter_visit_type;
    }
    $sql .= ' ORDER BY a.appointment_date DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $appointments = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('[DB ERROR] appointments.php list failed: SQLSTATE ' . $e->getCode());
    $notice = ($notice !== '' ? $notice . ' ' : '') . 'Could not load appointments.';
}

/**
 * Build a filter link preserving the other active filter.
 */
function appt_filter_url($status, $visit_type) {
    $q = array();
    if ($status !== '') {
        $q['status'] = $status;
    }
    if ($visit_type !== '') {
        $q['visit_type'] = $visit_type;
    }
    return 'appointments.php' . (empty($q) ? '' : '?' . http_build_query($q));
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Appointments - <?php echo htmlspecialchars(APP_NAME); ?></title>
</head>
<body>
    <h1>Appointments (Clinic Tenant #<?php echo (int)$tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="billing.php">Billing</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice !== ''): ?>
        <p><strong><?php echo htmlspecialchars($notice); ?></strong></p>
    <?php endif; ?>

    <div class="summary-bar" style="border:1px solid #999; padding:8px; margin-bottom:12px;">
        <strong><?php echo $doctor_scope ? 'My scheduled appointments' : 'Scheduled appointments'; ?>:</strong>
        <?php echo (int)$summary['scheduled_count']; ?>
        &nbsp;|&nbsp;
        <strong>Projected consultation fees:</strong>
        $<?php echo number_format($summary['projected_fees'], 2); ?>
        &nbsp;|&nbsp;
        <?php if ($filter_visit_type === 'follow_up'): ?>
            <strong>Follow-ups only</strong>
            (<a href="<?php echo htmlspecialchars(appt_filter_url($filter_status, '')); ?>">show all types</a>)
        <?php else: ?>
            <a href="<?php echo htmlspecialchars(appt_filter_url($filter_status, 'follow_up')); ?>">Follow-ups only</a>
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
            <td><?php echo htmlspecialchars($a['appointment_date']); ?></td>
            <td><?php echo htmlspecialchars($a['mrn']); ?></td>
            <td><?php echo htmlspecialchars($a['first_name'] . ' ' . $a['last_name']); ?></td>
            <td><?php echo htmlspecialchars($a['doctor_name']); ?></td>
            <td><?php echo htmlspecialchars($a['visit_type']); ?></td>
            <td>$<?php echo number_format((float)$a['consultation_fee'], 2); ?></td>
            <td><?php echo htmlspecialchars($a['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
