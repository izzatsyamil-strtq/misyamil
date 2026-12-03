<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;

/**
 * Baseline (characterization) tests for calculate_invoice_total() in includes/helpers.php.
 *
 * Purpose: pin the CURRENT legacy behaviour so the PHP 8.3 compatibility fix
 * (optional $discount_percent declared before required $subtotal, deprecated since PHP 8.0)
 * cannot silently change billing results.
 *
 * - All calls use NAMED ARGUMENTS so these tests keep working if the signature is reordered
 *   to ($subtotal, $discount_percent = 0, ...) as part of the PHP 8 fix.
 * - MED-103 business rules (GST before/after insurance, negative total_due guard) are an OPEN
 *   question for Finance. The current behaviour is pinned here on purpose. If Finance changes
 *   the rule, update these expectations in a separate, explicitly reviewed commit.
 */
#[CoversFunction('calculate_invoice_total')]
#[Group('unit')]
#[Group('baseline')]
#[Group('MED-103')]
final class BaselineInvoiceHelperTest extends TestCase
{
    private const DELTA = 0.001;

    public static function setUpBeforeClass(): void
    {
        // config/config.php (pulled in by helpers.php) lowers error_reporting to hide
        // E_NOTICE/E_DEPRECATED. Restore it so PHP 8.3 deprecations stay visible to PHPUnit.
        $previous = error_reporting();
        require_once dirname(__DIR__) . '/includes/helpers.php';
        error_reporting($previous);
    }

    public function testReturnsExpectedKeysInStableOrder(): void
    {
        $result = calculate_invoice_total(discount_percent: 0, subtotal: 100.00);

        self::assertSame(
            ['subtotal', 'discount_amount', 'insurance_coverage', 'tax_amount', 'total_due'],
            array_keys($result)
        );
    }

    /**
     * @return array<string, array{float, float, float, float, array{float, float, float, float, float}}>
     *         [discount_percent, subtotal, insurance_coverage, tax_rate,
     *          [subtotal, discount_amount, insurance_coverage, tax_amount, total_due]]
     */
    public static function currentBehaviourProvider(): array
    {
        return [
            'INV-2026-0001 inputs: 10% discount, 20.00 insurance' => [10.0, 80.00, 20.00, 0.09, [80.00, 8.00, 20.00, 6.48, 58.48]],
            'INV-2026-0002 inputs: no discount, 30.00 insurance'  => [0.0, 60.00, 30.00, 0.09, [60.00, 0.00, 30.00, 5.40, 35.40]],
            'INV-2026-0004 inputs: no discount, 50.00 insurance'  => [0.0, 110.00, 50.00, 0.09, [110.00, 0.00, 50.00, 9.90, 69.90]],
            '5% discount, no insurance'                           => [5.0, 100.00, 0.00, 0.09, [100.00, 5.00, 0.00, 8.55, 103.55]],
            'no discount, no insurance'                           => [0.0, 100.00, 0.00, 0.09, [100.00, 0.00, 0.00, 9.00, 109.00]],
            '100% discount'                                       => [100.0, 80.00, 0.00, 0.09, [80.00, 80.00, 0.00, 0.00, 0.00]],
            'zero subtotal'                                       => [0.0, 0.00, 0.00, 0.09, [0.00, 0.00, 0.00, 0.00, 0.00]],
            'custom 7% tax rate'                                  => [0.0, 100.00, 0.00, 0.07, [100.00, 0.00, 0.00, 7.00, 107.00]],
            'fractional discount is rounded to cents'             => [12.5, 99.99, 0.00, 0.09, [99.99, 12.50, 0.00, 7.87, 95.36]],
            'insurance exceeds subtotal (negative total, MED-103)' => [0.0, 100.00, 150.00, 0.09, [100.00, 0.00, 150.00, 9.00, -41.00]],
        ];
    }

    /**
     * @param array{float, float, float, float, float} $expected
     */
    #[DataProvider('currentBehaviourProvider')]
    public function testPinsCurrentCalculation(
        float $discountPercent,
        float $subtotal,
        float $insuranceCoverage,
        float $taxRate,
        array $expected,
    ): void {
        $result = calculate_invoice_total(
            discount_percent: $discountPercent,
            subtotal: $subtotal,
            insurance_coverage: $insuranceCoverage,
            tax_rate: $taxRate,
        );

        [$expSubtotal, $expDiscount, $expInsurance, $expTax, $expTotal] = $expected;

        self::assertEqualsWithDelta($expSubtotal, $result['subtotal'], self::DELTA, 'subtotal');
        self::assertEqualsWithDelta($expDiscount, $result['discount_amount'], self::DELTA, 'discount_amount');
        self::assertEqualsWithDelta($expInsurance, $result['insurance_coverage'], self::DELTA, 'insurance_coverage');
        self::assertEqualsWithDelta($expTax, $result['tax_amount'], self::DELTA, 'tax_amount');
        self::assertEqualsWithDelta($expTotal, $result['total_due'], self::DELTA, 'total_due');
    }

