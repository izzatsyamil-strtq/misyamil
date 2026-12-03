<?php

declare(strict_types=1);

/**
 * MedCare CRM - Database access layer (PHP 8.3 / PDO).
 *
 * Replaces the removed mysql_* extension with a single shared PDO connection.
 * Target: PHP 8.3, MariaDB 12 / MySQL 8 (see composer.json).
 *
 * New code should use parameterised helpers only:
 *   db_execute($sql, $params)   -> PDOStatement (throws PDOException on error)
 *   db_fetch_one($sql, $params) -> ?array
 *   db_fetch_rows($sql, $params)-> array
 *   db_transaction(fn (PDO $pdo) => ...)
 *
 * The legacy signatures (db_query, db_fetch_all, db_escape, db_last_insert_id,
 * db_affected_rows) are kept so existing callers keep working during migration.
 * db_escape() is deprecated: replace string-built SQL with placeholders.
 *
 * Resilience (config/CircuitBreaker.php, circuit "mysql"):
 *  - Connect timeout DB_CONNECT_TIMEOUT (seconds, default 5, clamped 1..60) instead of the
 *    driver default (default_socket_timeout, 60 s), so a dead DB host cannot hold a worker.
 *  - After repeated connect / lost-connection failures the circuit opens and db_connect()
 *    throws CircuitOpenException (a RuntimeException) immediately, without touching the
 *    network. Pages already catch RuntimeException from db_connect() and show a generic error.
 *  - Only connection-class errors count (db_is_connection_error()). Deadlocks, constraint
 *    violations and SQL errors never trip the circuit.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

/**
 * Driver codes that mean "the server is unreachable / the connection is gone":
 * 1040 too many connections, 1053 server shutdown, 2002/2003 can't connect,
 * 2006 server has gone away, 2013 lost connection during query, 2055 lost connection (system error).
 */
const DB_CONNECTION_ERROR_CODES = [1040, 1053, 2002, 2003, 2006, 2013, 2055];

/**
 * Return the shared PDO connection, creating it on first use.
 *
 * @throws RuntimeException when configuration is missing or the connection fails.
 */
function db_connect(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string) (DB_HOST ?: '');
    $name = (string) (DB_NAME ?: '');
    $user = (string) (DB_USER ?: '');
    $pass = (string) (DB_PASS ?: '');
    $port = (string) (DB_PORT ?: '3306');

    if ($host === '' || $name === '' || $user === '') {
        throw new RuntimeException('Database configuration is incomplete (DB_HOST, DB_NAME, DB_USER required).');
    }

    // Accept legacy "host:port" values in DB_HOST.
    if (str_contains($host, ':') && !str_starts_with($host, '[')) {
        [$host, $hostPort] = explode(':', $host, 2);
        if ($hostPort !== '') {
            $port = $hostPort;
        }
    }

    if (!ctype_digit($port)) {
        throw new RuntimeException('DB_PORT must be numeric.');
    }

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, (int) $port, $name);

    $breaker = CircuitBreaker::for('mysql');
    if (!$breaker->allowsRequest()) {
        // Fail fast: the DB was unreachable on recent requests; do not wait for another timeout.
        error_log('[DB ERROR] connect | circuit open; failing fast');
        throw new CircuitOpenException('mysql');
    }

    $options = [
        PDO::ATTR_TIMEOUT            => db_connect_timeout(),
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'",
    ];

    try {
        $pdo = new PDO($dsn, $user, $pass, $options);
    } catch (PDOException $e) {
        // Never echo driver messages to the browser (may expose host/user).
        db_log_error('connect', $e);
        $breaker->recordFailure();
        throw new RuntimeException('Database connection failed.', 0, $e);
    }

    $breaker->recordSuccess();

    return $pdo;
}

/**
 * Connect timeout in whole seconds (PDO::ATTR_TIMEOUT for pdo_mysql), from DB_CONNECT_TIMEOUT.
 */
function db_connect_timeout(): int
{
    $value = trim((string) getenv('DB_CONNECT_TIMEOUT'));

    return ctype_digit($value) ? max(1, min(60, (int) $value)) : 5;
}

/**
 * True when $e means the database is unreachable or the connection dropped (SQLSTATE class
 * 08 or a driver code in DB_CONNECTION_ERROR_CODES). Business errors return false.
 */
function db_is_connection_error(PDOException $e): bool
{
    $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());

    if (str_starts_with($sqlState, '08')) {
        return true;
    }

    return in_array((int) ($e->errorInfo[1] ?? 0), DB_CONNECTION_ERROR_CODES, true);
}

/**
 * Write a DB error to the error log without leaking bound values / PII.
 * Only the SQLSTATE, driver code and (optionally) the SQL template are logged.
 */
