<?php

declare(strict_types=1);

/**
 * /api/invoices - wraps classes/BillingManager.php (same logic as public/billing.php).
 *
 * PCI DSS (CLAUDE.md rule 2): the API never accepts card numbers. A card_number field
 * in a request body is discarded before anything else runs, and is never logged.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../classes/BillingManager.php';

final class BillingController
{
    private const STATUS_FILTERS = ['unpaid', 'partial', 'paid', 'void'];

    /** BillingManager::recordPayment() errors that mean "server-side failure", not bad input. */
    private const FAILURE_ERRORS = ['Failed to record payment'];

    /**
     * GET /api/invoices?status=
     */
    public static function index(array $params): never
    {
        $status = request_string($_GET, 'status');

        if ($status !== '' && !in_array($status, self::STATUS_FILTERS, true)) {
            throw ApiException::validation(['status must be one of: ' . implode(', ', self::STATUS_FILTERS) . '.']);
        }

        $invoices = (new BillingManager(current_tenant_id()))->listInvoices($status !== '' ? $status : null);

        api_json($invoices, 200, ['count' => count($invoices)]);
    }

    /**
     * POST /api/invoices/preview-total  {"subtotal", "discount_percent", "insurance_coverage"?}
     *
     * Same calculation as the page (MED-103 item 4, GST ordering, still open with Finance).
     */
    public static function previewTotal(array $params): never
    {
        $body = api_json_body();

        $subtotal  = self::decimal(api_body_string($body, 'subtotal'));
        $discount  = self::decimal(api_body_string($body, 'discount_percent'));
        $insurance = api_body_string($body, 'insurance_coverage') === ''
            ? 0.0
            : self::decimal(api_body_string($body, 'insurance_coverage'));

        if ($subtotal === null || $discount === null || $insurance === null || $discount > 100) {
            throw ApiException::validation(['subtotal, discount_percent (0-100) and insurance_coverage must be non-negative numbers.']);
        }

        api_json(calculate_invoice_total($discount, $subtotal, $insurance));
    }

    /**
     * POST /api/invoices/{id}/payments  {"amount": "50.00", "payment_method": "cash"}
     *
     * 201 {"data": {"reference_no", "new_paid", "status"}}
     */
    public static function recordPayment(array $params): never
    {
        $body = api_json_body();
        unset($body['card_number']); // PCI DSS: drop before use; never forwarded or logged.

        $amount = api_body_string($body, 'amount');
        $method = api_body_string($body, 'payment_method');
        unset($body);

        $result = (new BillingManager(current_tenant_id()))->recordPayment(
            $params['id'],
            $amount,
            $method,
            current_user_id(),
        );

        if (isset($result['error'])) {
            $error = $result['error'];

            if ($error === 'Invoice not found') {
                throw ApiException::notFound('Invoice not found.');
            }
            if (in_array($error, self::FAILURE_ERRORS, true)) {
                throw ApiException::unavailable();
            }
            if ($error === 'Invoice is void' || $error === 'Invoice is already fully paid') {
                throw new ApiException(409, 'invoice_state', $error);
            }
            throw ApiException::validation([$error]);
        }

        api_json($result, 201);
    }

    private static function decimal(string $value): ?float
    {
        return preg_match('/^\d+(?:\.\d+)?$/D', $value) === 1 ? (float) $value : null;
    }
}
