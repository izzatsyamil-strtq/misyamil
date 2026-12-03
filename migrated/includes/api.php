<?php

declare(strict_types=1);

/**
 * MedCare CRM - API gateway HTTP helpers (PHP 8.3).
 *
 * Request parsing, JSON responses, CORS and the error envelope used by
 * public/api.php and the controllers in controllers/.
 *
 * Response envelope:
 *   success: {"data": ...}                         (+ optional "meta")
 *   error:   {"error": {"code": "...", "message": "...", "details"?: [...]}}
 *
 * CLAUDE.md rule 2: request bodies, query strings and tokens are never logged.
 * Unexpected errors are logged by exception class only, and the client gets a
 * generic message (no driver text, SQL or stack traces).
 */

require_once __DIR__ . '/helpers.php';

/** Largest JSON request body accepted, in bytes. */
const API_MAX_BODY_BYTES = 65536;

/**
 * An error with an HTTP status, a stable machine-readable code and a safe message.
 * Thrown by controllers; turned into the error envelope by api_handle_exception().
 */
final class ApiException extends RuntimeException
{
    /**
     * @param list<string> $details Validation messages safe to show to the client.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message, array $details = []): self
    {
        return new self(400, 'bad_request', $message, $details);
    }

    public static function validation(array $details, string $message = 'The request is invalid.'): self
    {
        return new self(422, 'validation_failed', $message, array_values($details));
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return new self(404, 'not_found', $message);
    }

    public static function unavailable(): self
    {
        return new self(503, 'service_unavailable', 'The service is temporarily unavailable. Please try again later.');
    }
}

/**
 * Send a JSON response and stop.
 *
 * @param array<string, mixed>|null $meta
 */
function api_json(mixed $data, int $status = 200, ?array $meta = null): never
{
    $body = ['data' => $data];
    if ($meta !== null) {
        $body['meta'] = $meta;
    }

    api_send($status, $body);
}

/**
 * Send the error envelope and stop.
 *
 * @param list<string> $details
 */
function api_error(int $status, string $code, string $message, array $details = []): never
{
    $error = ['code' => $code, 'message' => $message];
    if ($details !== []) {
        $error['details'] = $details;
    }

    api_send($status, ['error' => $error]);
}

/**
 * @param array<string, mixed> $body
 */
function api_send(int $status, array $body): never
{
    try {
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (JsonException $e) {
        error_log('[API] response encoding failed: ' . $e::class);
        $status = 500;
        $json   = '{"error":{"code":"internal_error","message":"An unexpected error occurred."}}';
    }

    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }

    echo $json;
    exit;
}

/**
 * Security headers for every API response. Responses carry tenant data, so nothing is cached.
 */
function api_send_common_headers(): void
{
    header('Cache-Control: no-store');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
}

/**
 * CORS for browser clients on other origins, from API_CORS_ORIGINS (comma-separated
 * exact origins). Empty (the default) means same-origin only: no CORS headers are sent.
 * A wildcard is not supported, because responses depend on credentials.
 *
 * Returns true when the request was a preflight that has been answered.
 */
function api_handle_cors(string $method): bool
{
    $origin = request_string($_SERVER, 'HTTP_ORIGIN');
    if ($origin === '') {
        return false;
    }

    $allowed = array_filter(array_map('trim', explode(',', (string) getenv('API_CORS_ORIGINS'))));
    if (!in_array($origin, $allowed, true)) {
        return false;
    }

    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');

    if ($method !== 'OPTIONS') {
        return false;
    }

    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Max-Age: 600');
    http_response_code(204);

    return true;
}

/**
 * The request method, upper-case. HEAD is treated as GET by the router.
 */
function api_request_method(): string
{
    return strtoupper(request_string($_SERVER, 'REQUEST_METHOD')) ?: 'GET';
}

/**
 * The route path below /api, e.g. "/patients/12". Always starts with "/", no trailing slash.
 */
function api_request_path(): string
{
    $path = parse_url(request_string($_SERVER, 'REQUEST_URI'), PHP_URL_PATH);
    $path = is_string($path) ? rawurldecode($path) : '/';

    // Strip the gateway prefix: /api/... (rewritten) or /api.php/... (direct).
    $path = (string) preg_replace('#^/api(?:\.php)?(?=/|$)#', '', $path);
    $path = '/' . trim($path, '/');

    return $path;
}

/**
 * Decode the JSON request body into an object-shaped array.
 *
 * Body-bearing requests must use Content-Type: application/json. Besides being explicit,
 * this means a cross-site HTML form cannot submit to the API with the auth cookie,
 * because a JSON content type always triggers a CORS preflight.
 *
 * @return array<string, mixed>
 */
function api_json_body(): array
{
    $contentType = strtolower(request_string($_SERVER, 'CONTENT_TYPE'));
    if (!str_starts_with($contentType, 'application/json')) {
        throw new ApiException(415, 'unsupported_media_type', 'Content-Type must be application/json.');
    }

    $length = (int) request_string($_SERVER, 'CONTENT_LENGTH');
    if ($length > API_MAX_BODY_BYTES) {
        throw new ApiException(413, 'payload_too_large', 'The request body is too large.');
    }

    $raw = file_get_contents('php://input', false, null, 0, API_MAX_BODY_BYTES + 1);
    if ($raw === false || strlen($raw) > API_MAX_BODY_BYTES) {
        throw new ApiException(413, 'payload_too_large', 'The request body is too large.');
    }

    if (trim($raw) === '') {
        return [];
    }

    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        // Never log $raw: it may contain credentials or patient data.
        throw ApiException::badRequest('The request body is not valid JSON.');
    }

    if (!is_array($data) || ($data !== [] && array_is_list($data))) {
        throw ApiException::badRequest('The request body must be a JSON object.');
    }

    return $data;
}

/**
 * Read a string field from a decoded JSON body. Numbers are accepted and converted,
 * so {"amount": 12.5} and {"amount": "12.5"} behave the same. Other types become ''.
 *
 * @param array<string, mixed> $body
 */
function api_body_string(array $body, string $key): string
{
    $value = $body[$key] ?? '';

    return match (true) {
        is_string($value)                   => trim($value),
        is_int($value), is_float($value)    => (string) $value,
        default                             => '',
    };
}

/**
 * Convert any uncaught Throwable into a safe JSON error.
 */
function api_handle_exception(Throwable $e): never
{
    if ($e instanceof ApiException) {
        api_error($e->status, $e->errorCode, $e->getMessage(), $e->details);
    }

    if ($e instanceof PDOException) {
        // SQLSTATE + driver code only; no SQL values, no message text.
        db_log_error('api', $e);
        api_error(500, 'internal_error', 'An unexpected error occurred.');
    }

    if ($e instanceof RuntimeException) {
        // db_connect() failures and open circuits (CircuitOpenException) land here.
        error_log('[API] unavailable: ' . $e::class);
        $unavailable = ApiException::unavailable();
        api_error($unavailable->status, $unavailable->errorCode, $unavailable->getMessage());
    }

    error_log('[API] unhandled ' . $e::class);
    api_error(500, 'internal_error', 'An unexpected error occurred.');
}
