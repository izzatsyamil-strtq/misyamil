<?php

declare(strict_types=1);

/**
 * MedCare CRM - JWT access tokens (PHP 8.3, firebase/php-jwt, HS256).
 *
 * A token is issued by authenticate_user() (includes/auth.php) after a successful
 * password check, and require_login() rejects any request without a valid one.
 *
 * Configuration (environment, from .env via docker-compose env_file):
 *   JWT_SECRET  HMAC-SHA256 signing key. Required, at least 32 bytes (enforced here
 *               and by firebase/php-jwt ^7.0). Generate with: openssl rand -base64 48
 *   JWT_EXP     Token lifetime in seconds. Required, 1..86400.
 *
 * Transport:
 *  - Browser: HttpOnly cookie JWT_COOKIE_NAME (SameSite=Lax, Secure on HTTPS), so
 *    page JavaScript can never read the token.
 *  - API clients: "Authorization: Bearer <token>" (checked first).
 *
 * Claims are kept minimal (no PII, CLAUDE.md rule 2): iss, aud, iat, nbf, exp, jti,
 * sub (user id) and tid (tenant id). The token is signed, not encrypted.
 *
 * Failures are logged by exception class only. The token itself is never logged.
 */

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

require_once __DIR__ . '/config.php';

// Web pages do not load Composer's autoloader elsewhere; firebase/php-jwt needs it.
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

const JWT_ALGORITHM        = 'HS256';
const JWT_ISSUER           = 'medcare-crm';
const JWT_AUDIENCE         = 'medcare-crm-web';
const JWT_COOKIE_NAME      = 'medcare_token';
const JWT_MAX_TTL          = 86400;
const JWT_MIN_SECRET_BYTES = 32;
const JWT_MAX_TOKEN_LENGTH = 4096;

/**
 * @throws RuntimeException when firebase/php-jwt is not installed.
 */
function jwt_require_library(): void
{
    if (!class_exists(JWT::class) || !class_exists(Key::class)) {
        throw new RuntimeException('firebase/php-jwt is not installed (run composer install).');
    }
}

/**
 * @throws RuntimeException when JWT_SECRET is missing.
 */
function jwt_secret(): string
{
    $secret = getenv('JWT_SECRET');

    if (!is_string($secret) || $secret === '') {
        throw new RuntimeException('JWT_SECRET is not configured.');
    }

    // firebase/php-jwt >= 7.0 (fix for CVE-2025-45769) rejects HS256 keys under 256 bits
    // with DomainException("Provided key is too short"). Fail here with a clearer reason.
    if (strlen($secret) < JWT_MIN_SECRET_BYTES) {
        throw new RuntimeException('JWT_SECRET must be at least ' . JWT_MIN_SECRET_BYTES . ' bytes for HS256.');
    }

    return $secret;
}

/**
 * Token lifetime in seconds, from JWT_EXP.
 *
 * @throws RuntimeException when JWT_EXP is missing or not an integer in 1..JWT_MAX_TTL.
 */
function jwt_ttl(): int
{
    $raw = getenv('JWT_EXP');

    if (!is_string($raw) || !ctype_digit(trim($raw))) {
        throw new RuntimeException('JWT_EXP must be a whole number of seconds.');
    }

    $ttl = (int) trim($raw);

    if ($ttl < 1 || $ttl > JWT_MAX_TTL) {
        throw new RuntimeException('JWT_EXP must be between 1 and ' . JWT_MAX_TTL . ' seconds.');
    }

    return $ttl;
}

/**
 * Create a signed access token for an authenticated user.
 *
 * @return array{token: string, expires_at: int}
 * @throws RuntimeException on missing configuration or library.
 */
function jwt_issue(int $userId, int $tenantId): array
{
    if ($userId <= 0 || $tenantId <= 0) {
        throw new InvalidArgumentException('JWT subject and tenant must be positive ids.');
    }

    jwt_require_library();

    $now       = time();
    $expiresAt = $now + jwt_ttl();

    $payload = [
        'iss' => JWT_ISSUER,
        'aud' => JWT_AUDIENCE,
        'iat' => $now,
        'nbf' => $now,
        'exp' => $expiresAt,
        'jti' => bin2hex(random_bytes(16)),
        'sub' => (string) $userId,
        'tid' => $tenantId,
    ];

    return [
        'token'      => JWT::encode($payload, jwt_secret(), JWT_ALGORITHM),
        'expires_at' => $expiresAt,
    ];
}

/**
 * Verify a token's signature, algorithm, time claims, issuer and audience.
 *
 * @return array{user_id: int, tenant_id: int, expires_at: int}|null null if the token is not valid.
 */
function jwt_verify(string $token): ?array
{
    if ($token === '' || strlen($token) > JWT_MAX_TOKEN_LENGTH) {
        return null;
    }

    try {
        jwt_require_library();
        // The Key pins the algorithm, so "alg: none" and RS/HS confusion are rejected.
        $claims = (array) JWT::decode($token, new Key(jwt_secret(), JWT_ALGORITHM));
    } catch (Throwable $e) {
        // Expired / bad signature / malformed / misconfigured. Class name only, never the token.
        error_log('[JWT] token rejected: ' . $e::class);
        return null;
    }

    $sub = $claims['sub'] ?? null;
    $tid = $claims['tid'] ?? null;
    $exp = $claims['exp'] ?? null;

    if (($claims['iss'] ?? null) !== JWT_ISSUER
        || ($claims['aud'] ?? null) !== JWT_AUDIENCE
        || !is_string($sub) || !ctype_digit($sub) || (int) $sub <= 0
        || !is_int($tid) || $tid <= 0
        || !is_int($exp)
    ) {
        error_log('[JWT] token rejected: unexpected claims');
        return null;
    }

    return [
        'user_id'    => (int) $sub,
        'tenant_id'  => $tid,
        'expires_at' => $exp,
    ];
}

/**
 * The raw token from "Authorization: Bearer" or the auth cookie, or null.
 */
function jwt_token_from_request(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

    if (is_string($header) && preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) === 1) {
        return $m[1];
    }

    $cookie = $_COOKIE[JWT_COOKIE_NAME] ?? null;

    return is_string($cookie) && $cookie !== '' ? $cookie : null;
}

function jwt_request_is_https(): bool
{
    $https = $_SERVER['HTTPS'] ?? '';

    return (is_string($https) && $https !== '' && strtolower($https) !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

/**
 * Send the token to the browser as an HttpOnly cookie that expires with the token.
 */
function jwt_set_cookie(string $token, int $expiresAt): void
{
    if (headers_sent()) {
        error_log('[JWT] cannot set auth cookie: headers already sent');
        return;
    }

    setcookie(JWT_COOKIE_NAME, $token, [
        'expires'  => $expiresAt,
        'path'     => '/',
        'secure'   => jwt_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    $_COOKIE[JWT_COOKIE_NAME] = $token;
}

function jwt_clear_cookie(): void
{
    unset($_COOKIE[JWT_COOKIE_NAME]);

    if (headers_sent()) {
        return;
    }

    setcookie(JWT_COOKIE_NAME, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => jwt_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
