<?php

declare(strict_types=1);

/**
 * MedCare CRM - Clinic Revenue & Doctor Utilization Report (migrated from PHP 5.6 to PHP 8.3).
 * Ticket: MED-104.
 *
 * PHP 8 / CLAUDE.md changes (behaviour preserved unless noted):
 *  1. mysql_* via string-built SQL + db_escape() -> PDO prepared statement with
 *     placeholders (CLAUDE.md rule 3). DB errors are logged (no bound values) and
 *     surface as an error page instead of silently rendering an empty $0.00 report.
 *     Connection failures (RuntimeException from db_connect()) are handled too.
 *  2. each() (removed in PHP 8.0) -> foreach.
 *  3. create_function() (removed in PHP 8.0) -> static arrow function using <=>. The legacy
 *     float subtraction would be truncated to int by usort() in PHP 8, mis-ordering doctors
 *     whose totals differ by less than $1.
 *  4. `continue` inside switch (Warning since PHP 7.3) -> explicit skip of 'void'.
 *     Voided invoices were already excluded (continue acted as break), so totals are
 *     unchanged. MED-104 confirms this is the intended rule.
 *  5. implode($array, $glue) (removed in PHP 8.0) -> fputcsv() with an explicit
 *     $escape = '' (RFC 4180, and avoids the PHP 8.4 default-$escape deprecation).
 *  6. count() on a possibly-null value: db_fetch_rows() always returns an array.
 *  7. Undefined $_GET keys -> request_string() (includes/helpers.php). Dates must be real Y-m-d.
 *
 * Additional fixes:
 *  - Money is summed in integer cents. DECIMAL columns come back from PDO as strings, and
 *    float accumulation could print "Outstanding: $-0.00" or drift by a cent.
 *  - Patient columns (mrn, first_name, last_name) are no longer fetched. The report never
 *    displayed them (CLAUDE.md rule 2: data minimisation for PII).
 *  - CSV export neutralises spreadsheet formula injection in doctor names (=, +, -, @, tab, CR).
 *  - Fails closed when the session has no valid tenant.
 *
 * Tenant isolation (CLAUDE.md rule 1): patients, appointments and users joins are
 * constrained to the invoice's tenant, not only invoices.tenant_id.
 */

require_once __DIR__ . '/../includes/auth.php';    // also loads config/db.php
require_once __DIR__ . '/../includes/helpers.php'; // e(), request_string(), format_tags_legacy()

require_login();

/** Invoice statuses that count toward the report. 'void' is excluded (MED-104). */
const REPORT_COUNTED_STATUSES = ['paid', 'partial', 'unpaid'];

/**
 * Return a query-string date as 'Y-m-d', or '' when missing/invalid.
 */
function report_date_param(string $key): string
{
    $raw  = request_string($_GET, $key);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

    return ($date !== false && $date->format('Y-m-d') === $raw) ? $raw : '';
}

/**
 * Convert a DECIMAL(…,2) value (string from PDO) to integer cents.
 */
function report_to_cents(mixed $value): int
{
    return is_numeric($value) ? (int) round((float) $value * 100) : 0;
}

/**
 * Format cents as a money string, e.g. 123456 -> "1,234.56" (or "1234.56" for CSV).
 */
function report_money(int $cents, string $thousandsSep = ','): string
{
    return number_format($cents / 100, 2, '.', $thousandsSep);
}

/**
 * Prevent spreadsheet formula injection (OWASP "CSV Injection") for a text cell.
 */
function report_csv_text(string $value): string
{
    return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
}

/**
 * Show a generic error page and stop (no driver details reach the browser).
 */
function report_fail(int $httpStatus): never
{
    http_response_code($httpStatus);
    echo 'The report could not be generated. Please try again later.';
    exit;
}

$tenantId = current_tenant_id();

// Fail closed: a session with no valid tenant must never reach revenue data.
if ($tenantId <= 0) {
    http_response_code(403);
    exit('Access denied: no clinic tenant is associated with this session.');
}

$from = report_date_param('from');
$to   = report_date_param('to');

// Only the columns the report uses (no patient PII).
$sql = 'SELECT i.invoice_no, i.status, i.total_due, i.amount_paid, u.full_name AS doctor_name '
     . 'FROM invoices i '
     . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
     . 'LEFT JOIN appointments a ON a.id = i.appointment_id AND a.tenant_id = i.tenant_id '
     . 'LEFT JOIN users u ON u.id = a.doctor_id AND u.tenant_id = i.tenant_id '
     . 'WHERE i.tenant_id = ?';
