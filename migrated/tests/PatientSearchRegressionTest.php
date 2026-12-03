<?php

declare(strict_types=1);

namespace MedCare\Tests;

use InvalidArgumentException;
use MedCare\Tests\Support\TestDatabase;
use PatientManager;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for Ticket MED-101 (patient search tenant leak + ignored "pending" filter).
 *
 * Each test pins one defect that either the legacy code or the rejected AI patch
 * (patches/flawed_ai_patch_MED-101.diff) introduced, so it can never come back:
 *
 *   Legacy BUG 1  missing parentheses around OR -> other tenants' rows leak
 *   Legacy BUG 2  `$status != 0` loose comparison -> 'pending' filter skipped on PHP 5.6
 *   Patch flaw A  `WHERE 1=1` -> tenant scoping removed entirely
 *   Patch flaw B  `SELECT clinic_id` -> non-existent column, tenant_id missing from rows
 *   Patch flaw C  raw `$keyword` / `$status` interpolation -> SQL injection
 *   Patch flaw D  `$status != ''` -> legacy bookmark status '0' filters to nothing
 *   Patch flaw E  `ORDER BY created_at DESC` -> documented ordering changed
 *   Patch flaw F  unescaped LIKE wildcards -> '%' / '_' match every patient
 *
 * Read-only: no rows are written, so the isolated DB (DB_NAME_TEST, see tests/bootstrap.php)
 * is rebuilt once per class from schema_php8_tables.sql + seed_php8_tables.sql.
 *
 * PII rule (CLAUDE.md #2): fictional seed data only; assertions compare MRNs / tenant ids,
 * never national_id, address or contact details.
 */
#[CoversClass(PatientManager::class)]
#[Group('integration')]
#[Group('regression')]
#[Group('MED-101')]
final class PatientSearchRegressionTest extends TestCase
{
    private const TENANT_SUNRISE = 1;
    private const TENANT_HARBOR  = 2;
    private const TENANT_UNKNOWN = 999;

    private const SUNRISE_MRNS = ['MRN-1001', 'MRN-1002', 'MRN-1003', 'MRN-1004'];
    private const HARBOR_MRNS  = ['MRN-2001', 'MRN-2002'];

    public static function setUpBeforeClass(): void
    {
        try {
            TestDatabase::connection();
            TestDatabase::reset();
        } catch (PDOException $e) {
            // Message intentionally excludes DSN/credentials.
            self::markTestSkipped(sprintf(
                'Isolated test DB "%s" unavailable (SQLSTATE %s). Check DB_HOST/DB_USER/DB_NAME_TEST and privileges.',
                TestDatabase::name(),
                (string) $e->getCode(),
            ));
        }

        // Loading the class pulls in config/config.php, which lowers error_reporting. Restore it.
        $previous = error_reporting();
        class_exists(PatientManager::class);
        error_reporting($previous);
    }

    // ---------------------------------------------------------------------
    // Ticket acceptance criteria (verbatim)
    // ---------------------------------------------------------------------

    public function testAcceptanceChuaAsSunriseReturnsExactlyOneRow(): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('Chua');

        self::assertSame(['MRN-1001'], array_column($results, 'mrn'), 'MED-101 AC1: Liam Chua (tenant 2) must not appear');
    }

    public function testAcceptancePendingAsSunriseReturnsOnlyRaymondKoh(): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('', 'pending');

        self::assertSame(['MRN-1003'], array_column($results, 'mrn'), 'MED-101 AC2');
    }

    // ---------------------------------------------------------------------
    // Legacy BUG 1 / patch flaw A: tenant scoping
    // ---------------------------------------------------------------------

    /**
     * Legacy BUG 1 leaked via `OR last_name LIKE` / `OR mrn =`; each branch is checked on its own.
     *
     * @return array<string, array{int, string}>
     */
    public static function orBranchLeakProvider(): array
    {
        return [
            'last_name branch: Sunrise "Chua"'  => [self::TENANT_SUNRISE, 'Chua'],
            'last_name branch: Harbor "Chua"'   => [self::TENANT_HARBOR, 'Chua'],
            'mrn branch: Sunrise "MRN-2002"'    => [self::TENANT_SUNRISE, 'MRN-2002'],
            'mrn branch: Harbor "MRN-1004"'     => [self::TENANT_HARBOR, 'MRN-1004'],
            'first_name branch: Harbor "Grace"' => [self::TENANT_HARBOR, 'Grace'],
        ];
    }

    #[DataProvider('orBranchLeakProvider')]
    public function testNoOrBranchEscapesTenantScope(int $tenantId, string $keyword): void
    {
        $results = (new PatientManager($tenantId))->searchPatients($keyword);

        $this->assertAllRowsBelongTo($tenantId, $results);
    }

    public function testEachTenantSeesExactlyItsOwnPatientsAndNothingIsLostOrDuplicated(): void
    {
        $sunrise = $this->sortedMrns((new PatientManager(self::TENANT_SUNRISE))->searchPatients());
        $harbor  = $this->sortedMrns((new PatientManager(self::TENANT_HARBOR))->searchPatients());

        self::assertSame(self::SUNRISE_MRNS, $sunrise);
        self::assertSame(self::HARBOR_MRNS, $harbor);
        self::assertSame([], array_intersect($sunrise, $harbor), 'No patient may be visible to two tenants');
    }

    public function testUnknownTenantSeesNoPatients(): void
    {
        $manager = new PatientManager(self::TENANT_UNKNOWN);

        self::assertSame([], $manager->searchPatients());
        self::assertSame([], $manager->searchPatients('Chua'));
        self::assertSame([], $manager->searchPatients('', 'pending'));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidTenantProvider(): array
    {
        return [
            'zero (missing session tenant cast to int)' => [0],
            'negative'                                   => [-1],
        ];
    }

    #[DataProvider('invalidTenantProvider')]
    public function testConstructorFailsClosedWithoutValidTenant(int $tenantId): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PatientManager($tenantId);
    }

    public function testGeneratedSqlScopesTenantAndGroupsOrConditions(): void
    {
        $manager = new PatientManager(self::TENANT_SUNRISE);
        $manager->searchPatients('Chua', 'active');

        $sql = (string) $manager->getLastQuery();

        self::assertStringContainsString('WHERE tenant_id = :tenant_id', $sql);
        self::assertStringNotContainsString('1=1', $sql, 'Patch flaw A: tenant filter replaced by WHERE 1=1');
        self::assertMatchesRegularExpression(
            '/tenant_id = :tenant_id AND \([^()]*\bOR\b[^()]*\)/',
            $sql,
            'Legacy BUG 1: keyword OR conditions must be parenthesised after the tenant filter'
        );
    }

    // ---------------------------------------------------------------------
    // Patch flaw B: result shape
    // ---------------------------------------------------------------------

    public function testRowsExposeTenantIdAndOmitSensitiveColumns(): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('Chua');

        self::assertCount(1, $results);
        $row = $results[0];

        self::assertArrayHasKey('tenant_id', $row, 'Patch flaw B: tenant_id replaced by clinic_id');
        self::assertArrayNotHasKey('clinic_id', $row);
        self::assertArrayHasKey('full_name', $row);

        // Search results must not carry national_id / address (CLAUDE.md rule 2).
        self::assertArrayNotHasKey('national_id', $row);
        self::assertArrayNotHasKey('address', $row);
    }

    // ---------------------------------------------------------------------
    // Patch flaw C: injection through keyword or status
    // ---------------------------------------------------------------------

    public function testGeneratedSqlContainsPlaceholdersNotUserInput(): void
    {
        $keyword = "Chua') OR ('1'='1";
        $status  = "pending' OR '1'='1";

        $manager = new PatientManager(self::TENANT_SUNRISE);
        $manager->searchPatients($keyword, $status);

        $sql = (string) $manager->getLastQuery();

        self::assertStringNotContainsString('Chua', $sql, 'Keyword must be bound, not interpolated');
        self::assertStringNotContainsString("'1'='1", $sql, 'User input must be bound, not interpolated');
        self::assertStringContainsString(':status', $sql);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function groupBreakoutKeywordProvider(): array
    {
        return [
            'close OR group then OR true' => ["Chua') OR ('1'='1"],
            'close group, comment rest'   => ["x') OR 1=1 -- "],
            'tenant override in group'    => ["x') OR tenant_id = 2 OR ('x'='x"],
            'stacked query'               => ["x'); DELETE FROM patients; -- "],
        ];
    }

    #[DataProvider('groupBreakoutKeywordProvider')]
    public function testKeywordCannotBreakOutOfParenthesisedGroup(string $keyword): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients($keyword);

        self::assertSame([], $results, 'Hostile keyword must be treated as literal text');

        // Stacked statements must not have executed: both tenants still have all seed patients.
        self::assertSame(
            self::HARBOR_MRNS,
            $this->sortedMrns((new PatientManager(self::TENANT_HARBOR))->searchPatients())
        );
    }

    public function testHostileStatusMatchesNothing(): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('', "x' OR tenant_id = 2 OR 'x'='x");

        self::assertSame([], $results);
    }

    // ---------------------------------------------------------------------
    // Legacy BUG 2 / patch flaw D: status comparison
    // ---------------------------------------------------------------------

    /**
     * On PHP 5.6 `'pending' != 0` was false, so every non-numeric status skipped the filter.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function nonNumericStatusProvider(): array
    {
        return [
            'pending'  => ['pending', ['MRN-1003']],
            'active'   => ['active', ['MRN-1001', 'MRN-1002']],
            'inactive' => ['inactive', ['MRN-1004']],
        ];
    }

    /**
     * @param list<string> $expectedMrns
     */
    #[DataProvider('nonNumericStatusProvider')]
    public function testNonNumericStatusIsNeverTreatedAsAllStatuses(string $status, array $expectedMrns): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('', $status);

        self::assertSame($expectedMrns, $this->sortedMrns($results));
        self::assertNotSame(self::SUNRISE_MRNS, $this->sortedMrns($results), 'Legacy BUG 2: filter skipped');
    }

    /**
     * Ticket: '' and '0' (legacy bookmarks) mean "all statuses". null covers an absent $_GET key.
     *
     * @return array<string, array{?string}>
     */
    public static function allStatusesProvider(): array
    {
        return [
            "'' (default)"                => [''],
            "'0' legacy bookmark (flaw D)" => ['0'],
            'null (absent query param)'   => [null],
        ];
    }

    #[DataProvider('allStatusesProvider')]
    public function testLegacyAllStatusValuesReturnEveryOwnPatient(?string $status): void
    {
        $manager = new PatientManager(self::TENANT_SUNRISE);
        $results = $manager->searchPatients('', $status);

        self::assertSame(self::SUNRISE_MRNS, $this->sortedMrns($results));
        self::assertStringNotContainsString(':status', (string) $manager->getLastQuery());
    }

    public function testNullKeywordBehavesLikeEmptyKeyword(): void
    {
        $manager = new PatientManager(self::TENANT_SUNRISE);

        self::assertSame(
            array_column($manager->searchPatients(''), 'mrn'),
            array_column($manager->searchPatients(null), 'mrn')
        );
    }

    // ---------------------------------------------------------------------
    // Patch flaw E: ordering
    // ---------------------------------------------------------------------

    public function testResultsKeepLastNameFirstNameOrdering(): void
    {
        $manager = new PatientManager(self::TENANT_SUNRISE);
        $results = $manager->searchPatients();

        self::assertSame(['MRN-1001', 'MRN-1003', 'MRN-1002', 'MRN-1004'], array_column($results, 'mrn')); // Chua, Koh, Nadia, Wong
        self::assertStringContainsString('ORDER BY last_name ASC, first_name ASC', (string) $manager->getLastQuery());
        self::assertStringNotContainsString('created_at', (string) $manager->getLastQuery(), 'Patch flaw E');
    }

    // ---------------------------------------------------------------------
    // Patch flaw F: LIKE wildcards in the keyword are literals
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function likeWildcardProvider(): array
    {
        return [
            'percent'     => ['%'],
            'underscore'  => ['_'],
            'double pct'  => ['%%'],
            'backslash'   => ['\\'],
        ];
    }

    #[DataProvider('likeWildcardProvider')]
    public function testLikeWildcardsDoNotMatchEveryPatient(string $keyword): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients($keyword);

        self::assertSame([], $results, 'No seed name contains this character; wildcard must be escaped');
    }

    public function testPartialNameStillMatchesAfterEscaping(): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('hu'); // c-HU-a

        self::assertSame(['MRN-1001'], $this->sortedMrns($results));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function sortedMrns(array $rows): array
    {
        $mrns = array_map(static fn (array $row): string => (string) $row['mrn'], $rows);
        sort($mrns);

        return $mrns;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function assertAllRowsBelongTo(int $tenantId, array $rows): void
    {
        foreach ($rows as $row) {
            self::assertArrayHasKey('tenant_id', $row);
            self::assertSame(
                $tenantId,
                (int) $row['tenant_id'],
                sprintf('Tenant leak: %s returned to tenant %d', (string) ($row['mrn'] ?? '?'), $tenantId)
            );
        }
    }
}
