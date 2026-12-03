<?php

declare(strict_types=1);

/**
 * MedCare CRM - Redis cache layer (PHP 8.3, phpredis / ext-redis).
 *
 * Read-through cache for tenant-scoped query results:
 *   cache_remember($tenantId, 'patients', 'search', [$keyword, $status], fn () => db_fetch_rows(...))
 *   cache_invalidate($tenantId, 'patients')   // call AFTER the write has committed
 *
 * Design:
 *  - FAIL OPEN. If ext-redis is missing, Redis is down, or any Redis call fails, the
 *    producer callback runs and the database answers. The cache is never the source
 *    of truth. Connection is attempted at most once per request.
 *  - TENANT ISOLATION (CLAUDE.md rule 1). Every key embeds the tenant id. Invalidation
 *    uses a per-tenant, per-namespace version counter (INCR), so no KEYS/SCAN is needed
 *    and one tenant's writes never touch another tenant's entries.
 *  - PII (CLAUDE.md rule 2). Key parts (e.g. a search keyword that may be a patient
 *    name) are SHA-256 hashed, so they never appear in key names (MONITOR, SCAN, slowlog).
 *    Cached values may contain patient contact data: keep TTLs short, require AUTH, and
 *    never publish the Redis port. Do NOT cache rows containing national_id or card data.
 *  - Producer exceptions (e.g. PDOException) propagate unchanged and nothing is cached,
 *    so a DB outage is never cached as an empty result.
 *  - CIRCUIT BREAKER (config/CircuitBreaker.php, circuit "redis"). Connect and command
 *    failures are recorded across requests; while the circuit is open, redis_client()
 *    returns null without connecting, so requests skip the REDIS_TIMEOUT wait entirely.
 *
 * Environment (see docker-compose.yml):
 *   REDIS_HOST       empty = cache disabled
 *   REDIS_PORT       default 6379
 *   REDIS_USERNAME   optional (Redis 6 ACL user)
 *   REDIS_PASSWORD   optional
 *   REDIS_DB         default 0
 *   REDIS_PREFIX     default "medcare" (DB_NAME is appended so test/live DBs never share keys)
 *   REDIS_TIMEOUT    connect/read timeout in seconds, default 0.5
 *   CACHE_ENABLED    default true when REDIS_HOST is set; "0"/"false" disables
 *   CACHE_TTL        seconds, default 60 (clamped to 1..3600)
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

/**
 * @return array{host: string, port: int, username: string, password: string, database: int,
 *               prefix: string, timeout: float, enabled: bool, ttl: int}
 */
