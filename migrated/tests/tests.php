<?php

declare(strict_types=1);

/**
 * MedCare CRM - Pre-launch test gate (PHP 8.3).
 *
 * Runs BEFORE Apache starts (see docker/Dockerfile.php83 CMD). If any step fails the
 * script exits non-zero, the container stops, and the application never goes live.
 *
 *   php tests/tests.php          run the gate
 *   php tests/tests.php --help   show usage
 *
 * Steps (all must pass, executed in order, first failure stops the gate):
 *   1. Runtime      PHP ^8.3 + extensions required by composer.json
 *                   (json, openssl, pdo, pdo_mysql) + Composer dev dependencies installed.
 *   2. Test files   Every file in GATE_TEST_FILES exists, is non-empty and declares a test
 *                   class. An empty/placeholder test file fails the gate (fail closed).
 *   3. Database     database/ConnectionFactory.php::test() opens the APPLICATION connection
 *                   exactly as config/db.php builds it (PDO, utf8mb4, ERRMODE_EXCEPTION,
 *                   EMULATE_PREPARES=false) and runs a read-only probe.
 *   4. PHPUnit      vendor/bin/phpunit with phpunit.xml.dist (bootstrap, failOnRisky,
 *                   failOnWarning) on GATE_TEST_FILES, in a separate process.
 *                   tests/bootstrap.php points DB_NAME at the isolated *_test database, so
 *                   integration tests never touch the legacy or the live migration DB.
 *
 * Gate policy:
 *   - Skipped tests FAIL the gate (--fail-on-skipped). PatientSearch* integration tests
 *     skip when the isolated test DB is unreachable; going live with MED-101 tenant
 *     isolation unverified is not acceptable (CLAUDE.md rule 1).
 *   - Incomplete tests do NOT fail the gate. BaselineInvoiceHelperTest marks the MED-103
 *     seed-invoice comparison incomplete on purpose until Finance answers the GST question.
 *   - There is deliberately no "skip tests" switch.
 *
 * Compliance (CLAUDE.md rule 2): this script never prints DB_PASS, DSNs, driver error
 * messages or test data. Only SQLSTATE / driver codes are shown on DB failure.
 * Test fixtures are fictional seed / synthetic data only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

final class PreLaunchTestGate
{
    private const MIN_PHP_VERSION = '8.3.0';

    /** composer.json "require" ext-* entries. */
    private const REQUIRED_EXTENSIONS = ['json', 'openssl', 'pdo', 'pdo_mysql'];

    /**
     * Test files executed by the gate (relative to the project root).
     * Add new test files here so they run before every launch.
     */
    private const GATE_TEST_FILES = [
        'tests/BaselineInvoiceHelperTest.php',   // unit:        MED-103 invoice math baseline
        'tests/CircuitBreakerTest.php',          // unit:        dependency circuit breaker state machine
        'tests/PatientSearchRegressionTest.php', // integration: MED-101 tenant isolation regression
    ];

    private const PHPUNIT_CONFIG = 'phpunit.xml.dist';

    private readonly string $root;

    /** Environment captured before ConnectionFactory mutates it with putenv(). */
    private readonly array $initialEnv;

    public function __construct()
    {
        $this->root       = dirname(__DIR__);
        $this->initialEnv = getenv();
    }

    public function run(): int
    {
        $this->line('MedCare CRM pre-launch test gate');
        $this->line(sprintf('  Project root : %s', $this->root));
        $this->line(sprintf('  PHP          : %s (%s)', PHP_VERSION, PHP_BINARY));
        $this->line('');

        $steps = [
            '1/4 Runtime'    => fn (): bool => $this->checkRuntime(),
            '2/4 Test files' => fn (): bool => $this->checkTestFiles(),
            '3/4 Database'   => fn (): bool => $this->checkDatabase(),
            '4/4 PHPUnit'    => fn (): bool => $this->runPhpUnit(),
        ];

        foreach ($steps as $label => $step) {
            $this->line(sprintf('[%s]', $label));

            try {
                $passed = $step();
            } catch (Throwable $e) {
                // Class name only: exception messages may carry connection details.
                $this->error(sprintf('  Unexpected %s in step.', $e::class));
                $passed = false;
            }

            if (!$passed) {
                $this->error('');
                $this->error(sprintf('GATE FAILED at step "%s". The application will NOT be started.', $label));

                return 1;
            }

            $this->line('  -> OK');
            $this->line('');
        }

        $this->line('GATE PASSED. All pre-launch checks succeeded.');

        return 0;
    }

    // ---------------------------------------------------------------------
    // Step 1: runtime
    // ---------------------------------------------------------------------

    private function checkRuntime(): bool
    {
        $ok = true;

        if (version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '<')) {
            $this->error(sprintf('  PHP %s or newer required (composer.json "php": "^8.3").', self::MIN_PHP_VERSION));
            $ok = false;
        }

        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            if (!extension_loaded($ext)) {
                $this->error(sprintf('  Missing PHP extension: ext-%s', $ext));
                $ok = false;
            }
        }

        foreach (['vendor/autoload.php', 'vendor/bin/phpunit', self::PHPUNIT_CONFIG, 'tests/bootstrap.php'] as $path) {
            if (!is_file($this->path($path))) {
                $this->error(sprintf('  Missing %s (run `composer install` with dev dependencies).', $path));
                $ok = false;
            }
        }

        return $ok;
    }

    // ---------------------------------------------------------------------
    // Step 2: test files
    // ---------------------------------------------------------------------

    private function checkTestFiles(): bool
    {
        $ok = true;

        foreach (self::GATE_TEST_FILES as $file) {
            $path = $this->path($file);

            if (!is_file($path) || !is_readable($path)) {
                $this->error(sprintf('  %s: not found or not readable.', $file));
                $ok = false;
                continue;
            }

            $source = (string) file_get_contents($path);

            if (trim($source) === '') {
                $this->error(sprintf('  %s: file is EMPTY - no tests would run. Implement it before going live.', $file));
                $ok = false;
                continue;
            }

            if (!$this->declaresTestCaseClass($source)) {
                $this->error(sprintf('  %s: no PHPUnit TestCase class found.', $file));
                $ok = false;
                continue;
            }

            $this->line(sprintf('  %s: found', $file));
        }

        return $ok;
    }

    /**
     * Token-based check (ignores "class" inside comments/strings) for
     * `class X extends TestCase` / `extends \PHPUnit\Framework\TestCase`.
     */
    private function declaresTestCaseClass(string $source): bool
    {
        try {
            $tokens = token_get_all($source, TOKEN_PARSE);
        } catch (ParseError) {
            $this->error('  Parse error in test file.');

            return false;
        }

        $significant = array_values(array_filter(
            $tokens,
            static fn (array|string $t): bool => !is_array($t)
                || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        foreach ($significant as $i => $token) {
            if (!is_array($token) || $token[0] !== T_CLASS) {
                continue;
            }

            $extends = $significant[$i + 2] ?? null;
            $parent  = $significant[$i + 3] ?? null;

            if (is_array($extends) && $extends[0] === T_EXTENDS && is_array($parent)) {
                $name = ltrim((string) $parent[1], '\\');
                if ($name === 'TestCase' || $name === 'PHPUnit\\Framework\\TestCase') {
                    return true;
                }
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // Step 3: database connectivity (application connection)
    // ---------------------------------------------------------------------

    private function checkDatabase(): bool
    {
        require_once $this->path('database/ConnectionFactory.php');

        $r = ConnectionFactory::test();

        $this->line(sprintf('  Host     : %s:%s', $r['host'], $r['port']));
        $this->line(sprintf('  Database : %s', $r['database']));

        if (!$r['ok']) {
            $this->error(sprintf('  Error    : %s', $r['error'] ?? 'unknown'));
            if (isset($r['sqlstate'])) {
                $this->error(sprintf('  SQLSTATE : %s (driver code %s)', $r['sqlstate'], $r['driver_code'] ?? 'n/a'));
            }

            return false;
        }

        $this->line(sprintf('  Server   : %s', $r['server_version'] ?? ''));

        if (!empty($r['emulate_prepares'])) {
            $this->error('  PDO::ATTR_EMULATE_PREPARES must be false (CLAUDE.md rule 3).');

            return false;
        }

        $this->line('  EMULATE_PREPARES: false');

        return true;
    }

    // ---------------------------------------------------------------------
    // Step 4: PHPUnit (separate process)
    // ---------------------------------------------------------------------

    /**
     * Run in a child process: config/config.php defines DB_* constants once per process,
     * and tests/bootstrap.php must be able to point DB_NAME at the isolated test DB.
     */
    private function runPhpUnit(): bool
    {
        $command = [
            PHP_BINARY,
            $this->path('vendor/bin/phpunit'),
            '--configuration', $this->path(self::PHPUNIT_CONFIG),
            '--fail-on-skipped',
            '--fail-on-empty-test-suite',
            '--do-not-cache-result',
            '--colors=auto',
        ];

        foreach (self::GATE_TEST_FILES as $file) {
            $command[] = $this->path($file);
        }

        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR],
            $pipes,
            $this->root,
            $this->initialEnv,
        );

        if (!is_resource($process)) {
            $this->error('  Unable to start PHPUnit.');

            return false;
        }

        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            $this->error(sprintf('  PHPUnit exited with code %d.', $exitCode));

            return false;
        }

        return true;
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function path(string $relative): string
    {
        return $this->root . '/' . $relative;
    }

    private function line(string $message): void
    {
        fwrite(STDOUT, $message . PHP_EOL);
    }

    private function error(string $message): void
    {
        fwrite(STDERR, $message . PHP_EOL);
    }
}

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    fwrite(STDOUT, "Usage: php tests/tests.php\n"
        . "Pre-launch gate: runtime check, test file check, DB connectivity (ConnectionFactory),\n"
        . "then PHPUnit. Exit code 0 = safe to start the application, 1 = do not start.\n");
    exit(0);
}

exit((new PreLaunchTestGate())->run());
