<?php

declare(strict_types=1);

/**
 * MedCare CRM - Patients Directory (migrated from PHP 5.6 to PHP 8.3).
 * Used in:
 *  - Module 2: Request tracing from entry point -> business logic -> DB
 *  - Module 3 & 4: Ticket MED-101 (cross-tenant leak + status=='0' comparison bug)
 *  - Module 7: Extract business logic from a large PHP page into a testable service
 *
 * PHP 8 compatibility pass only (the Module 7 service extraction is a separate change):
 *  - Undefined $_GET / $_POST / $_SERVER keys (Warning since PHP 8.0) are read through
 *    request_string() with defaults. Array-valued input such as `?q[]=x` becomes ''
 *    instead of a TypeError under strict_types.
 *  - All output goes through e(). Under strict_types htmlspecialchars() accepts only a
 *    string. With PDO (ATTR_STRINGIFY_FETCHES=false, native prepares) INT columns come
 *    back as int, and nullable columns (dob, phone, insurance_provider) as null.
 *    Passing null to htmlspecialchars() is also deprecated since PHP 8.1.
 *  - Loose `==` comparisons replaced with `===`.
 *  - Fails closed when the session has no valid tenant. PatientManager would otherwise
 *    throw an uncaught InvalidArgumentException.
 *  - Database failures are caught and shown as a generic message. db_connect() throws
 *    RuntimeException, which db_query() does not catch. No driver details reach the browser.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/PatientManager.php';

require_login();

// e() and request_string() live in includes/helpers.php (loaded via PatientManager).

/** Status options shown in the filter dropdown: value => label. */
const PATIENT_STATUS_OPTIONS = [
    'active'   => 'Active',
    'pending'  => 'Pending',
    'inactive' => 'Inactive',
];

$tenantId = current_tenant_id();

// Fail closed: a session with no valid tenant must never reach patient data.
if ($tenantId <= 0) {
    http_response_code(403);
    exit('Access denied: no clinic tenant is associated with this session.');
}

$manager  = new PatientManager($tenantId);
$message  = '';
$patients = [];

$keyword = request_string($_GET, 'q');
// '' and the legacy '0' both mean "all statuses" (handled strictly in PatientManager).
$status  = request_string($_GET, 'status');

try {
    // Handle inline patient creation (mixed controller + validation + view)
    if (request_string($_SERVER, 'REQUEST_METHOD') === 'POST'
        && request_string($_POST, 'action') === 'create_patient'
    ) {
        $res = $manager->createPatient($_POST);
        $message = isset($res['error'])
            ? 'Error: ' . $res['error']
            : 'Patient created with ID #' . $res['id'];
    }

    $patients = $manager->searchPatients($keyword, $status);
} catch (RuntimeException $e) {
    // db_connect() has already logged SQLSTATE/driver code (no credentials, no PII).
    http_response_code(503);
    $message = 'Error: Patient records are temporarily unavailable. Please try again later.';
}

// Inline stats calculation (should be extracted to a service in Module 7)
$activeCount  = 0;
$pendingCount = 0;
foreach ($patients as $p) {
    if ($p['status'] === 'active') {
        $activeCount++;
    } elseif ($p['status'] === 'pending') {
        $pendingCount++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Patients - <?= e(APP_NAME) ?></title>
</head>
<body>
    <h1>Patients Directory (Clinic Tenant #<?= $tenantId ?>)</h1>
    <p>
        <a href="index.php">Home</a> |
        <a href="appointments.php">Appointments</a> |
        <a href="billing.php">Billing</a> |
        <a href="reports.php">Reports</a>
    </p>

    <?php if ($message !== ''): ?>
        <p><strong><?= e($message) ?></strong></p>
    <?php endif; ?>

    <form method="get" action="patients.php">
        <input type="text" name="q" value="<?= e($keyword) ?>" placeholder="Search name or MRN">
        <select name="status">
            <option value="">All Statuses</option>
            <?php foreach (PATIENT_STATUS_OPTIONS as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $status === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit">Search</button>
    </form>

    <p>Showing <?= count($patients) ?> patients (Active: <?= $activeCount ?>, Pending: <?= $pendingCount ?>)</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>MRN</th>
            <th>Tenant</th>
            <th>Full Name</th>
            <th>DOB</th>
            <th>Phone</th>
            <th>Insurance</th>
            <th>Status</th>
        </tr>
        <?php foreach ($patients as $p): ?>
        <tr>
            <td><?= e($p['mrn']) ?></td>
            <td><?= (int) $p['tenant_id'] ?></td>
            <td><?= e($p['full_name']) ?></td>
            <td><?= e($p['dob']) ?></td>
            <td><?= e($p['phone']) ?></td>
            <td><?= e($p['insurance_provider']) ?></td>
            <td><?= e($p['status']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
