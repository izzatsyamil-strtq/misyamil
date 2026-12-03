# MedCare CRM - Target PHP 8.x Coding Standards

## 1. Runtime & Platform

- **PHP 8.3** (`composer.json`: `"php": "^8.3"`, `config.platform.php = 8.3.0`). Database: **MariaDB 12 / MySQL 8**.
- Every new, extracted or refactored file starts with `declare(strict_types=1);`.
- Use PHP 8 features where they make code clearer: typed properties, constructor promotion, `readonly`, named arguments, `match`, union/nullable types, `str_contains()` / `str_starts_with()`, first-class `never`/`mixed` return types.
- Required extensions: `ext-pdo`, `ext-pdo_mysql`, `ext-json`, `ext-openssl`.
- Optional extensions (`composer.json` `suggest`, installed in `docker/Dockerfile.php83`). Code MUST keep working without them:
  | Extension | Used by | Behaviour when missing |
  |---|---|---|
  | `ext-redis` | `config/redis.php` | Cache disabled, queries go to MySQL |
  | `ext-amqp` | `config/rabbitmq.php` | Event publishing skipped, `queue_publish()` returns `false` |
  | `ext-apcu` | `config/CircuitBreaker.php` | Breaker state falls back to the file store |
- Autoloading: `classes/` and `config/CircuitBreaker.php` are classmapped; tests use PSR-4 `MedCare\Tests\` → `tests/`. Procedural files in `config/` (`db.php`, `redis.php`, `rabbitmq.php`) are loaded with `require_once __DIR__ . '/...'`.

## 2. Database Access (`config/db.php`)

- One shared PDO connection from `db_connect()`, configured with:
  `ATTR_ERRMODE => ERRMODE_EXCEPTION`, `ATTR_EMULATE_PREPARES => false`, `ATTR_DEFAULT_FETCH_MODE => FETCH_ASSOC`, `ATTR_STRINGIFY_FETCHES => false`, `charset=utf8mb4`, and a bounded `ATTR_TIMEOUT` (`DB_CONNECT_TIMEOUT`, default 5 s, clamped 1..60). Do not open other PDO connections.
- **New code uses only the parameterised helpers:**
  | Helper | Returns |
  |---|---|
  | `db_execute($sql, $params)` | `PDOStatement`, throws `PDOException` |
  | `db_fetch_one($sql, $params)` | `?array` |
  | `db_fetch_rows($sql, $params)` | `list<array>` |
  | `db_transaction(fn (PDO $pdo) => ...)` | callback result; commits, or rolls back and rethrows |
- Use `?` or named (`:name`) placeholders. **Never interpolate variables into SQL.** `db_execute()` binds `int`, `bool` and `null` with their proper `PDO::PARAM_*` type, so pass correctly typed values (e.g. `(int) $tenantId`), not strings.
- **Legacy API** (`db_query`, `db_fetch_all`, `db_fetch_assoc`, `db_num_rows`, `db_escape`, `db_last_insert_id`, `db_affected_rows`) exists only so un-migrated callers keep working. Do not use it in new code. `db_escape()` is `@deprecated`: when touching a caller, replace string-built SQL with placeholders.
- Never echo driver messages to the browser. `db_connect()` wraps connect failures in a generic `RuntimeException('Database connection failed.')`; pages catch `RuntimeException` and show a generic error.

## 3. Multi-Tenant Guard

- Every repository/service method touching `patients`, `appointments`, `invoices`, `payments` or `audit_logs` MUST accept an explicit `int $tenantId` and enforce `tenant_id = :tenant_id`, with parentheses around any `OR` group:
  ```sql
  WHERE tenant_id = :tenant_id AND (first_name LIKE :kw OR last_name LIKE :kw2)
  ```
- **Cache:** `cache_remember()` / `cache_invalidate()` take `int $tenantId` (must be `> 0`); every Redis key embeds the tenant id. Never build Redis keys by hand.
- **Events:** `queue_publish()` takes `int $tenantId` (must be `> 0`) and stamps it in the body and the `tenant_id` header. Consumers MUST scope all work by it.
- **Circuit breakers** are per dependency, never per tenant. Do not put tenant ids in circuit names.

## 4. Transactions & Side Effects

- Multi-table writes (e.g. a `payments` insert + `invoices` update) MUST run inside `db_transaction()` (or explicit `beginTransaction()` / `commit()` / `rollBack()`).
- Side effects run **after the commit**, never inside the transaction:
  - `cache_invalidate($tenantId, '<namespace>')`, so a concurrent reader cannot re-cache pre-commit data.
  - `queue_publish('<routing.key>', $tenantId, $data)`. A broker failure must never roll back or fail the business write.
- Event delivery is **at-most-once** (no outbox yet). Do not rely on events for anything that must not be lost.

## 5. Security & Compliance

### 5.1 Passwords and legacy functions
- Create hashes only through `auth_hash_password()` in `includes/auth.php` (Argon2id, bcrypt cost 12 fallback); check with `password_verify()`. Never use `md5()` / `sha1()` to create a password hash. `users.password_hash` stays `VARCHAR(255)`.
- Use `preg_match()` instead of `ereg()` / `eregi()`. Anchor patterns with `/D` when validating whole input (as in `CircuitBreaker::assertValidName()` and `cache_remember()`).

### 5.2 PII & card data (`national_id`, `email`, `phone`, names, DOB, address, notes, card data)
- **Logging:** never log bound values, raw payloads, cached values, message bodies, credentials or connection details. Follow the existing loggers:
  | Logger | Logs only |
  |---|---|
  | `db_log_error($context, $e, $sqlTemplate)` | SQLSTATE, driver code, and the SQL template only when values were bound separately |
  | `redis_log_error($context, $e)` | context + exception class |
  | `rabbitmq_log_error($context, $e, $routingKey, $messageId)` | context, exception class, routing key, message id |
  | `CircuitBreaker` | circuit name + state transition |
- Use the prefixes `[DB ERROR]`, `[REDIS ERROR]`, `[AMQP ERROR]`, `[CIRCUIT]` so logs can be filtered.
- **Redis:** key parts (search keywords may be patient names) are SHA-256 hashed by `cache_build_key()`. Do **not** cache rows containing `national_id` or card data. Keep TTLs short (`CACHE_TTL`, default 60 s, max 3600).
- **RabbitMQ:** payloads carry identifiers and amounts only. `queue_publish()` refuses any key in `QUEUE_FORBIDDEN_KEYS` (checked recursively, case-insensitive). When you add a new sensitive field, add it to that list too.

### 5.3 Secrets & configuration
- Read connection settings from the environment (`getenv()`), never hard-code them. See the env variables in the headers of `db.php`, `redis.php`, `rabbitmq.php` and `CircuitBreaker.php`.
- Never use `root` for MySQL or `guest` for RabbitMQ. Redis must require AUTH and its port must not be published.
- Validate and clamp numeric env values (see `db_connect_timeout()`, `redis_config()`, `CircuitBreaker::envNumber()`) instead of trusting raw input.

## 6. Resilience: Infrastructure Dependencies

### 6.1 Fail-open optional dependencies
- MySQL is the source of truth. Redis and RabbitMQ are **optional** and MUST fail open:
  - `cache_remember()` falls back to the producer callback whenever Redis is disabled, missing or failing.
  - `queue_publish()` returns `false` instead of throwing on any broker problem.
- Connect at most once per request (the static `$down` flag in `redis_client()` / `rabbitmq_channel()`). After a failed command, call `redis_client(markDown: true)` / `rabbitmq_channel(markDown: true)`.
- Producer exceptions (e.g. `PDOException`) must propagate out of `cache_remember()` and nothing is cached, so a DB outage is never cached as an empty result.
- Every network call has a bounded timeout: `DB_CONNECT_TIMEOUT` (5 s), `REDIS_TIMEOUT` (0.5 s), `RABBITMQ_TIMEOUT` (1.0 s).

### 6.2 Circuit breakers (`config/CircuitBreaker.php`)
- Wrap every infrastructure dependency in `CircuitBreaker::for('<name>')` (names match `/^[a-z][a-z0-9_]{0,31}$/`). Existing circuits are `mysql`, `redis` and `rabbitmq`.
- Pattern for a new integration:
  ```php
  $breaker = CircuitBreaker::for('name');
  if (!$breaker->allowsRequest()) {
      return $fallback;                 // fail fast, no network call
  }
  try {
      $client = connect();
      $breaker->recordSuccess();
  } catch (SomeConnectionException $e) {
      $breaker->recordFailure();
      // log without details, then fall back
  }
  ```
  or `CircuitBreaker::for('name')->call($op, fallback: ..., isFailure: ...)`.
- When `allowsRequest()` returns `true` in HALF_OPEN, the caller is the single probe and MUST call `recordSuccess()` or `recordFailure()`.
- **Only infrastructure failures count** (connect errors, timeouts, lost connections, unconfirmed publishes). Deadlocks, constraint violations, SQL errors and validation failures MUST NOT be recorded. For MySQL, use `db_is_connection_error()` (SQLSTATE class `08` or a code in `DB_CONNECTION_ERROR_CODES`).
- `CircuitOpenException` extends `RuntimeException`. Code that calls `db_connect()` already catches `RuntimeException`. Do not catch `CircuitOpenException` just to retry in a loop.
- Breaker state holds counters and timestamps only, with no tenant data, PII or connection details.
- Tests: CLI uses the in-memory store by default. Inject a `Closure` clock and a `CircuitStateStore` via the constructor, and call `CircuitBreaker::resetRegistry()` between tests.

## 7. Error Handling

- Use exceptions, not `false`/`null` sentinels, in new code. The legacy `db_query()` returns `false` only for compatibility.
- Catch the narrowest type (`PDOException`, `RedisException`, `AMQPException`, `JsonException`) and rethrow unchanged when the caller's handling must still apply (as `db_execute()` does).
- Use `JSON_THROW_ON_ERROR` for every `json_encode()` / `json_decode()`, and `JSON_PRESERVE_ZERO_FRACTION` when encoding amounts.
- Use `random_bytes()` for identifiers (e.g. AMQP `message_id`), never `rand()` / `uniqid()`.

## 8. Testing

- Write PHPUnit 12 tests (`require-dev: phpunit/phpunit ^12.0`) for every bug fix and refactored service.
- Suites: `composer test`, `composer test:unit`, `composer test:integration`.
- Unit tests must not need Redis, RabbitMQ or APCu. Cover the fail-open and circuit-open paths (e.g. `CACHE_ENABLED=0`, `QUEUE_ENABLED=0`, `CIRCUIT_BREAKER_STORE=memory`).
- Test fixtures and outputs must not contain real PII or card numbers.
- Never claim tests passed without actual CLI execution output.

## 9. Small Reviewable Changes

- Keep PHP 8 compatibility fixes separate from optional structural refactors (separate commits/PRs).
- Keep resilience/infrastructure changes (cache, queue, breaker) separate from business-logic changes.

## 10. Known Gaps (not yet migrated)

- `config/config.php` is still the legacy PHP 5.6 file. It has no `strict_types`, suppresses `E_NOTICE`/`E_DEPRECATED`, sets `display_errors = 1`, and defines a hard-coded `LEGACY_CRYPTO_KEY`. Do not copy these patterns. Migrate it in a separate change: full `error_reporting(E_ALL)`, `display_errors` off in production, and secrets from the environment.