    public function testAllMonetaryValuesAreFloats(): void
    {
        $result = calculate_invoice_total(discount_percent: 10, subtotal: 80, insurance_coverage: 20);

        foreach ($result as $key => $value) {
            self::assertIsFloat($value, sprintf('%s should be a float', $key));
        }
    }

    public function testDefaultTaxRateIsNinePercentGst(): void
    {
        self::assertTrue(defined('TAX_RATE'), 'TAX_RATE must be defined by config/config.php');
        self::assertEqualsWithDelta(0.09, TAX_RATE, self::DELTA);

        $result = calculate_invoice_total(discount_percent: 0, subtotal: 50.00);

        self::assertEqualsWithDelta(0.00, $result['insurance_coverage'], self::DELTA, 'insurance defaults to 0');
        self::assertEqualsWithDelta(4.50, $result['tax_amount'], self::DELTA);
        self::assertEqualsWithDelta(54.50, $result['total_due'], self::DELTA);
    }

    /**
     * MED-103 (open question, do not "fix" without Finance sign-off):
     * GST is currently charged on the discounted subtotal BEFORE insurance is deducted.
     */
    public function testTaxIsCurrentlyCalculatedBeforeInsuranceDeduction(): void
    {
        $result = calculate_invoice_total(discount_percent: 0, subtotal: 100.00, insurance_coverage: 50.00);

        self::assertEqualsWithDelta(9.00, $result['tax_amount'], self::DELTA, 'GST on 100.00, not on 50.00');
        self::assertEqualsWithDelta(59.00, $result['total_due'], self::DELTA);
    }

    /**
     * MED-103 (missing requirement): there is currently no guard against a negative total_due.
     * Whether to clamp to 0.00 or reject the input must be decided by Finance.
     */
    public function testNegativeTotalDueIsCurrentlyNotGuarded(): void
    {
        $result = calculate_invoice_total(discount_percent: 0, subtotal: 100.00, insurance_coverage: 150.00);

        self::assertLessThan(0.0, $result['total_due']);
    }

    /**
     * The tests above rely on named arguments, so the PHP 8 signature fix must keep these names.
     */
    public function testParameterNamesAreStableForNamedArgumentCallers(): void
    {
        $names = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new ReflectionFunction('calculate_invoice_total'))->getParameters()
        );

        sort($names);

        self::assertSame(['discount_percent', 'insurance_coverage', 'subtotal', 'tax_rate'], $names);
    }

    /**
     * @return array<string, array{float, float, float, float, float}>
     *         [discount_percent, subtotal, insurance_coverage, seed tax_amount, seed total_due]
     */
    public static function seedInvoiceProvider(): array
    {
        // Values from database/seed_php8_tables.sql (invoices table).
        return [
            'INV-2026-0001' => [10.0, 80.00, 20.00, 4.68, 56.68],
            'INV-2026-0002' => [0.0, 60.00, 30.00, 2.70, 32.70],
            'INV-2026-0003' => [5.0, 95.00, 0.00, 8.12, 98.37],
            'INV-2026-0004' => [0.0, 110.00, 50.00, 5.40, 65.40],
        ];
    }

    /**
     * Seed invoices store GST computed AFTER insurance, but the helper computes it BEFORE.
     * Reported as INCOMPLETE (not failed) until Finance answers the MED-103 question.
     */
    #[DataProvider('seedInvoiceProvider')]
    #[Group('pending-finance')]
    public function testSeedInvoiceTotalsAgreeWithHelper(
        float $discountPercent,
        float $subtotal,
        float $insuranceCoverage,
        float $seedTax,
        float $seedTotal,
    ): void {
        $result = calculate_invoice_total(
            discount_percent: $discountPercent,
            subtotal: $subtotal,
            insurance_coverage: $insuranceCoverage,
        );

        $taxMatches   = abs($result['tax_amount'] - $seedTax) <= self::DELTA;
        $totalMatches = abs($result['total_due'] - $seedTotal) <= self::DELTA;

        if (!$taxMatches || !$totalMatches) {
            self::markTestIncomplete(sprintf(
                'MED-103 open question: seed stores tax %.2f / total %.2f, helper returns tax %.2f / total %.2f. '
                . 'Confirm GST ordering (before vs after insurance) with Finance before changing calculate_invoice_total().',
                $seedTax,
                $seedTotal,
                $result['tax_amount'],
                $result['total_due'],
            ));
        }

        self::assertEqualsWithDelta($seedTotal, $result['total_due'], self::DELTA);
    }
}
