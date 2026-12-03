<?php

declare(strict_types=1);

/**
 * Authentication & Multi-Tenant Session Helpers (migrated from PHP 5.6 to PHP 8.3).
 *
 * PHP 8 / CLAUDE.md changes:
 *  - mysql_num_rows()/mysql_fetch_assoc() (removed in PHP 7.0) replaced with the
 *    PDO helpers in config/db.php; SQL is fully parameterised (CLAUDE.md rule 3).
 *  - Passwords are hashed with Argon2id (PASSWORD_ARGON2ID, the strongest
 *    algorithm built into PHP 8.x) and checked with password_verify(). Bcrypt
 *    (cost 12) is used only if this PHP build lacks Argon2 support.
 *  - Stored hashes are never bulk-rewritten: no schema or data migration is
 *    needed. Every existing hash format keeps working:
 *      * bcrypt rows from database/seed_php8_tables.sql -> password_verify()
 *      * legacy unsalted MD5 rows copied from the PHP 5.6 database -> checked
 *        read-only (constant time) by auth_verify_legacy_md5()
 *    After a successful login, a hash that is not Argon2id is replaced with an
 *    Argon2id hash of the same password. The user's password does not change.
 *    MD5 is never used to create a hash.
 *  - Unknown usernames take a full password-hash computation, so response time
 *    does not reveal which usernames exist.
 *  - Session id is regenerated on login (session fixation).
 *  - A JWT (config/jwt.php, lifetime JWT_EXP) is issued on every successful login.
 *    require_login() now requires a valid JWT that matches the session, so every
 *    page except public/index.php is token-protected.
 *  - Type declarations added; public function names and return values unchanged.
 *
 * API gateway (public/api.php, routes/routes.php):
 *  - authenticate_user() delegates to auth_login(), which also returns the issued JWT
 *    so POST /api/auth/login (auth_api_login()) can hand it to Bearer clients.
 *  - require_api_login() is the API's guard: same JWT/session check as require_login(),
 *    but it answers 401/403 JSON instead of redirecting to the login page.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/jwt.php';

/**
 * Width of users.password_hash in database/schema_php8_tables.sql (VARCHAR(255)).
 * A rehash is only written when it fits, because the connection's non-strict
 * sql_mode (config/db.php) would otherwise silently truncate it and lock the user out.
 */
const AUTH_PASSWORD_HASH_MAX_LENGTH = 255;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Verify credentials and populate the session.
 *
 * Returns false for unknown/inactive users, wrong passwords and database errors
 * (matching the legacy contract, so public/index.php keeps its single error message).
 */
function authenticate_user(string $username, string $password): bool
{
    return auth_login($username, $password) !== null;
}

/**
 * Shared login used by the HTML login page (via authenticate_user()) and by the
 * API gateway (POST /api/auth/login, via auth_api_login()).
 *
 * On success the session is populated and the JWT cookie is set, exactly as before,
 * and the issued token is returned so API clients can also send it as a Bearer token.
 *
 * @return array{token: string, expires_at: int}|null null on any failure.
 */
function auth_login(string $username, string $password): ?array
{
    if ($username === '' || $password === '') {
        return null;
    }

    $sql = 'SELECT id, tenant_id, username, full_name, role, email, password_hash '
         . 'FROM users '
         . 'WHERE username = ? AND is_active = 1 '
         . 'LIMIT 1';

    try {
        $user = db_fetch_one($sql, [$username]);
    } catch (PDOException $e) {
        // Template only: the bound username is never written to the log.
        db_log_error('authenticate_user', $e, $sql);
        return null;
    } catch (RuntimeException $e) {
        // db_connect() failure or open "mysql" circuit; already logged there.
        return null;
    }

    if ($user === null) {
        auth_equalize_timing($password);
        return null;
    }

    $stored = (string) $user['password_hash'];

    if (!auth_password_matches($password, $stored)) {
        return null;
    }

    $userId   = (int) $user['id'];
    $tenantId = (int) $user['tenant_id'];

    // Issue the JWT before touching the session: if it cannot be issued
    // (missing JWT_SECRET/JWT_EXP or library), the login fails cleanly.
    try {
        $jwt = jwt_issue($userId, $tenantId);
    } catch (Throwable $e) {
        error_log('[AUTH] JWT issue failed: ' . $e::class . ': ' . $e->getMessage());
        return null;
    }

    // Prevent session fixation: issue a fresh id once the user is authenticated.
    session_regenerate_id(true);

    auth_populate_session($user);
    jwt_set_cookie($jwt['token'], $jwt['expires_at']);

    auth_record_login($userId, $tenantId, $password, $stored);

    return $jwt;
}

/* ------------------------------------------------------------------------
 * API gateway authentication (public/api.php, routes/routes.php)
 * --------------------------------------------------------------------- */

