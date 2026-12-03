<?php

declare(strict_types=1);

/**
 * MedCare CRM - ReportManager (PHP 8.3 / PDO), used by the API gateway.
 *
 * Clinic revenue & doctor utilisation report with the same rules as public/reports.php
 * (MED-104). public/reports.php is intentionally left unchanged.
 *
 *  - Tenant isolation: patients, appointments and users joins are constrained to the
 *    invoice's tenant (CLAUDE.md rule 1).
 *  - Only 'paid', 'partial' and 'unpaid' invoices count; 'void' is excluded.
 *  - The date filter applies only when BOTH bounds are given (legacy rule).
 *  - Money is summed in integer cents. No patient columns are fetched.
 */

require_once __DIR__ . '/../config/db.php';

class ReportManager
{
    private const COUNTED_STATUSES = ['paid', 'partial', 'unpaid'];

    /**
     * @throws InvalidArgumentException when no valid tenant is supplied (fail closed).
     */
    public function __construct(private readonly int $tenantId)
    {
        if ($this->tenantId <= 0) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }
    }

    /**
     * True for a real calendar date in Y-m-d form.
     */
    public static function isValidDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Build the revenue report. Pass '' for an absent bound.
     *
     * @return array{
     *   from: string|null, to: string|null,
     *   totals: array{billed_cents: int, collected_cents: int, outstanding_cents: int},
     *   doctors: list<array{doctor: string, billed_cents: int, collected_cents: int, invoices: list<string>}>
     * }
     * @throws PDOException|RuntimeException
     */
    public function revenueReport(string $from = '', string $to = ''): array
    {
        $sql = 'SELECT i.invoice_no, i.status, i.total_due, i.amount_paid, u.full_name AS doctor_name '
             . 'FROM invoices i '
             . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
             . 'LEFT JOIN appointments a ON a.id = i.appointment_id AND a.tenant_id = i.tenant_id '
             . 'LEFT JOIN users u ON u.id = a.doctor_id AND u.tenant_id = i.tenant_id '
             . 'WHERE i.tenant_id = ?';
        $params = [$this->tenantId];

        $filtered = $from !== '' && $to !== '';
        if ($filtered) {
            $sql     .= ' AND i.issued_date BETWEEN ? AND ?';
            $params[] = $from;
            $params[] = $to;
        }

        $sql .= ' ORDER BY i.issued_date DESC';

        $byDoctor  = [];
        $billed    = 0;
        $collected = 0;

        foreach (db_fetch_rows($sql, $params) as $row) {
            if (!in_array($row['status'], self::COUNTED_STATUSES, true)) {
                continue;
            }

            $rowBilled    = self::toCents($row['total_due']);
            $rowCollected = self::toCents($row['amount_paid']);
            $doc          = (string) ($row['doctor_name'] ?? '');
            $doc          = $doc !== '' ? $doc : 'Unassigned';

            $byDoctor[$doc] ??= ['doctor' => $doc, 'billed_cents' => 0, 'collected_cents' => 0, 'invoices' => []];
            $byDoctor[$doc]['billed_cents']    += $rowBilled;
            $byDoctor[$doc]['collected_cents'] += $rowCollected;
            $byDoctor[$doc]['invoices'][]       = (string) $row['invoice_no'];

            $billed    += $rowBilled;
            $collected += $rowCollected;
        }

        $doctors = array_values($byDoctor);
        usort($doctors, static fn (array $a, array $b): int => $b['billed_cents'] <=> $a['billed_cents']);

        return [
            'from'    => $filtered ? $from : null,
            'to'      => $filtered ? $to : null,
            'totals'  => [
                'billed_cents'      => $billed,
                'collected_cents'   => $collected,
                'outstanding_cents' => $billed - $collected,
            ],
            'doctors' => $doctors,
        ];
    }

    /**
     * "1234.56" from cents (no thousands separator).
     */
    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Neutralise spreadsheet formula injection (OWASP "CSV Injection") in a text cell.
     */
    public static function csvText(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }

    private static function toCents(mixed $value): int
    {
        return is_numeric($value) ? (int) round((float) $value * 100) : 0;
    }
}
