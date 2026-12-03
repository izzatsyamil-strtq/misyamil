<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap for the MedCare PHP 8.3 migration target.
 *
 * - Loads DB settings from migrated/.env (real environment variables win, so Docker/CI can override).
 * - Resolves an ISOLATED test database (DB_NAME_TEST, default "<DB_NAME_MIGRRATE>_test")
 *   and forces the application's DB_NAME to it, so tests never touch the legacy DB or the
 *   shared migration DB.
 * - Credentials are read from the environment only; nothing is hard-coded here.
 */

$projectRoot = dirname(__DIR__);

$setEnv = static function (string $key, string $value): void {
    putenv($key . '=' . $value);
    $_ENV[$key]    = $value;
    $_SERVER[$key] = $value;
};

(static function (string $envFile) use ($setEnv): void {
    if (!is_file($envFile) || !is_readable($envFile)) {
        return;
    }

    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if ($key === '') {
            continue;
        }

        $quote = $value[0] ?? '';
        if (($quote === '"' || $quote === "'") && str_ends_with($value, $quote) && strlen($value) >= 2) {
            $value = substr($value, 1, -1);
        }

        // Real environment (Docker env_file, CI secrets) takes precedence over .env.
        if (getenv($key) === false) {
            $setEnv($key, $value);
        }
    }
})($projectRoot . '/.env');

// .env / docker-compose.yml use the (misspelt) DB_NAME_MIGRRATE key; accept the correct spelling too.
$migrateDb = (string) (getenv('DB_NAME_MIGRATE') ?: getenv('DB_NAME_MIGRRATE') ?: '');

$testDb = getenv('DB_NAME_TEST');
if ($testDb === false || $testDb === '') {
    $testDb = $migrateDb !== '' ? $migrateDb . '_test' : 'medcare_php8_test';
    $setEnv('DB_NAME_TEST', $testDb);
}

// Application code (config/config.php) reads DB_NAME: point it at the isolated test DB.
$setEnv('DB_NAME', $testDb);

// Tests seed rows directly through SQL (bypassing createPatient()/recordPayment()), so a
// Redis cache would serve stale results between tests, and tests must not publish real
// events. Both layers fail open, so the code under test hits MySQL directly.
$setEnv('CACHE_ENABLED', '0');
$setEnv('QUEUE_ENABLED', '0');

// Circuit breaker state must never leak between test runs or from the web app into tests
// (a stale "open" mysql circuit would make integration tests fail fast). Per-process only.
$setEnv('CIRCUIT_BREAKER_STORE', 'memory');

if (is_file($projectRoot . '/vendor/autoload.php')) {
    require_once $projectRoot . '/vendor/autoload.php';
}

// Fallback when running a globally installed PHPUnit without `composer install`.
require_once __DIR__ . '/Support/TestDatabase.php';