/**
 * API login: verify credentials and return the token plus the non-sensitive profile.
 *
 * The response never contains the password hash, email or any patient data.
 *
 * @return array{token: string, token_type: string, expires_at: int, expires_in: int, user: array<string, mixed>}|null
 */
function auth_api_login(string $username, string $password): ?array
{
    $jwt = auth_login($username, $password);

    if ($jwt === null) {
        return null;
    }

    return [
        'token'      => $jwt['token'],
        'token_type' => 'Bearer',
        'expires_at' => $jwt['expires_at'],
        'expires_in' => max(0, $jwt['expires_at'] - time()),
        'user'       => auth_current_profile(),
    ];
}

/**
 * JWT guard for every API route except POST /api/auth/login and GET /api/health.
 *
 * Same check as require_login() (Bearer header first, then the cookie; token user and
 * tenant must match the session), but answers with a JSON 401 instead of a redirect.
 * Also fails closed (403) when the session has no valid tenant or user.
 */
function require_api_login(): void
{
    if (!auth_is_authenticated()) {
        header('WWW-Authenticate: Bearer realm="medcare-api"');
        auth_api_deny(401, 'unauthenticated', 'A valid access token is required.');
    }

    if (current_tenant_id() <= 0 || current_user_id() <= 0) {
        auth_api_deny(403, 'no_tenant', 'No clinic tenant is associated with this session.');
    }
}

/**
 * Send a JSON error and stop. Kept here so the guard works without the gateway helpers.
 */
function auth_api_deny(int $status, string $code, string $message): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }

    echo json_encode(['error' => ['code' => $code, 'message' => $message]], JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * The signed-in user's profile from the session (no email, no hash).
 *
 * @return array{id: int, tenant_id: int, username: string, full_name: string, role: string}
 */
function auth_current_profile(): array
{
    return [
        'id'        => current_user_id(),
        'tenant_id' => current_tenant_id(),
        'username'  => isset($_SESSION['username']) ? (string) $_SESSION['username'] : '',
        'full_name' => isset($_SESSION['full_name']) ? (string) $_SESSION['full_name'] : '',
        'role'      => current_user_role(),
    ];
}

/**
 * Copy a users row (id, tenant_id, username, full_name, role) into the session.
 *
 * @param array<string, mixed> $user
 */
function auth_populate_session(array $user): void
{
    $_SESSION['user_id']   = (int) $user['id'];
    $_SESSION['tenant_id'] = (int) $user['tenant_id'];
    $_SESSION['username']  = (string) $user['username'];
    $_SESSION['full_name'] = (string) $user['full_name'];
    $_SESSION['role']      = (string) $user['role'];
}

/**
 * Hash algorithm for new and upgraded password hashes.
 */
function auth_password_algo(): string
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
}

/**
 * Options for auth_password_algo(). Argon2id uses PHP's defaults
 * (64 MiB memory, 4 iterations, 1 thread); the bcrypt fallback uses cost 12.
 *
 * @return array<string, int>
 */
function auth_password_options(): array
{
    return auth_password_algo() === PASSWORD_BCRYPT ? ['cost' => 12] : [];
}

/**
 * Create a hash for storage. Use this for every new password (registration,
 * password reset, admin-created users) so all writes use the same policy.
 */
function auth_hash_password(string $password): string
{
    return password_hash($password, auth_password_algo(), auth_password_options());
}

/**
 * Check a password against a stored hash.
 *
 * Accepts any password_hash() output (Argon2id, Argon2i, bcrypt), or a legacy
 * unsalted MD5 hex digest still present in rows migrated from the PHP 5.6 database.
 */
function auth_password_matches(string $password, string $stored): bool
{
    if (auth_is_legacy_md5($stored)) {
        return auth_verify_legacy_md5($password, $stored);
    }

    return password_verify($password, $stored);
}

function auth_is_legacy_md5(string $stored): bool
{
    return strlen($stored) === 32 && ctype_xdigit($stored);
}

/**
 * Read-only check of a legacy PHP 5.6 MD5 hash. MD5 is used here only because those
 * rows cannot be checked any other way. A matching row is upgraded right away by
 * auth_record_login(). Remove this once no 32-char hex hashes remain in users.password_hash.
 */
function auth_verify_legacy_md5(string $password, string $stored): bool
{
    return hash_equals(strtolower($stored), md5($password));
}

/**
 * True when the stored hash should be replaced with a current-policy hash.
 */
function auth_needs_upgrade(string $stored): bool
{
    return auth_is_legacy_md5($stored)
        || password_needs_rehash($stored, auth_password_algo(), auth_password_options());
}

/**
 * Run one hash computation for an unknown/inactive username, so its response
 * time matches a real password check. The result is discarded.
 */
function auth_equalize_timing(string $password): void
{
    try {
        auth_hash_password($password);
    } catch (Throwable) {
        // Timing padding only; never affects the (already failed) result.
    }
}

