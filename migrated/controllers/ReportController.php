<?php

declare(strict_types=1);

/**
 * /api/reports - wraps classes/ReportManager.php (same rules as public/reports.php, MED-104).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../classes/ReportManager.php';

final class ReportController
{
    /**
     * GET /api/reports/revenue?from=YYYY-MM-DD&to=YYYY-MM-DD
     *
     * Amounts are returned both in integer cents and as "1234.56" strings.
     */
    public static function revenue(array $params): never
    {
        [$from, $to] = self::dateRange();
        $report      = (new ReportManager(current_tenant_id()))->revenueReport($from, $to);

        $totals = $report['totals'];
        api_json([
            'from'    => $report['from'],
            'to'      => $report['to'],
            'totals'  => $totals + [
                'billed'      => ReportManager::money($totals['billed_cents']),
                'collected'   => ReportManager::money($totals['collected_cents']),
                'outstanding' => ReportManager::money($totals['outstanding_cents']),
            ],
            'doctors' => array_map(
                static fn (array $d): array => $d + [
                    'billed'    => ReportManager::money($d['billed_cents']),
                    'collected' => ReportManager::money($d['collected_cents']),
                ],
                $report['doctors'],
            ),
        ]);
    }

    /**
     * GET /api/reports/revenue/export?from=&to=   -> text/csv (RFC 4180), same columns as the page.
     */
    public static function revenueCsv(array $params): never
    {
        [$from, $to] = self::dateRange();
        $report      = (new ReportManager(current_tenant_id()))->revenueReport($from, $to);

        $out = fopen('php://temp', 'w+b');
        if ($out === false) {
            throw new RuntimeException('Could not open CSV buffer.');
        }

        fputcsv($out, ['Doctor', 'Billed', 'Collected', 'Invoices'], ',', '"', '', "\r\n");
        foreach ($report['doctors'] as $d) {
            fputcsv($out, [
                ReportManager::csvText($d['doctor']),
                ReportManager::money($d['billed_cents']),
                ReportManager::money($d['collected_cents']),
                ReportManager::csvText(implode('; ', $d['invoices'])),
            ], ',', '"', '', "\r\n");
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        // Built fully before any header is sent, so a failure above still returns JSON.
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="clinic_report.csv"');
        echo $csv;
        exit;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function dateRange(): array
    {
        $from = request_string($_GET, 'from');
        $to   = request_string($_GET, 'to');

        $errors = [];
        if ($from !== '' && !ReportManager::isValidDate($from)) {
            $errors[] = 'from must be a date in YYYY-MM-DD format.';
        }
        if ($to !== '' && !ReportManager::isValidDate($to)) {
            $errors[] = 'to must be a date in YYYY-MM-DD format.';
        }
        if ($errors === [] && $from !== '' && $to !== '' && $from > $to) {
            $errors[] = 'from must not be after to.';
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        return [$from, $to];
    }
}
