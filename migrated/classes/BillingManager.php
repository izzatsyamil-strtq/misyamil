<?php

declare(strict_types=1);

/**
 * MedCare CRM - BillingManager (migrated from PHP 5.6 to PHP 8.3 / PDO).
 *
 * Public contract kept so public/billing.php keeps working:
 *   new BillingManager(int $tenantId)
 *   listInvoices(?string $status = null): list<array>
 *   recordPayment(int $invoiceId, string|int|float $amount, string $paymentMethod, int $recordedBy, string $cardNumber = '')
 *       : array{reference_no: string, new_paid: float, status: string}|array{error: string}
 *   countBillableItems(Countable|array|null $items = null): int
 *
 * PHP 8 compatibility:
 *  - PHP 4-style constructor BillingManager() (no longer a constructor since PHP 8.0) -> __construct().
 *  - `var $tenant_id` -> typed, readonly, promoted property.
 *  - create_function() (removed PHP 8.0) -> static arrow function with <=>.
 *  - count(null) (TypeError since PHP 8.0) -> null-safe countBillableItems().
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed PHP 7.0) -> PDO helpers from config/db.php.
 *  - rand() for the payment reference -> random_int() (CSPRNG).
 *
 * CLAUDE.md / Ticket MED-103 fixes:
 *  - Rule 1: every query is scoped by a bound :tenant_id, including the patients JOIN.
 *  - Rule 3: all SQL uses bound parameters. recordPayment() runs SELECT ... FOR UPDATE,
 *    INSERT payments, UPDATE invoices and INSERT audit_logs in one transaction, so a
 *    failure (e.g. the deadlock in MED-103) can no longer leave an orphaned payment.
 *    Deadlocks are retried a bounded number of times.
 *  - MED-103: amounts <= 0, amounts with more than 2 decimals, and amounts above the
 *    remaining balance (total_due - amount_paid) are rejected. Void and fully paid
 *    invoices are rejected. Money is compared in integer cents, not floats.
 *  - Rule 2 / PCI DSS: the card number is never logged, stored or returned.
 *
 * Cache & queue (config/redis.php, config/rabbitmq.php; both fail open):
 *  - listInvoices() is cached per tenant + status in Redis (CACHE_TTL). card_last4 is not
 *    selected, so no card data reaches the cache. DB errors return [] and are never cached.
 *  - recordPayment() invalidates the tenant's invoice cache AFTER the transaction commits
 *    and publishes `billing.payment.recorded` (identifiers + amount only, no card data).
 *    Delivery is at-most-once if the broker is down; a transactional outbox is the follow-up.
 *
 * Not changed here (needs a Finance decision, MED-103 item 4): GST ordering and the
 * negative total_due in calculate_invoice_total() (includes/helpers.php).
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../config/rabbitmq.php';

class BillingManager
{
    /** Columns returned by listInvoices(); card_last4 deliberately excluded. */
    private const LIST_COLUMNS = 'i.id, i.tenant_id, i.invoice_no, i.patient_id, i.appointment_id, '
        . 'i.subtotal, i.discount_percent, i.insurance_coverage, i.tax_amount, i.total_due, '
        . 'i.amount_paid, i.payment_method, i.status, i.issued_date, i.paid_at, '
        . 'p.first_name, p.last_name, p.mrn';

    /**
     * payments.payment_method is VARCHAR(32). Longer values would be silently truncated
     * (non-strict sql_mode). Plain ASCII also keeps json_encode() in the audit row safe.
     */
    private const PAYMENT_METHOD_PATTERN = '/^[A-Za-z0-9 _-]{1,32}$/D';

    /** DECIMAL(10,2) upper bound, in cents. */
    private const MAX_AMOUNT_CENTS = 9_999_999_999;

    /** MySQL/MariaDB driver codes worth retrying: 1213 deadlock, 1205 lock wait timeout. */
    private const RETRYABLE_DRIVER_CODES = [1213, 1205];
    private const MAX_ATTEMPTS = 3;

    /** Redis namespace invalidated together whenever this tenant's invoices change. */
    private const CACHE_NAMESPACE = 'invoices';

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
     * List the current tenant's invoices, highest total_due first.
     * A null or '' status means "all statuses".
     *
     * @return list<array<string, mixed>>
     */
    public function listInvoices(?string $status = null): array
    {
        $sql = 'SELECT ' . self::LIST_COLUMNS . ' '
             . 'FROM invoices i '
             . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
             . 'WHERE i.tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($status !== null && $status !== '') {
            $sql .= ' AND i.status = :status';
            $params['status'] = $status;
        }

        // Legacy contract kept: on DB error log (SQL template only, no bound values) and
        // return []. The catch sits outside cache_remember() so an error is never cached.
        // RuntimeException from db_connect() still propagates to the page.
        try {
            return cache_remember(
                $this->tenantId,
                self::CACHE_NAMESPACE,
                'list',
                [$status ?? ''],
                static function () use ($sql, $params): array {
                    $invoices = db_fetch_rows($sql, $params);

                    // Replaces create_function(): highest total_due first. DECIMAL columns
                    // come back as strings, so compare in integer cents.
                    usort(
                        $invoices,
                        static fn (array $a, array $b): int => self::toCents($b['total_due']) <=> self::toCents($a['total_due'])
                    );

                    return $invoices;
                },
            );
        } catch (PDOException $e) {
            db_log_error('query', $e, $sql);

            return [];
        }
    }

    /**
     * Record a payment against one of the current tenant's invoices.
     *
     * @param string|int|float $amount String input (e.g. $_POST) must look like "12" or "12.50".
     * @param string $cardNumber Accepted for backward compatibility only. Never logged, stored or returned.
     * @return array{reference_no: string, new_paid: float, status: string}|array{error: string}
     */
    public function recordPayment(
        int $invoiceId,
        string|int|float $amount,
        string $paymentMethod,
        int $recordedBy,
        string $cardNumber = '',
    ): array {
        unset($cardNumber); // PCI DSS: drop the raw card number immediately.

        $amountCents = $this->parseAmountCents($amount);
        if ($amountCents === null || $amountCents <= 0) {
            return ['error' => 'Payment amount must be a positive number with at most 2 decimals'];
        }

        $paymentMethod = trim($paymentMethod);
        if (preg_match(self::PAYMENT_METHOD_PATTERN, $paymentMethod) !== 1) {
            return ['error' => 'Invalid payment method'];
        }

        if ($invoiceId <= 0) {
            return ['error' => 'Invoice not found'];
        }
        if ($recordedBy <= 0) {
            return ['error' => 'A valid user is required to record a payment'];
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $result = db_transaction(
                    fn (): array => $this->applyPayment($invoiceId, $amountCents, $paymentMethod, $recordedBy)
                );
                break;
            } catch (PDOException $e) {
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                if ($attempt < self::MAX_ATTEMPTS && in_array($driverCode, self::RETRYABLE_DRIVER_CODES, true)) {
                    continue; // db_transaction() already rolled back; nothing was written.
                }
                db_log_error('recordPayment', $e);
                return ['error' => 'Failed to record payment'];
            } catch (RuntimeException | JsonException $e) {
                // Connection failure from db_connect() (already logged there), or audit JSON encoding.
                return ['error' => 'Failed to record payment'];
            }
        }

        if (isset($result['error'])) {
            return $result;
        }

        // The transaction has committed. Invalidate first so the next listInvoices() shows
        // the new balance, then notify consumers. Both fail open: the payment is recorded.
        cache_invalidate($this->tenantId, self::CACHE_NAMESPACE);
        queue_publish('billing.payment.recorded', $this->tenantId, [
            'invoice_id'   => $invoiceId,
            'reference_no' => $result['reference_no'],
            'amount'       => self::formatCents($amountCents),
            'method'       => $paymentMethod,
            'status'       => $result['status'],
            'recorded_by'  => $recordedBy,
        ]);

        // Identifiers and amounts only: no card data, no patient PII.
        log_crm_event('info', 'Payment recorded', [
            'invoice_id'   => $invoiceId,
            'tenant_id'    => $this->tenantId,
            'reference_no' => $result['reference_no'],
            'amount'       => self::formatCents($amountCents),
            'method'       => $paymentMethod,
            'status'       => $result['status'],
        ]);

        return $result;
    }

    /**
     * Count line items. null counts as 0 (count(null) is a TypeError since PHP 8.0).
     *
     * @param Countable|array<mixed>|null $items
     */
    public function countBillableItems(Countable|array|null $items = null): int
    {
        return $items === null ? 0 : count($items);
    }

    /**
     * Transaction body for recordPayment(). Must run inside db_transaction().
     * Validation failures return ['error' => ...]: nothing has been written at that point.
     *
     * @return array{reference_no: string, new_paid: float, status: string}|array{error: string}
     */
    private function applyPayment(int $invoiceId, int $amountCents, string $paymentMethod, int $recordedBy): array
    {
        // FOR UPDATE locks the invoice row, so two concurrent payments cannot both pass
        // the balance check.
        $invoice = db_fetch_one(
            'SELECT id, total_due, amount_paid, status FROM invoices '
            . 'WHERE id = :id AND tenant_id = :tenant_id LIMIT 1 FOR UPDATE',
            ['id' => $invoiceId, 'tenant_id' => $this->tenantId]
        );

        if ($invoice === null) {
            return ['error' => 'Invoice not found'];
        }
        if ($invoice['status'] === 'void') {
            return ['error' => 'Invoice is void'];
        }

        $totalDueCents  = self::toCents($invoice['total_due']);
        $paidCents      = self::toCents($invoice['amount_paid']);
        $remainingCents = $totalDueCents - $paidCents;

        if ($remainingCents <= 0) {
            return ['error' => 'Invoice is already fully paid'];
        }
        if ($amountCents > $remainingCents) {
            return ['error' => 'Payment exceeds remaining balance of ' . self::formatCents($remainingCents)];
        }

        $newPaidCents = $paidCents + $amountCents;
        $newStatus    = $newPaidCents >= $totalDueCents ? 'paid' : 'partial';
        $reference    = 'PAY-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));

        db_execute(
            'INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by) '
            . 'VALUES (:tenant_id, :invoice_id, :amount, :payment_method, :reference_no, :recorded_by)',
            [
                'tenant_id'      => $this->tenantId,
                'invoice_id'     => $invoiceId,
                'amount'         => self::formatCents($amountCents),
                'payment_method' => $paymentMethod,
                'reference_no'   => $reference,
                'recorded_by'    => $recordedBy,
            ]
        );

        // $paidAtSql is one of two fixed SQL literals, never user input.
        $paidAtSql = $newStatus === 'paid' ? 'NOW()' : 'NULL';
        db_execute(
            'UPDATE invoices SET amount_paid = :amount_paid, status = :status, paid_at = ' . $paidAtSql . ' '
            . 'WHERE id = :id AND tenant_id = :tenant_id',
            [
                'amount_paid' => self::formatCents($newPaidCents),
                'status'      => $newStatus,
                'id'          => $invoiceId,
                'tenant_id'   => $this->tenantId,
            ]
        );

        db_execute(
            'INSERT INTO audit_logs (tenant_id, user_id, action, entity_type, entity_id, details) '
            . 'VALUES (:tenant_id, :user_id, :action, :entity_type, :entity_id, :details)',
            [
                'tenant_id'   => $this->tenantId,
                'user_id'     => $recordedBy,
                'action'      => 'payment_recorded',
                'entity_type' => 'invoice',
                'entity_id'   => $invoiceId,
                'details'     => json_encode([
                    'reference_no' => $reference,
                    'amount'       => self::formatCents($amountCents),
                    'method'       => $paymentMethod,
                    'new_status'   => $newStatus,
                ], JSON_THROW_ON_ERROR),
            ]
        );

        return [
            'reference_no' => $reference,
            'new_paid'     => $newPaidCents / 100,
            'status'       => $newStatus,
        ];
    }

    /**
     * Parse a payment amount into integer cents, or null if it is not a valid amount.
     */
    private function parseAmountCents(string|int|float $amount): ?int
    {
        if (is_string($amount)) {
            $amount = trim($amount);
            if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount) !== 1) {
                return null;
            }
            $cents = self::toCents($amount);
        } elseif (is_int($amount)) {
            if ($amount > intdiv(self::MAX_AMOUNT_CENTS, 100)) {
                return null; // also avoids int overflow into float
            }
            $cents = $amount * 100;
        } else {
            if (!is_finite($amount) || round($amount, 2) !== $amount) {
                return null;
            }
            $cents = (int) round($amount * 100);
        }

        return $cents <= self::MAX_AMOUNT_CENTS ? $cents : null;
    }

    /**
     * Convert a DECIMAL(…,2) value (string from PDO, or int/float) to integer cents.
     */
    private static function toCents(mixed $value): int
    {
        return is_numeric($value) ? (int) round((float) $value * 100) : 0;
    }

    /**
     * Format non-negative cents as an exact "1234.56" string for binding to DECIMAL columns.
     */
    private static function formatCents(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