/**
 * Update last_login and, when needed, upgrade the stored hash.
 *
 * Failures here are logged but never block a successful login (the legacy code
 * also ignored the result of the last_login UPDATE).
 */
function auth_record_login(int $userId, int $tenantId, string $password, string $stored): void
{
    $sql    = 'UPDATE users SET last_login = NOW() WHERE id = ? AND tenant_id = ?';
    $params = [$userId, $tenantId];

    if (auth_needs_upgrade($stored)) {
        $newHash = null;

        try {
            $newHash = auth_hash_password($password);
        } catch (Throwable $e) {
            error_log('[AUTH] password rehash failed: ' . $e::class);
        }

        if ($newHash !== null && strlen($newHash) <= AUTH_PASSWORD_HASH_MAX_LENGTH) {
            // Only replace the exact hash that was just verified, so a password
            // change saved at the same moment is not overwritten.
            $sql    = 'UPDATE users SET last_login = NOW(), password_hash = ? '
                    . 'WHERE id = ? AND tenant_id = ? AND password_hash = ?';
            $params = [$newHash, $userId, $tenantId, $stored];
        }
    }

    try {
        db_execute($sql, $params);
    } catch (PDOException $e) {
        db_log_error('auth_record_login', $e, $sql);
    }
}

/**
 * JWT guard for every page except the login page (public/index.php).
 *
 * Redirects to the login page unless the request carries a valid, unexpired JWT
 * whose user and tenant match the session. A session alone is no longer enough.
 * Call it before any output.
 */
function require_login(): void
{
    if (!auth_is_authenticated()) {
        header('Location: index.php');
        exit;
    }
}

/**
 * True when the request has a valid JWT and the session holds the same user and tenant.
 *
 * - Session belongs to a different user or tenant than the token: rejected.
 * - No session (expired by GC, or an API client using a Bearer token): the session
 *   is rebuilt from the database, and only if the user is still active in that tenant.
 * - Invalid or missing token: any leftover session and cookie are cleared.
 *
 * The result is cached for the request. Call it before any output, since it may
 * regenerate the session id or clear cookies.
 */
function auth_is_authenticated(): bool
{
    static $result = null;

    if ($result !== null) {
        return $result;
    }

    $result = auth_check_token();

    if (!$result) {
        auth_end_session();
    }

    return $result;
}

function auth_check_token(): bool
{
    $token = jwt_token_from_request();
    if ($token === null) {
        return false;
    }

    $claims = jwt_verify($token);
    if ($claims === null) {
        return false;
    }

    if (isset($_SESSION['user_id'], $_SESSION['tenant_id'])) {
        return (int) $_SESSION['user_id'] === $claims['user_id']
            && (int) $_SESSION['tenant_id'] === $claims['tenant_id'];
    }

    return auth_restore_session($claims['user_id'], $claims['tenant_id']);
}

/**
 * Rebuild the session from the database for a valid token's user and tenant.
 */
function auth_restore_session(int $userId, int $tenantId): bool
{
    $sql = 'SELECT id, tenant_id, username, full_name, role '
         . 'FROM users '
         . 'WHERE id = ? AND tenant_id = ? AND is_active = 1 '
         . 'LIMIT 1';

    try {
        $user = db_fetch_one($sql, [$userId, $tenantId]);
    } catch (Throwable $e) {
        // PDOException, or RuntimeException from db_connect() / an open circuit.
        if ($e instanceof PDOException) {
            db_log_error('auth_restore_session', $e, $sql);
        } else {
            error_log('[AUTH] session restore failed: ' . $e::class);
        }
        return false;
    }

    if ($user === null) {
        return false;
    }

    if (!headers_sent()) {
        session_regenerate_id(true);
    }

    auth_populate_session($user);

    return true;
}

/**
 * Clear the JWT cookie and the session's authentication data.
 */
function auth_end_session(): void
{
    if (isset($_COOKIE[JWT_COOKIE_NAME])) {
        jwt_clear_cookie();
    }

    if (isset($_SESSION['user_id']) || isset($_SESSION['tenant_id'])) {
        $_SESSION = [];
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }
}

/**
 * Log out: drop the JWT cookie and destroy the session.
 */
function auth_logout(): void
{
    jwt_clear_cookie();

    $_SESSION = [];

    if (session_status() === PHP_SESSION_ACTIVE) {
        if (!headers_sent() && ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 3600,
                'path'     => $p['path'],
                'domain'   => $p['domain'],
                'secure'   => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => $p['samesite'] ?: 'Lax',
            ]);
        }
        session_destroy();
    }
}

function current_tenant_id(): int
{
    return isset($_SESSION['tenant_id']) ? (int) $_SESSION['tenant_id'] : 0;
}

function current_user_id(): int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
}

function current_user_role(): string
{
    return isset($_SESSION['role']) ? (string) $_SESSION['role'] : '';
}