$params = [$tenantId];

// Legacy rule kept: the date filter applies only when BOTH bounds are given.
if ($from !== '' && $to !== '') {
    $sql     .= ' AND i.issued_date BETWEEN ? AND ?';
    $params[] = $from;
    $params[] = $to;
}

$sql .= ' ORDER BY i.issued_date DESC';

try {
    $rows = db_fetch_rows($sql, $params);
} catch (PDOException $e) {
    db_log_error('reports', $e, $sql);
    report_fail(500);
} catch (RuntimeException $e) {
    // Connection failure from db_connect(); already logged there.
    report_fail(503);
}

/** @var array<string, array{doctor: string, billed: int, collected: int, invoices: list<string>}> $summaryByDoctor */
$summaryByDoctor = [];
$grandTotal      = 0; // cents
$collectedTotal  = 0; // cents

foreach ($rows as $row) {
    // Voided (and any unknown) statuses are excluded from every total (MED-104).
    if (!in_array($row['status'], REPORT_COUNTED_STATUSES, true)) {
        continue;
    }

    $billed    = report_to_cents($row['total_due']);
    $collected = report_to_cents($row['amount_paid']);
    $doc       = (string) ($row['doctor_name'] ?? '');
    $doc       = $doc !== '' ? $doc : 'Unassigned';

    $summaryByDoctor[$doc] ??= ['doctor' => $doc, 'billed' => 0, 'collected' => 0, 'invoices' => []];
    $summaryByDoctor[$doc]['billed']     += $billed;
    $summaryByDoctor[$doc]['collected']  += $collected;
    $summaryByDoctor[$doc]['invoices'][]  = (string) $row['invoice_no'];

    $grandTotal     += $billed;
    $collectedTotal += $collected;
}

// Highest billed revenue first (usort is stable in PHP 8, so ties keep query order).
$doctorList = array_values($summaryByDoctor);
usort($doctorList, static fn (array $a, array $b): int => $b['billed'] <=> $a['billed']);

// Optional CSV export (RFC 4180: CRLF line endings, "" quote escaping).
if (request_string($_GET, 'export') === 'csv') {
    $out = fopen('php://output', 'wb');
    if ($out === false) {
        report_fail(500);
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="clinic_report.csv"');

    fputcsv($out, ['Doctor', 'Billed', 'Collected', 'Invoices'], ',', '"', '', "\r\n");
    foreach ($doctorList as $item) {
        fputcsv(
            $out,
            [
                report_csv_text($item['doctor']),
                report_money($item['billed'], ''),
                report_money($item['collected'], ''),
                report_csv_text(implode('; ', $item['invoices'])),
            ],
            ',',
            '"',
            '',
            "\r\n"
        );
    }
    fclose($out);
    exit;
}

$exportUrl = 'reports.php?' . http_build_query(['from' => $from, 'to' => $to, 'export' => 'csv']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Clinic Reports - <?= e(APP_NAME) ?></title>
</head>
<body>
    <h1>Clinic Revenue Report (Tenant #<?= $tenantId ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="appointments.php">Appointments</a> | <a href="billing.php">Billing</a></p>

    <form method="get" action="reports.php">
        From: <input type="date" name="from" value="<?= e($from) ?>">
        To: <input type="date" name="to" value="<?= e($to) ?>">
        <button type="submit">Filter</button>
        <a href="<?= e($exportUrl) ?>">Export CSV</a>
    </form>

    <p>Total Billed: <strong>$<?= report_money($grandTotal) ?></strong> |
       Total Collected: <strong>$<?= report_money($collectedTotal) ?></strong> |
       Outstanding: <strong>$<?= report_money($grandTotal - $collectedTotal) ?></strong></p>

    <table border="1" cellpadding="6">
        <tr>
            <th>Doctor</th>
            <th>Invoices</th>
            <th>Total Billed</th>
            <th>Total Collected</th>
        </tr>
        <?php foreach ($doctorList as $doc): ?>
        <tr>
            <td><?= e($doc['doctor']) ?></td>
            <td><?= e(format_tags_legacy($doc['invoices'])) ?></td>
            <td>$<?= report_money($doc['billed']) ?></td>
            <td>$<?= report_money($doc['collected']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
