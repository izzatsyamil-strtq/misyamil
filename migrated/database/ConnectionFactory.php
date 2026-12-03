<?php

declare(strict_types=1);

/**
 * MedCare CRM - Connection factory / connectivity check (PHP 8.3 / PDO).
 *
 * Loads DB_* settings from migrated/.env into the process environment, then
 * hands off to config/db.php so the connection is built exactly the way the
 * application builds it (same DSN, utf8mb4, ERRMODE_EXCEPTION,
 * EMULATE_PREPARES=false, sql_mode init command).
 *
 * Why .env must load first: config/config.php does
 *   define('DB_HOST', getenv('DB_HOST'));
 * at include time, so the environment has to be populated BEFORE config.php
 * (pulled in by db.php) is required. Values already present in the real
 * environment win over .env.
 *
 * Usage from code:
 *   require_once __DIR__ . '/../database/ConnectionFactory.php';
 *   $pdo = ConnectionFactory::create();
 *
 * Usage from CLI (connectivity test):
 *   php database/ConnectionFactory.php
 *
 * The test never prints DB_PASS or driver error messages (they can contain
 * user@host details); only SQLSTATE / driver codes are shown.
 */
final class ConnectionFactory
{
    private const REQUIRED_KEYS = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'];

    private static bool $bootstrapped = false;

    /**
     * Load .env (if present) and include config/db.php exactly once.
     */
    public static function bootstrap(?string $envFile = null): void
    {
        if (self::$bootstrapped) {
            return;
        }

        $envFile ??= dirname(__DIR__) . '/.env';

        if (defined('DB_HOST')) {
            // config.php was already included elsewhere; constants are frozen.
            error_log('[ConnectionFactory] DB_* constants already defined; .env not applied.');
        } elseif (is_file($envFile)) {
            self::loadEnv($envFile);
        }

        require_once dirname(__DIR__) . '/config/db.php';

        self::$bootstrapped = true;
    }

    /**
     * Return the shared application PDO connection (see db_connect()).
     *
     * @throws RuntimeException when configuration is missing or connecting fails.
     */
    public static function create(?string $envFile = null): PDO
    {
        self::bootstrap($envFile);

        return db_connect();
    }

    /**
     * Open the connection and run a harmless read-only probe.
     *
     * @return array{
     *     ok: bool,
     *     host: string,
     *     port: string,
     *     database: string,
     *     user: string,
     *     server_version?: string,
     *     current_database?: string,
     *     current_user?: string,
     *     emulate_prepares?: bool,
     *     error?: string,
     *     sqlstate?: string,
     *     driver_code?: string
     * }
     */
    public static function test(?string $envFile = null): array
    {
        $result = [
            'ok'       => false,
            'host'     => '',
            'port'     => '',
            'database' => '',
            'user'     => '',
        ];

        try {
            self::bootstrap($envFile);
        } catch (Throwable $e) {
            $result['error'] = 'Bootstrap failed: ' . $e->getMessage();

            return $result;
        }

        $result['host']     = (string) (DB_HOST ?: '');
        $result['port']     = (string) (DB_PORT ?: '3306');
        $result['database'] = (string) (DB_NAME ?: '');
        $result['user']     = (string) (DB_USER ?: '');

        $missing = array_values(array_filter(
            self::REQUIRED_KEYS,
            static fn (string $key): bool => (string) (constant($key) ?: '') === ''
        ));

        if ($missing !== []) {
            $result['error'] = 'Missing configuration: ' . implode(', ', $missing);

            return $result;
        }

        try {
            $pdo = db_connect();

            $row = db_fetch_one(
                'SELECT VERSION() AS server_version, DATABASE() AS current_database, CURRENT_USER() AS current_user'
            ) ?? [];

            $result['ok']               = true;
            $result['server_version']   = (string) ($row['server_version'] ?? '');
            $result['current_database'] = (string) ($row['current_database'] ?? '');
            $result['current_user']     = (string) ($row['current_user'] ?? '');
            $result['emulate_prepares'] = (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
        } catch (Throwable $e) {
            // db_connect() wraps PDOException in RuntimeException; report codes only.
            $pdoException = $e instanceof PDOException ? $e : $e->getPrevious();

            $result['error'] = $e instanceof PDOException ? 'Probe query failed.' : $e->getMessage();

            if ($pdoException instanceof PDOException) {
                $result['sqlstate']    = (string) $pdoException->getCode();
                $result['driver_code'] = (string) ($pdoException->errorInfo[1] ?? 'n/a');
            }
        }

        return $result;
    }

    /**
     * Minimal .env parser: KEY=VALUE, optional single/double quotes,
     * "#" comments on their own line or after an unquoted value.
     * Existing environment variables are never overwritten.
     */
    public static function loadEnv(string $path): void
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            throw new RuntimeException('Unable to read env file.');
        }

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }

            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }

            $key   = trim(substr($line, 0, $eq));
            $value = trim(substr($line, $eq + 1));

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
                continue;
            }

            $first = $value[0] ?? '';
            if (($first === '"' || $first === "'") && ($end = strpos($value, $first, 1)) !== false) {
                // Quoted: keep everything inside the quotes verbatim (passwords may contain '#').
                $value = substr($value, 1, $end - 1);
            } else {
                // Unquoted: strip trailing " # comment".
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }

            if (getenv($key) !== false) {
                continue;
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}

/* ------------------------------------------------------------------------
 * CLI entry point: `php database/ConnectionFactory.php`
 * Runs only when this file is executed directly, not when it is required.
 * --------------------------------------------------------------------- */
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $r = ConnectionFactory::test();

    fwrite(STDOUT, "MedCare DB connection test\n");
    fwrite(STDOUT, sprintf("  Host     : %s:%s\n", $r['host'], $r['port']));
    fwrite(STDOUT, sprintf("  Database : %s\n", $r['database']));
    fwrite(STDOUT, sprintf("  User     : %s\n", $r['user']));

    if ($r['ok']) {
        fwrite(STDOUT, "  Status   : OK\n");
        fwrite(STDOUT, sprintf("  Server   : %s\n", $r['server_version'] ?? ''));
        fwrite(STDOUT, sprintf("  DATABASE(): %s\n", $r['current_database'] ?? ''));
        fwrite(STDOUT, sprintf("  CURRENT_USER(): %s\n", $r['current_user'] ?? ''));
        fwrite(STDOUT, sprintf("  EMULATE_PREPARES: %s\n", !empty($r['emulate_prepares']) ? 'true' : 'false'));
        exit(0);
    }

    fwrite(STDERR, "  Status   : FAILED\n");
    fwrite(STDERR, sprintf("  Error    : %s\n", $r['error'] ?? 'unknown'));
    if (isset($r['sqlstate'])) {
        fwrite(STDERR, sprintf("  SQLSTATE : %s (driver code %s)\n", $r['sqlstate'], $r['driver_code'] ?? 'n/a'));
    }
    exit(1);
}
