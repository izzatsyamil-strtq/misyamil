<?php

declare(strict_types=1);

namespace MedCare\Tests\Support;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Provisions an isolated, disposable copy of the PHP 8 target database
 * (schema_php8_tables.sql + seed_php8_tables.sql) for integration tests.
 *
 * Safety guards:
 *  - The DB name must match /^[A-Za-z0-9_]+$/ (it is interpolated into DDL).
 *  - The DB name must end in "_test" unless MEDCARE_TEST_ALLOW_RESET=1 is set explicitly,
 *    because reset() DROPS every MedCare table in it.
 */
final class TestDatabase
{
    private const TABLES_DROP_ORDER = [
        'audit_logs',
        'payments',
        'invoices',
        'appointments',
        'patients',
        'users',
        'tenants',
    ];

    private static ?PDO $pdo = null;

    public static function name(): string
    {
        return (string) getenv('DB_NAME_TEST');
    }

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $name = self::name();
        self::assertSafeName($name);

        try {
            self::$pdo = self::connect($name);
        } catch (PDOException $e) {
            // 1049 = Unknown database: try to create it (requires CREATE privilege).
            if ((int) ($e->errorInfo[1] ?? 0) !== 1049) {
                throw $e;
            }
            self::connect(null)->exec(
                'CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
            self::$pdo = self::connect($name);
        }

        return self::$pdo;
    }

    /**
     * Drop all MedCare tables and rebuild them from the PHP 8 schema + seed files.
     */
    public static function reset(): void
    {
        $pdo = self::connection();

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (self::TABLES_DROP_ORDER as $table) {
                $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        $databaseDir = dirname(__DIR__, 2) . '/database';
        self::runSqlFile($pdo, $databaseDir . '/schema_php8_tables.sql');
        self::runSqlFile($pdo, $databaseDir . '/seed_php8_tables.sql');
    }

    private static function connect(?string $dbName): PDO
    {
        $host = (string) getenv('DB_HOST');
        $port = (string) (getenv('DB_PORT') ?: '3306');

        if ($host === '') {
            throw new RuntimeException('DB_HOST is not set (expected in migrated/.env or the environment).');
        }

        $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port);
        if ($dbName !== null) {
            $dsn .= ';dbname=' . $dbName;
        }

        return new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    private static function runSqlFile(PDO $pdo, string $path): void
    {
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException('Cannot read SQL fixture: ' . $path);
        }

        // Strip full-line "--" comments, then split on statement-terminating semicolons
        // (end of line only, so "; " inside seed string literals is preserved).
        $sql        = (string) preg_replace('/^\s*--.*$/m', '', $sql);
        $statements = preg_split('/;\s*(?:\R|$)/', $sql) ?: [];

        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }
    }

    private static function assertSafeName(string $name): void
    {
        if ($name === '' || preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            throw new RuntimeException('DB_NAME_TEST must be a non-empty identifier of [A-Za-z0-9_].');
        }

        if (!str_ends_with($name, '_test') && getenv('MEDCARE_TEST_ALLOW_RESET') !== '1') {
            throw new RuntimeException(sprintf(
                'Refusing to use "%s" for integration tests: reset() drops all tables. '
                . 'Use a DB name ending in "_test", or set MEDCARE_TEST_ALLOW_RESET=1 for a disposable DB.',
                $name
            ));
        }
    }
}