function redis_config(): array
{
    static $config = null;

    if ($config !== null) {
        return $config;
    }

    $env = static fn (string $key, string $default = ''): string
        => trim((string) (getenv($key) !== false ? getenv($key) : $default));

    $host    = $env('REDIS_HOST');
    $enabled = filter_var($env('CACHE_ENABLED', '1'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    $port    = $env('REDIS_PORT', '6379');
    $db      = $env('REDIS_DB', '0');
    $timeout = $env('REDIS_TIMEOUT', '0.5');
    $ttl     = $env('CACHE_TTL', '60');
    $dbName  = (string) (DB_NAME ?: 'default');

    $config = [
        'host'     => $host,
        'port'     => ctype_digit($port) ? (int) $port : 6379,
        'username' => $env('REDIS_USERNAME'),
        'password' => $env('REDIS_PASSWORD'),
        'database' => ctype_digit($db) ? (int) $db : 0,
        'prefix'   => ($env('REDIS_PREFIX', 'medcare') ?: 'medcare') . ':' . $dbName,
        'timeout'  => is_numeric($timeout) ? max(0.05, (float) $timeout) : 0.5,
        'enabled'  => $enabled && $host !== '',
        'ttl'      => ctype_digit($ttl) ? max(1, min(3600, (int) $ttl)) : 60,
    ];

    return $config;
}

function cache_enabled(): bool
{
    return redis_config()['enabled'];
}

function cache_ttl(): int
{
    return redis_config()['ttl'];
}

/**
 * Log a Redis failure without connection details or cached values.
 */
function redis_log_error(string $context, Throwable $e): void
{
    error_log(sprintf('[REDIS ERROR] %s | %s', $context, $e::class));
}

/**
 * Return the shared Redis connection, or null when caching is disabled/unavailable.
 * Pass $markDown = true after a failed command to stop using Redis for this request;
 * it also records the failure on the "redis" circuit.
 */
function redis_client(bool $markDown = false): ?Redis
{
    static $client = null;
    static $down   = false;

    if ($markDown) {
        $down   = true;
        $client = null;
        CircuitBreaker::for('redis')->recordFailure();

        return null;
    }

    if ($down || !cache_enabled()) {
        return null;
    }

    if ($client instanceof Redis) {
        return $client;
    }

    if (!extension_loaded('redis')) {
        error_log('[REDIS ERROR] connect | ext-redis is not loaded; cache disabled');
        $down = true;

        return null;
    }

    $breaker = CircuitBreaker::for('redis');
    if (!$breaker->allowsRequest()) {
        // Circuit open: serve from MySQL without paying the connect timeout.
        $down = true;

        return null;
    }

    $cfg = redis_config();

    try {
        $redis = new Redis();
        if (!$redis->connect($cfg['host'], $cfg['port'], $cfg['timeout'], null, 0, $cfg['timeout'])) {
            throw new RedisException('connect returned false');
        }

        if ($cfg['password'] !== '') {
            $credentials = $cfg['username'] !== '' ? [$cfg['username'], $cfg['password']] : $cfg['password'];
            if (!$redis->auth($credentials)) {
                throw new RedisException('auth failed');
            }
        }

        if ($cfg['database'] !== 0 && !$redis->select($cfg['database'])) {
            throw new RedisException('select failed');
        }

        // Values are stored as JSON strings; keep phpredis from re-serialising them.
        $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
    } catch (RedisException $e) {
        redis_log_error('connect', $e);
        $breaker->recordFailure();
        $down = true;

        return null;
    }

    $breaker->recordSuccess();

    return $client = $redis;
}

/**
 * Key that holds the current cache version for one tenant + namespace.
 */
function cache_version_key(int $tenantId, string $namespace): string
{
    return sprintf('%s:t:%d:%s:ver', redis_config()['prefix'], $tenantId, $namespace);
}

/**
 * Current version for tenant + namespace, initialising it if missing.
 *
 * The initial value is the current time in milliseconds, so if the version key is ever
 * evicted the re-initialised value cannot collide with an older version that still has
 * live entries. (Redis runs with volatile-lru, so this un-TTL'd key should not be evicted.)
 */
function cache_namespace_version(Redis $redis, int $tenantId, string $namespace): string
{
    $versionKey = cache_version_key($tenantId, $namespace);
    $version    = $redis->get($versionKey);

    if ($version === false) {
        $redis->set($versionKey, (string) (int) floor(microtime(true) * 1000), ['nx']);
        $version = $redis->get($versionKey);
    }

    if ($version === false) {
        throw new RedisException('version key unavailable');
    }

    return (string) $version;
}

/**
 * @param list<scalar|null> $keyParts
 */
function cache_build_key(int $tenantId, string $namespace, string $version, string $kind, array $keyParts): string
{
    return sprintf(
        '%s:t:%d:%s:v%s:%s:%s',
        redis_config()['prefix'],
        $tenantId,
        $namespace,
        $version,
        $kind,
        hash('sha256', json_encode($keyParts, JSON_THROW_ON_ERROR)),
    );
}

/**
 * Read-through cache for one tenant's data.
 *
 * Only arrays are cached. Exceptions thrown by $producer propagate and nothing is stored.
 *
 * @template T of array
 * @param string $namespace Data family invalidated together, e.g. 'patients', 'invoices'.
 * @param string $kind      Query kind within the namespace, e.g. 'search', 'list'.
 * @param list<scalar|null> $keyParts Query parameters (hashed into the key).
 * @param callable(): T $producer Loads fresh data from the database.
 * @return T
 */
function cache_remember(
    int $tenantId,
    string $namespace,
    string $kind,
    array $keyParts,
    callable $producer,
    ?int $ttl = null,
): array {
    if ($tenantId <= 0
        || preg_match('/^[a-z_]{1,32}$/D', $namespace) !== 1
        || preg_match('/^[a-z_]{1,32}$/D', $kind) !== 1
    ) {
        throw new InvalidArgumentException('Invalid cache scope.');
    }

    $redis = redis_client();
    if ($redis === null) {
        return $producer();
    }

    $key = null;

    try {
        $key    = cache_build_key($tenantId, $namespace, cache_namespace_version($redis, $tenantId, $namespace), $kind, $keyParts);
        $cached = $redis->get($key);

        if (is_string($cached)) {
            $decoded = json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
    } catch (RedisException $e) {
        redis_log_error('get', $e);
        redis_client(markDown: true);

        return $producer();
    } catch (JsonException) {
        // Corrupt entry: treat as a miss and overwrite below.
    }

    $fresh = $producer();

    if ($key === null) {
        return $fresh;
    }

    try {
        $redis->set(
            $key,
            json_encode($fresh, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            ['ex' => $ttl ?? cache_ttl()]
        );
    } catch (RedisException $e) {
        redis_log_error('set', $e);
        redis_client(markDown: true);
    } catch (JsonException) {
        // Not encodable: serve uncached.
    }

    return $fresh;
}

/**
 * Invalidate every cached entry for one tenant + namespace. Call AFTER commit, so a
 * concurrent reader cannot re-cache pre-commit data under the new version.
 */
function cache_invalidate(int $tenantId, string $namespace): void
{
    if ($tenantId <= 0) {
        return;
    }

    $redis = redis_client();
    if ($redis === null) {
        return;
    }

    try {
        $redis->incr(cache_version_key($tenantId, $namespace));
    } catch (RedisException $e) {
        // Entries expire within CACHE_TTL anyway.
        redis_log_error('invalidate', $e);
        redis_client(markDown: true);
    }
}
