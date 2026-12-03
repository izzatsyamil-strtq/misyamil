<?php

declare(strict_types=1);

/**
 * MedCare CRM - Billing & Invoices Page (migrated from PHP 5.6 to PHP 8.3).
 * Used in Module 4 (Baseline), Module 8 (Database Access & Transactions - MED-103)
 *
 * PHP 8 compatibility:
 *  - Undefined $_POST / $_GET / $_SERVER keys (Warning since PHP 8.0) are read through
 *    request_string() (includes/helpers.php) with defaults.
 *  - number_format() gets an explicit (float). DECIMAL columns come back from PDO as
 *    strings, and strict_types rejects string -> float.
 *  - All text output goes through e(). Loose `==` / `!=` replaced with `===` / `!==`.
 *  - Fails closed without a valid tenant. Database failures show a generic message.
 *
 * Validation of amounts, the transaction and PCI-safe logging live in
 * BillingManager::recordPayment().
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/BillingManager.php';

require_login();

/**
 * Parse a non-negative decimal form field, or null if it is missing or not a plain number.
 */
function billing_decimal_field(string $key): ?float
{
    $value = request_string($_POST, $key);

    return preg_match('/^\d+(?:\.\d+)?$/D', $value) === 1 ? (float) $value : null;
}

$tenantId = current_tenant_id();

// Fail closed: a session with no valid tenant must never reach billing data.
if ($tenantId <= 0) {
    http_response_code(403);
    exit('Access denied: no clinic tenant is associated with this session.');
}

$billing  = new BillingManager($tenantId);
$notice   = '';
$invoices = [];

$isPost = request_string($_SERVER, 'REQUEST_METHOD') === 'POST';
$action = $isPost ? request_string($_POST, 'action') : '';

if ($action === 'record_payment') {
    $invoiceIdRaw = request_string($_POST, 'invoice_id');

    $res = $billing->recordPayment(
        ctype_digit($invoiceIdRaw) ? (int) $invoiceIdRaw : 0,
        request_string($_POST, 'amount'),
        request_string($_POST, 'payment_method'),
        current_user_id(),
        request_string($_POST, 'card_number')
    );

    $notice = isset($res['error'])
        ? 'Payment error: ' . $res['error']
        : 'Payment recorded (' . $res['reference_no'] . '). New status: ' . $res['status'];
}

if ($action === 'preview_total') {
    $discountPercent   = billing_decimal_field('discount_percent');
    $subtotal          = billing_decimal_field('subtotal');
    // Insurance coverage is optional; an empty field means 0.
    $insuranceCoverage = request_string($_POST, 'insurance_coverage') === ''
        ? 0.0
        : billing_decimal_field('insurance_coverage');

    if ($discountPercent === null || $subtotal === null || $insuranceCoverage === null || $discountPercent > 100) {
        $notice = 'Preview error: subtotal, discount (0-100) and insurance must be non-negative numbers';
    } else {
        // MED-103 item 4 (open with Finance): GST ordering in calculate_invoice_total() unchanged.
        $calc = calculate_invoice_total($discountPercent, $subtotal, $insuranceCoverage);
        $notice = 'Preview Total Due: $' . number_format($calc['total_due'], 2)
                . ' (Tax: $' . number_format($calc['tax_amount'], 2) . ')';
    }
}

// null / '' means "all statuses".
$status = request_string($_GET, 'status');

try {
    $invoices = $billing->listInvoices($status !== '' ? $status : null);
} catch (RuntimeException $e) {
    // db_connect() throws RuntimeException (not caught by db_query()); already logged there.
    http_response_code(503);
    $notice = 'Error: Billing records are temporarily unavailable. Please try again later.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Billing - <?= e(APP_NAME) ?></title>
</head>
<body>
    <h1>Billing &amp; Invoices (Clinic Tenant #<?= $tenantId ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="appointments.php">Appointments</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice !== ''): ?>
        <p><strong><?= e($notice) ?></strong></p>
    <?php endif; ?>

    <table border="1" cellpadding="6">
        <tr>
            <th>Invoice #</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Subtotal</th>
            <th>Discount %</th>
            <th>Insurance</th>
            <th>Tax</th>
            <th>Total Due</th>
            <th>Paid</th>
            <th>Status</th>
        </tr>
        <?php foreach ($invoices as $inv): ?>
        <tr>
            <td><?= e($inv['invoice_no']) ?></td>
            <td><?= e($inv['mrn']) ?></td>
            <td><?= e($inv['first_name'] . ' ' . $inv['last_name']) ?></td>
            <td>$<?= number_format((float) $inv['subtotal'], 2) ?></td>
            <td><?= number_format((float) $inv['discount_percent'], 2) ?>%</td>
            <td>$<?= number_format((float) $inv['insurance_coverage'], 2) ?></td>
            <td>$<?= number_format((float) $inv['tax_amount'], 2) ?></td>
            <td>$<?= number_format((float) $inv['total_due'], 2) ?></td>
            <td>$<?= number_format((float) $inv['amount_paid'], 2) ?></td>
            <td><?= e($inv['status']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