function db_log_error(string $context, PDOException $e, ?string $sqlTemplate = null): void
{
    $driverCode = $e->errorInfo[1] ?? 'n/a';
    $message = sprintf('[DB ERROR] %s | SQLSTATE %s | driver code %s', $context, (string) $e->getCode(), (string) $driverCode);

    if ($sqlTemplate !== null) {
        $message .= ' | SQL: ' . $sqlTemplate;
    }

    error_log($message);
}

/**
 * Tracks the row count of the last write so db_affected_rows() keeps working.
 */
function db_last_statement(?PDOStatement $stmt = null): ?PDOStatement
{
    static $last = null;

    if ($stmt !== null) {
        $last = $stmt;
    }

    return $last;
}

/**
 * Prepare and execute a parameterised statement. Throws on failure.
 *
 * @param array<int|string, mixed> $params Positional (?) or named (:name) values.
 */
function db_execute(string $sql, array $params = []): PDOStatement
{
    $pdo = db_connect();

    try {
        $stmt = $pdo->prepare($sql);

        foreach ($params as $key => $value) {
            $param = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
            $type = match (true) {
                is_int($value)  => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default         => PDO::PARAM_STR,
            };
            $stmt->bindValue($param, $value, $type);
        }

        $stmt->execute();
    } catch (PDOException $e) {
        // Server gone away / lost connection counts toward the "mysql" circuit.
        // The exception is rethrown unchanged so callers' existing handling still applies.
        if (db_is_connection_error($e)) {
            CircuitBreaker::for('mysql')->recordFailure();
        }
        throw $e;
    }

    db_last_statement($stmt);

    return $stmt;
}

/**
 * Fetch a single row or null.
 *
 * @param array<int|string, mixed> $params
 * @return array<string, mixed>|null
 */
function db_fetch_one(string $sql, array $params = []): ?array
{
    $row = db_execute($sql, $params)->fetch();

    return $row === false ? null : $row;
}

/**
 * Fetch all rows for a parameterised query.
 *
 * @param array<int|string, mixed> $params
 * @return list<array<string, mixed>>
 */
function db_fetch_rows(string $sql, array $params = []): array
{
    return db_execute($sql, $params)->fetchAll();
}

/**
 * Run $callback inside a transaction. Commits on success, rolls back and
 * rethrows on any Throwable. Use for every multi-table write.
 *
 * @template T
 * @param callable(PDO): T $callback
 * @return T
 */
function db_transaction(callable $callback): mixed
{
    $pdo = db_connect();
    $pdo->beginTransaction();

    try {
        $result = $callback($pdo);
        $pdo->commit();

        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ------------------------------------------------------------------------
 * Legacy-compatible API (kept for existing callers during migration)
 * --------------------------------------------------------------------- */

/**
 * Legacy wrapper: returns PDOStatement on success, false on failure
 * (mirrors mysql_query() so existing `if (!$res)` checks still work).
 * Prefer db_execute() with placeholders in new code.
 *
 * @param array<int|string, mixed> $params
 */
function db_query(string $sql, array $params = []): PDOStatement|false
{
    try {
        return db_execute($sql, $params);
    } catch (PDOException $e) {
        // Only log the SQL when values are bound separately; string-built SQL
        // may contain inlined PII (national_id, names, etc.).
        db_log_error('query', $e, $params !== [] ? $sql : null);
        return false;
    }
}

/**
 * Legacy wrapper: fetch all rows from a statement returned by db_query().
 *
 * @return list<array<string, mixed>>
 */
function db_fetch_all(PDOStatement|false|null $result): array
{
    if (!$result instanceof PDOStatement) {
        return [];
    }

    return $result->fetchAll();
}

/**
 * Replacement for mysql_fetch_assoc(): fetch the next row or null.
 *
 * @return array<string, mixed>|null
 */
function db_fetch_assoc(PDOStatement|false|null $result): ?array
{
    if (!$result instanceof PDOStatement) {
        return null;
    }

    $row = $result->fetch();

    return $row === false ? null : $row;
}

/**
 * Replacement for mysql_num_rows(). Relies on MySQL buffered queries (PDO
 * default). Prefer fetching rows and counting them in new code.
 */
function db_num_rows(PDOStatement|false|null $result): int
{
    return $result instanceof PDOStatement ? $result->rowCount() : 0;
}

/**
 * @deprecated Use placeholders with db_execute()/db_query($sql, $params).
 * Returns the escaped value WITHOUT surrounding quotes, matching
 * mysql_real_escape_string() so legacy `'...'` concatenation still works.
 */
function db_escape(string|int|float|null $value): string
{
    $quoted = db_connect()->quote((string) $value);

    return substr($quoted, 1, -1);
}

function db_last_insert_id(): int
{
    return (int) db_connect()->lastInsertId();
}

function db_affected_rows(): int
{
    $stmt = db_last_statement();

    return $stmt instanceof PDOStatement ? $stmt->rowCount() : 0;
}
