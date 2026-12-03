<?php

declare(strict_types=1);

namespace MedCare\Tests;

use MedCare\Tests\Support\TestDatabase;
use PatientManager;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for PatientManager search (Ticket MED-101) and patient registration.
 *
 * Runs against an ISOLATED database (DB_NAME_TEST, default "<DB_NAME_MIGRRATE>_test") rebuilt
 * from database/schema_php8_tables.sql + database/seed_php8_tables.sql. See tests/bootstrap.php.
 *
 * Public contract under test (unchanged from legacy so callers in public/ keep working):
 *   new PatientManager(int $tenantId)
 *   searchPatients(string $keyword = '', string $status = ''): list<array>
 *   getPatientById(int $id): ?array
 *   createPatient(array $data): array{id: int}|array{error: string}
 *
 * PII rule (CLAUDE.md #2): only fictional seed / synthetic data is used, and PII assertions
 * use assertFalse(str_contains(...)) so a failure never echoes log contents.
 */
#[CoversClass(PatientManager::class)]
#[Group('integration')]
#[Group('MED-101')]
final class PatientSearchRegistrationTest extends TestCase
{
    private const TENANT_SUNRISE = 1;
    private const TENANT_HARBOR  = 2;

    /** Prefix for MRNs created by these tests; cleaned up before and after every test. */
    private const TEST_MRN_PREFIX = 'TST-';

    private const SYNTHETIC_NATIONAL_ID = 'T0000000Z';
    private const SYNTHETIC_ADDRESS     = '1 Synthetic Test Lane, #00-00';

    private static PDO $db;

    public static function setUpBeforeClass(): void
    {
        try {
            self::$db = TestDatabase::connection();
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

    protected function setUp(): void
    {
        $this->deleteTestPatients();
    }

    protected function tearDown(): void
    {
        $this->deleteTestPatients();
    }

    // ---------------------------------------------------------------------
    // MED-101: tenant isolation on keyword search
    // ---------------------------------------------------------------------

    public function testSearchChuaAsSunriseReturnsOnlyOwnPatient(): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('Chua');

        self::assertCount(1, $results, 'MED-101 AC: "Chua" as tenant 1 must return exactly 1 row');
        self::assertSame('MRN-1001', $results[0]['mrn']);
        self::assertSame(self::TENANT_SUNRISE, (int) $results[0]['tenant_id']);
    }

    /**
     * @return array<string, array{int, string, list<string>}>
     */
    public static function crossTenantKeywordProvider(): array
    {
        return [
            'Sunrise "Chua" excludes Harbor Liam Chua' => [self::TENANT_SUNRISE, 'Chua', ['MRN-1001']],
            'Harbor "Chua" excludes Sunrise Daniel'    => [self::TENANT_HARBOR, 'Chua', ['MRN-2001']],
            'Sunrise cannot find Harbor MRN'           => [self::TENANT_SUNRISE, 'MRN-2001', []],
            'Harbor cannot find Sunrise MRN'           => [self::TENANT_HARBOR, 'MRN-1001', []],
            'Sunrise cannot find Harbor first name'    => [self::TENANT_SUNRISE, 'Farah', []],
            'Harbor cannot find Sunrise first name'    => [self::TENANT_HARBOR, 'Raymond', []],
            'Sunrise finds own patient by MRN'         => [self::TENANT_SUNRISE, 'MRN-1003', ['MRN-1003']],
        ];
    }

    /**
     * @param list<string> $expectedMrns
     */
    #[DataProvider('crossTenantKeywordProvider')]
    public function testKeywordSearchNeverCrossesTenantBoundary(int $tenantId, string $keyword, array $expectedMrns): void
    {
        $results = (new PatientManager($tenantId))->searchPatients($keyword);

        self::assertSame($expectedMrns, $this->sortedMrns($results));
        $this->assertAllRowsBelongTo($tenantId, $results);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function broadKeywordProvider(): array
    {
        return [
            'single letter matches many names' => ['a'],
            'MRN prefix'                       => ['MRN'],
            'empty keyword'                    => [''],
        ];
    }

    #[DataProvider('broadKeywordProvider')]
    public function testBroadKeywordsReturnOnlyCurrentTenantRows(string $keyword): void
    {
        foreach ([self::TENANT_SUNRISE, self::TENANT_HARBOR] as $tenantId) {
            $results = (new PatientManager($tenantId))->searchPatients($keyword);
            $this->assertAllRowsBelongTo($tenantId, $results);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function injectionKeywordProvider(): array
    {
        return [
            'classic OR 1=1'          => ["' OR '1'='1"],
            'tenant override attempt' => ["%' OR tenant_id = 2 OR '%' = '"],
            'comment truncation'      => ["Chua' -- "],
            'union attempt'           => ["x' UNION SELECT * FROM patients -- "],
        ];
    }

    #[DataProvider('injectionKeywordProvider')]
    public function testInjectionStyleKeywordsDoNotLeakOtherTenants(string $keyword): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients($keyword);

        $this->assertAllRowsBelongTo(self::TENANT_SUNRISE, $results);
    }

    public function testGetPatientByIdDoesNotReturnOtherTenantsPatient(): void
    {
        $harborPatientId = $this->patientIdByMrn(self::TENANT_HARBOR, 'MRN-2001');

        self::assertNull((new PatientManager(self::TENANT_SUNRISE))->getPatientById($harborPatientId));

        $own = (new PatientManager(self::TENANT_HARBOR))->getPatientById($harborPatientId);
        self::assertIsArray($own);
        self::assertSame('MRN-2001', $own['mrn']);
    }

    // ---------------------------------------------------------------------
    // MED-101: status filter (PHP 5.6 vs 8.x loose comparison)
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{int, string, list<string>}>
     */
    public static function statusFilterProvider(): array
    {
        return [
            'Sunrise pending (MED-101 AC)' => [self::TENANT_SUNRISE, 'pending', ['MRN-1003']],
            'Sunrise active'               => [self::TENANT_SUNRISE, 'active', ['MRN-1001', 'MRN-1002']],
            'Sunrise inactive'             => [self::TENANT_SUNRISE, 'inactive', ['MRN-1004']],
            'Sunrise archived (none)'      => [self::TENANT_SUNRISE, 'archived', []],
            'Harbor pending'               => [self::TENANT_HARBOR, 'pending', ['MRN-2002']],
            'Harbor active'                => [self::TENANT_HARBOR, 'active', ['MRN-2001']],
        ];
    }

    /**
     * @param list<string> $expectedMrns
     */
    #[DataProvider('statusFilterProvider')]
    public function testStatusFilterReturnsOnlyMatchingStatusForTenant(int $tenantId, string $status, array $expectedMrns): void
    {
        $results = (new PatientManager($tenantId))->searchPatients('', $status);

        self::assertSame($expectedMrns, $this->sortedMrns($results));
        foreach ($results as $row) {
            self::assertSame($status, $row['status']);
        }
        $this->assertAllRowsBelongTo($tenantId, $results);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function legacyAllStatusesProvider(): array
    {
        return [
            'empty string (default)' => [''],
            "'0' from legacy bookmarks" => ['0'],
        ];
    }

    #[DataProvider('legacyAllStatusesProvider')]
    public function testLegacyAllStatusValuesReturnEveryStatusForTenant(string $status): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('', $status);

        self::assertSame(['MRN-1001', 'MRN-1002', 'MRN-1003', 'MRN-1004'], $this->sortedMrns($results));
        $this->assertAllRowsBelongTo(self::TENANT_SUNRISE, $results);
    }

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function keywordAndStatusProvider(): array
    {
        return [
            'Chua + pending (Daniel is active)' => ['Chua', 'pending', []],
            'Koh + pending'                     => ['Koh', 'pending', ['MRN-1003']],
            'Chua + active'                     => ['Chua', 'active', ['MRN-1001']],
        ];
    }

    /**
     * @param list<string> $expectedMrns
     */
    #[DataProvider('keywordAndStatusProvider')]
    public function testKeywordAndStatusFiltersCombineWithAnd(string $keyword, string $status, array $expectedMrns): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients($keyword, $status);

        self::assertSame($expectedMrns, $this->sortedMrns($results));
    }

    public function testInjectionInStatusFilterMatchesNothing(): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients('', "pending' OR '1'='1");

        self::assertSame([], $results);
    }

    public function testResultsAreOrderedByLastNameThenFirstNameWithFullName(): void
    {
        $results = (new PatientManager(self::TENANT_SUNRISE))->searchPatients();

        self::assertSame(
            ['MRN-1001', 'MRN-1003', 'MRN-1002', 'MRN-1004'], // Chua, Koh, Nadia, Wong
            array_column($results, 'mrn')
        );
        self::assertSame('Daniel Chua', $results[0]['full_name']);
    }

    // ---------------------------------------------------------------------
    // Patient registration (createPatient)
    // ---------------------------------------------------------------------

    public function testRegistrationPersistsPatientUnderConstructorTenant(): void
    {
        // A tenant_id smuggled into the payload must be ignored.
        $result = (new PatientManager(self::TENANT_SUNRISE))->createPatient(
            $this->registrationPayload(['tenant_id' => self::TENANT_HARBOR])
        );

        self::assertArrayNotHasKey('error', $result);
        self::assertArrayHasKey('id', $result);
        self::assertGreaterThan(0, (int) $result['id']);

        $row = $this->fetchPatientRow((int) $result['id']);
        self::assertNotNull($row);
        self::assertSame(self::TENANT_SUNRISE, (int) $row['tenant_id']);
        self::assertSame('TST-0001', $row['mrn']);
        self::assertSame('active', $row['status']);
    }

    public function testRegisteredPatientIsSearchableOnlyByOwnTenant(): void
    {
        (new PatientManager(self::TENANT_SUNRISE))->createPatient(
            $this->registrationPayload(['last_name' => 'Isolationcheck'])
        );

        self::assertSame(
            ['TST-0001'],
            $this->sortedMrns((new PatientManager(self::TENANT_SUNRISE))->searchPatients('Isolationcheck'))
        );
        self::assertSame([], (new PatientManager(self::TENANT_HARBOR))->searchPatients('Isolationcheck'));
    }

    public function testRegistrationTrimsInputAndStoresApostrophesLiterally(): void
    {
        $result = (new PatientManager(self::TENANT_SUNRISE))->createPatient(
            $this->registrationPayload(['first_name' => '  Sean  ', 'last_name' => "O'Brien"])
        );

        self::assertArrayHasKey('id', $result);
        $row = $this->fetchPatientRow((int) $result['id']);
        self::assertNotNull($row);
        self::assertSame('Sean', $row['first_name']);
        self::assertSame("O'Brien", $row['last_name']);

        self::assertSame(
            ['TST-0001'],
            $this->sortedMrns((new PatientManager(self::TENANT_SUNRISE))->searchPatients("O'Brien"))
        );
    }

    public function testRegistrationWithEmptyDobStoresNullNotZeroDate(): void
    {
        // PHP 8 schema is strict-mode safe: dob DATE DEFAULT NULL (no '0000-00-00').
        $result = (new PatientManager(self::TENANT_SUNRISE))->createPatient(
            $this->registrationPayload(['dob' => ''])
        );

        self::assertArrayHasKey('id', $result);
        $row = $this->fetchPatientRow((int) $result['id']);
        self::assertNotNull($row);
        self::assertNull($row['dob']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEmailProvider(): array
    {
        return [
            'missing @'      => ['test.registrant.example.test'],
            'missing domain' => ['test@'],
            'missing TLD'    => ['test@example'],
            'contains space' => ['test user@example.test'],
        ];
    }

    #[DataProvider('invalidEmailProvider')]
    public function testRegistrationRejectsInvalidEmail(string $email): void
    {
        $result = (new PatientManager(self::TENANT_SUNRISE))->createPatient(
            $this->registrationPayload(['email' => $email])
        );

        self::assertSame(['error' => 'Invalid email format'], $result);
        self::assertSame(0, $this->countTestPatients());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPhoneProvider(): array
    {
        return [
            'too short'      => ['12345'],
            'letters'        => ['+65-ABCD-0101'],
            'too long'       => ['+65-8000-0101-0000-0000'],
            'contains space' => ['+65 8000 0101'],
        ];
    }

    #[DataProvider('invalidPhoneProvider')]
    public function testRegistrationRejectsInvalidPhone(string $phone): void
    {
        $result = (new PatientManager(self::TENANT_SUNRISE))->createPatient(
            $this->registrationPayload(['phone' => $phone])
        );

        self::assertSame(['error' => 'Invalid phone format'], $result);
        self::assertSame(0, $this->countTestPatients());
    }

    public function testRegistrationAcceptsEmptyOptionalContactFields(): void
    {
        $result = (new PatientManager(self::TENANT_SUNRISE))->createPatient(
            $this->registrationPayload(['email' => '', 'phone' => ''])
        );

        self::assertArrayHasKey('id', $result);
    }

    public function testDuplicateMrnIsRejectedWithinTenantButAllowedAcrossTenants(): void
    {
        $sunrise = new PatientManager(self::TENANT_SUNRISE);

        self::assertArrayHasKey('id', $sunrise->createPatient($this->registrationPayload()));

        // uq_tenant_mrn (tenant_id, mrn): same MRN in same tenant must fail cleanly (no exception leak).
        $duplicate = $sunrise->createPatient($this->registrationPayload(['first_name' => 'Duplicate']));
        self::assertArrayHasKey('error', $duplicate);
        self::assertArrayNotHasKey('id', $duplicate);

        // Same MRN in another tenant is legitimate.
        $other = (new PatientManager(self::TENANT_HARBOR))->createPatient($this->registrationPayload());
        self::assertArrayHasKey('id', $other);

        self::assertSame(2, $this->countTestPatients());
    }

    /**
     * CLAUDE.md rule #2 / Module 2: the registration log entry must not contain raw PII.
     */
    public function testRegistrationDoesNotWriteRawPiiToApplicationLog(): void
    {
        $manager = new PatientManager(self::TENANT_SUNRISE);
        self::assertTrue(defined('LOG_FILE'), 'LOG_FILE must be defined by config/config.php');

        clearstatcache(true, LOG_FILE);
        $offset = is_file(LOG_FILE) ? (int) filesize(LOG_FILE) : 0;

        $result = $manager->createPatient($this->registrationPayload());
        self::assertArrayHasKey('id', $result);

        clearstatcache(true, LOG_FILE);
        $appended = is_file(LOG_FILE) ? (string) file_get_contents(LOG_FILE, false, null, $offset) : '';

        // assertFalse(str_contains()) on purpose: never echo log contents in failure output.
        self::assertFalse(str_contains($appended, self::SYNTHETIC_NATIONAL_ID), 'Log contains raw national_id (value withheld).');
        self::assertFalse(str_contains($appended, self::SYNTHETIC_ADDRESS), 'Log contains raw address (value withheld).');
        self::assertFalse(str_contains($appended, 'test.registrant@example.test'), 'Log contains raw email (value withheld).');
        self::assertFalse(str_contains($appended, '+65-8000-0999'), 'Log contains raw phone (value withheld).');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Synthetic, clearly fake registration data.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function registrationPayload(array $overrides = []): array
    {
        return array_merge([
            'mrn'                 => self::TEST_MRN_PREFIX . '0001',
            'first_name'          => 'Test',
            'last_name'           => 'Registrant',
            'dob'                 => '1990-01-01',
            'gender'              => 'O',
            'national_id'         => self::SYNTHETIC_NATIONAL_ID,
            'phone'               => '+65-8000-0999',
            'email'               => 'test.registrant@example.test',
            'address'             => self::SYNTHETIC_ADDRESS,
            'insurance_provider'  => '',
            'insurance_policy_no' => '',
        ], $overrides);
    }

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

    private function patientIdByMrn(int $tenantId, string $mrn): int
    {
        $stmt = self::$db->prepare('SELECT id FROM patients WHERE tenant_id = :tenant_id AND mrn = :mrn');
        $stmt->execute(['tenant_id' => $tenantId, 'mrn' => $mrn]);
        $id = $stmt->fetchColumn();
        self::assertNotFalse($id, sprintf('Seed patient %s missing for tenant %d', $mrn, $tenantId));

        return (int) $id;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchPatientRow(int $id): ?array
    {
        $stmt = self::$db->prepare(
            'SELECT id, tenant_id, mrn, first_name, last_name, dob, status FROM patients WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    private function countTestPatients(): int
    {
        $stmt = self::$db->prepare('SELECT COUNT(*) FROM patients WHERE mrn LIKE :prefix');
        $stmt->execute(['prefix' => self::TEST_MRN_PREFIX . '%']);

        return (int) $stmt->fetchColumn();
    }

    private function deleteTestPatients(): void
    {
        if (!isset(self::$db)) {
            return;
        }
        $stmt = self::$db->prepare('DELETE FROM patients WHERE mrn LIKE :prefix');
        $stmt->execute(['prefix' => self::TEST_MRN_PREFIX . '%']);
    }
}
