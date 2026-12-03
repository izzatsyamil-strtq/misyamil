<?php

declare(strict_types=1);

/**
 * MedCare CRM - Circuit breaker for infrastructure dependencies (PHP 8.3).
 *
 * Protects request latency when MySQL, Redis or RabbitMQ is down. Without it every request
 * re-pays the full connect timeout (the per-request "$down" flags in config/redis.php and
 * config/rabbitmq.php only help within ONE request). With it, after FAILURE_THRESHOLD
 * failures inside FAILURE_WINDOW seconds the circuit OPENS and callers fail fast for
 * COOLDOWN seconds, then ONE probe request is let through (HALF_OPEN):
 *
 *     CLOSED --(threshold failures in window)--> OPEN --(cooldown elapsed)--> HALF_OPEN
 *        ^                                         ^                              |
 *        +---------------(probe succeeds)----------+-------(probe fails)----------+
 *
 * Usage (procedural layers keep their own fallbacks):
 *   $breaker = CircuitBreaker::for('redis');
 *   if (!$breaker->allowsRequest()) { return fallback(); }
 *   try { connect(); $breaker->recordSuccess(); } catch (RedisException) { $breaker->recordFailure(); }
 *
 * Or wrap one call:
 *   CircuitBreaker::for('mysql')->call(
 *       fn () => ...,
 *       fallback: fn (Throwable $e) => [],
 *       isFailure: fn (Throwable $e) => $e instanceof PDOException && db_is_connection_error($e),
 *   );
 *
 * Wired into:
 *   mysql     config/db.php        db_connect() fails fast with CircuitOpenException (a
 *                                  RuntimeException, so existing page handlers already
 *                                  catch it); db_execute() records lost-connection errors.
 *   redis     config/redis.php     redis_client() skips Redis; cache falls through to MySQL.
 *   rabbitmq  config/rabbitmq.php  rabbitmq_channel() skips the broker; queue_publish() returns false.
 *
 * Only INFRASTRUCTURE failures trip a circuit. Business errors (deadlock retries, constraint
 * violations, validation) are not dependency outages and must never be recorded as failures.
 *
 * State store (shared across requests, CIRCUIT_BREAKER_STORE):
 *   auto (default)  web SAPI: APCu when enabled (shared by all Apache workers in the
 *                   container), otherwise a flock()ed JSON file per circuit in
 *                   CIRCUIT_BREAKER_DIR. CLI: in-memory (one-shot scripts, tests, test gate).
 *   apcu | file | memory   force one store ("apcu" falls back to "file" if unavailable).
 *
 * Compliance (CLAUDE.md rule 2): state holds only counters and timestamps. Circuits are per
 * dependency, never per tenant, so no tenant id, PII or connection detail is stored or
 * logged. Logs contain the circuit name and state transition only.
 *
 * Failure modes: if the state store is unavailable or contended, the breaker degrades to
 * "closed" (requests are attempted as before this change); a contended HALF_OPEN probe
 * claim is denied (safe direction). A lost failure count under contention is acceptable.
 *
 * Environment (see docker-compose.yml). Per-circuit keys override the global ones:
 *   CIRCUIT_BREAKER_ENABLED            default 1; "0"/"false" = always closed
 *   CIRCUIT_BREAKER_STORE              auto | apcu | file | memory (default auto)
 *   CIRCUIT_BREAKER_DIR                file store directory (default <sys_temp>/medcare-circuit-breaker)
 *   CIRCUIT_BREAKER_FAILURE_THRESHOLD  CIRCUIT_<NAME>_FAILURE_THRESHOLD  default 5   (1..1000)
 *   CIRCUIT_BREAKER_WINDOW             CIRCUIT_<NAME>_WINDOW             default 60s (1..3600)
 *   CIRCUIT_BREAKER_COOLDOWN           CIRCUIT_<NAME>_COOLDOWN           default 30s (1..3600)
 *   CIRCUIT_BREAKER_PROBE_TIMEOUT      CIRCUIT_<NAME>_PROBE_TIMEOUT      default 10s (1..300)
 *     (probe timeout: if the probe request dies without reporting, another may probe after this)
 */

/** Thrown when a call is rejected because its circuit is open. */
final class CircuitOpenException extends RuntimeException
{
    public function __construct(public readonly string $circuit)
    {
        parent::__construct(sprintf('Circuit "%s" is open; dependency temporarily unavailable.', $circuit));
    }
}

/**
 * Persistence for circuit state. State is a flat array of scalars (see CircuitBreaker::normalise()).
 */
interface CircuitStateStore
{
    /** @return array<string, mixed>|null */
    public function get(string $key): ?array;

    /**
     * Atomically read-modify-write one circuit's state.
     *
     * @param callable(array<string, mixed>|null): array<string, mixed> $mutator
     * @return array<string, mixed>|null The stored state, or null when the lock could not be
     *                                   taken (the mutation was NOT applied).
     */
    public function update(string $key, callable $mutator): ?array;
}

/** Per-process state. Used for CLI, tests, and as the last-resort fallback. */
final class InMemoryCircuitStateStore implements CircuitStateStore
{
    /** @var array<string, array<string, mixed>> */
    private array $states = [];

    public function get(string $key): ?array
    {
        return $this->states[$key] ?? null;
    }

    public function update(string $key, callable $mutator): ?array
    {
        return $this->states[$key] = $mutator($this->states[$key] ?? null);
    }
}

/** Shared-memory state for all PHP workers of one Apache container (ext-apcu). */
final class ApcuCircuitStateStore implements CircuitStateStore
{
    private const LOCK_ATTEMPTS = 20;   // ~20 ms worst case before giving up
    private const LOCK_SLEEP_US = 1000;
    private const LOCK_TTL      = 2;    // seconds; a crashed worker cannot hold the lock forever
    private const STATE_TTL     = 86400;

    public static function isAvailable(): bool
    {
        return extension_loaded('apcu') && function_exists('apcu_enabled') && apcu_enabled();
    }

    public function get(string $key): ?array
    {
        $found = false;
        $value = apcu_fetch($key, $found);

        return $found && is_array($value) ? $value : null;
    }

    public function update(string $key, callable $mutator): ?array
    {
        $lockKey = $key . ':lock';

        for ($attempt = 0; $attempt < self::LOCK_ATTEMPTS; $attempt++) {
            if (apcu_add($lockKey, 1, self::LOCK_TTL)) {
                try {
                    $next = $mutator($this->get($key));
                    apcu_store($key, $next, self::STATE_TTL);

                    return $next;
                } finally {
                    apcu_delete($lockKey);
                }
            }

            usleep(self::LOCK_SLEEP_US);
        }

        return null;
    }
}

/** One JSON file per circuit, serialised with flock(). Fallback when APCu is not available. */
final class FileCircuitStateStore implements CircuitStateStore
{
    public function __construct(private readonly string $directory)
    {
    }

    public function get(string $key): ?array
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                return null;
            }
            $raw = stream_get_contents($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return self::decode($raw);
    }

    public function update(string $key, callable $mutator): ?array
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            return null;
        }

        $handle = @fopen($this->path($key), 'c+b');
        if ($handle === false) {
            return null;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }

            $next = $mutator(self::decode(stream_get_contents($handle)));

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($next, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            fflush($handle);
            flock($handle, LOCK_UN);

            return $next;
        } finally {
            fclose($handle);
        }
    }

    private function path(string $key): string
    {
        return rtrim($this->directory, '/') . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $key) . '.json';
    }

    /** @return array<string, mixed>|null */
    private static function decode(string|false $raw): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null; // corrupt file: treated as closed, overwritten on next update
        }

        return is_array($decoded) ? $decoded : null;
    }
}

final class CircuitBreaker
{
    public const STATE_CLOSED    = 'closed';
    public const STATE_OPEN      = 'open';
    public const STATE_HALF_OPEN = 'half_open';

    private const KEY_PREFIX = 'medcare:circuit:';

    /** @var array<string, self> */
    private static array $instances = [];

    private static ?CircuitStateStore $sharedStore = null;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param (Closure(): float)|null $clock Wall-clock seconds (injectable for tests).
     */
    public function __construct(
        public readonly string $name,
        private readonly CircuitStateStore $store,
        public readonly int $failureThreshold = 5,
        public readonly float $failureWindow = 60.0,
        public readonly float $cooldown = 30.0,
        public readonly float $probeTimeout = 10.0,
        private readonly bool $enabled = true,
        ?Closure $clock = null,
    ) {
        self::assertValidName($name);

        if ($failureThreshold < 1 || $failureWindow <= 0 || $cooldown <= 0 || $probeTimeout <= 0) {
            throw new InvalidArgumentException('Circuit breaker thresholds must be positive.');
        }

        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Shared, environment-configured breaker for one dependency (one instance per process).
     */
    public static function for(string $name): self
    {
        self::assertValidName($name);

        return self::$instances[$name] ??= self::fromEnvironment($name);
    }

    /** Forget cached instances and the shared store (tests / long-running workers). */
    public static function resetRegistry(): void
    {
        self::$instances   = [];
        self::$sharedStore = null;
    }

    /**
     * True when the caller may contact the dependency now. In HALF_OPEN only the single
     * probe request gets true; it MUST then call recordSuccess() or recordFailure().
     */
    public function allowsRequest(): bool
    {
        if (!$this->enabled) {
            return true;
        }

        $state = $this->read();
        $now   = $this->now();

        if ($state['state'] === self::STATE_CLOSED) {
            return true;
        }

        if (!$this->probeDue($state, $now)) {
            return false;
        }

        // Cooldown elapsed (or a previous probe went silent): claim the single probe slot.
        $claimed  = false;
        $previous = null;

        $this->store->update($this->key(), function (?array $raw) use ($now, &$claimed, &$previous): array {
            $current  = self::normalise($raw);
            $previous = $current['state'];

            if ($current['state'] === self::STATE_CLOSED) {
                $claimed = true; // another worker closed it meanwhile

                return $current;
            }

            if (!$this->probeDue($current, $now)) {
                return $current; // another worker claimed the probe first
            }

            $claimed = true;

            return [...$current, 'state' => self::STATE_HALF_OPEN, 'probe_until' => $now + $this->probeTimeout];
        });

        if ($claimed && $previous === self::STATE_OPEN) {
            $this->logTransition(self::STATE_OPEN, self::STATE_HALF_OPEN);
        }

        return $claimed;
    }

    /** The dependency answered. Closes a HALF_OPEN circuit and clears CLOSED failure counts. */
    public function recordSuccess(): void
    {
        if (!$this->enabled) {
            return;
        }

        $state = $this->read();

        // Hot path: healthy circuit, nothing to write. OPEN: late success from a request
        // admitted before the circuit opened; not evidence enough to close it.
        if ($state['state'] === self::STATE_OPEN
            || ($state['state'] === self::STATE_CLOSED && $state['failures'] === 0)
        ) {
            return;
        }

        $previous = null;
        $this->store->update($this->key(), static function (?array $raw) use (&$previous): array {
            $current  = self::normalise($raw);
            $previous = $current['state'];

            return $current['state'] === self::STATE_OPEN ? $current : self::normalise(null);
        });

        if ($previous === self::STATE_HALF_OPEN) {
            $this->logTransition(self::STATE_HALF_OPEN, self::STATE_CLOSED);
        }
    }

    /** The dependency failed (connect error, timeout, lost connection). */
    public function recordFailure(): void
    {
        if (!$this->enabled) {
            return;
        }

        $now        = $this->now();
        $transition = null;

        $this->store->update($this->key(), function (?array $raw) use ($now, &$transition): array {
            $current = self::normalise($raw);

            switch ($current['state']) {
                case self::STATE_HALF_OPEN:
                    $transition = [self::STATE_HALF_OPEN, self::STATE_OPEN];

                    return [...self::normalise(null), 'state' => self::STATE_OPEN, 'opened_at' => $now];

                case self::STATE_OPEN:
                    return $current; // in-flight failure from before the circuit opened

                default:
                    if ($current['window_started_at'] <= 0.0 || $now - $current['window_started_at'] > $this->failureWindow) {
                        $current['failures']          = 1;
                        $current['window_started_at'] = $now;
                    } else {
                        $current['failures']++;
                    }

                    if ($current['failures'] >= $this->failureThreshold) {
                        $transition = [self::STATE_CLOSED, self::STATE_OPEN];

                        return [...self::normalise(null), 'state' => self::STATE_OPEN, 'opened_at' => $now];
                    }

                    return $current;
            }
        });

        if ($transition !== null) {
            $this->logTransition(...$transition);
        }
    }

    /** Stored state: closed | open | half_open. */
    public function state(): string
    {
        return $this->enabled ? $this->read()['state'] : self::STATE_CLOSED;
    }

    /**
     * Run $operation through the breaker.
     *
     * - Circuit open: $fallback(CircuitOpenException) is returned, or the exception is thrown.
     * - $operation throws and $isFailure($e) is true (default: every Throwable): a failure is
     *   recorded, then $fallback($e) is returned if given, otherwise $e is rethrown.
     * - $operation throws a NON-failure (business error): the dependency did answer, so a
     *   success is recorded and $e is always rethrown (never swallowed by the fallback).
     *
     * @template T
     * @param callable(): T $operation
     * @param (callable(Throwable): T)|null $fallback
     * @param (callable(Throwable): bool)|null $isFailure
     * @return T
     */
    public function call(callable $operation, ?callable $fallback = null, ?callable $isFailure = null): mixed
    {
        if (!$this->allowsRequest()) {
            $open = new CircuitOpenException($this->name);
            if ($fallback !== null) {
                return $fallback($open);
            }
            throw $open;
        }

        try {
            $result = $operation();
        } catch (Throwable $e) {
            if ($isFailure !== null && !$isFailure($e)) {
                $this->recordSuccess();
                throw $e;
            }

            $this->recordFailure();

            if ($fallback !== null) {
                return $fallback($e);
            }
            throw $e;
        }

        $this->recordSuccess();

        return $result;
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    private static function fromEnvironment(string $name): self
    {
        $upper = strtoupper($name);

        $setting = static function (string $suffix, float $default, float $min, float $max) use ($upper): float {
            $global = self::envNumber('CIRCUIT_BREAKER_' . $suffix, $default, $min, $max);

            return self::envNumber('CIRCUIT_' . $upper . '_' . $suffix, $global, $min, $max);
        };

        return new self(
            name: $name,
            store: self::sharedStore(),
            failureThreshold: (int) $setting('FAILURE_THRESHOLD', 5, 1, 1000),
            failureWindow: $setting('WINDOW', 60, 1, 3600),
            cooldown: $setting('COOLDOWN', 30, 1, 3600),
            probeTimeout: $setting('PROBE_TIMEOUT', 10, 1, 300),
            enabled: filter_var(self::env('CIRCUIT_BREAKER_ENABLED', '1'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        );
    }

    private static function sharedStore(): CircuitStateStore
    {
        if (self::$sharedStore !== null) {
            return self::$sharedStore;
        }

        $directory = self::env('CIRCUIT_BREAKER_DIR') ?: rtrim(sys_get_temp_dir(), '/') . '/medcare-circuit-breaker';

        $store = match (strtolower(self::env('CIRCUIT_BREAKER_STORE', 'auto'))) {
            'memory' => new InMemoryCircuitStateStore(),
            'file'   => new FileCircuitStateStore($directory),
            'apcu'   => ApcuCircuitStateStore::isAvailable() ? new ApcuCircuitStateStore() : new FileCircuitStateStore($directory),
            default  => match (true) {
                PHP_SAPI === 'cli'                     => new InMemoryCircuitStateStore(),
                ApcuCircuitStateStore::isAvailable()   => new ApcuCircuitStateStore(),
                default                                => new FileCircuitStateStore($directory),
            },
        };

        return self::$sharedStore = $store;
    }

    /** @return array{state: string, failures: int, window_started_at: float, opened_at: float, probe_until: float} */
    private function read(): array
    {
        return self::normalise($this->store->get($this->key()));
    }

    /**
     * Coerce stored data into a valid state; anything corrupt becomes a fresh CLOSED state.
     *
     * @param array<string, mixed>|null $raw
     * @return array{state: string, failures: int, window_started_at: float, opened_at: float, probe_until: float}
     */
    private static function normalise(?array $raw): array
    {
        $state = $raw['state'] ?? self::STATE_CLOSED;

        if (!in_array($state, [self::STATE_CLOSED, self::STATE_OPEN, self::STATE_HALF_OPEN], true)) {
            $state = self::STATE_CLOSED;
            $raw   = null;
        }

        $number = static fn (string $field): float => is_numeric($raw[$field] ?? null) ? (float) $raw[$field] : 0.0;

        return [
            'state'             => $state,
            'failures'          => max(0, (int) $number('failures')),
            'window_started_at' => $number('window_started_at'),
            'opened_at'         => $number('opened_at'),
            'probe_until'       => $number('probe_until'),
        ];
    }

    /** @param array{state: string, opened_at: float, probe_until: float} $state */
    private function probeDue(array $state, float $now): bool
    {
        return match ($state['state']) {
            self::STATE_OPEN      => $now >= $state['opened_at'] + $this->cooldown,
            self::STATE_HALF_OPEN => $now >= $state['probe_until'],
            default               => false,
        };
    }

    private function key(): string
    {
        return self::KEY_PREFIX . $this->name;
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    private function logTransition(string $from, string $to): void
    {
        error_log(sprintf('[CIRCUIT] %s | %s -> %s', $this->name, $from, $to));
    }

    private static function assertValidName(string $name): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) !== 1) {
            throw new InvalidArgumentException('Invalid circuit name.');
        }
    }

    private static function env(string $key, string $default = ''): string
    {
        $value = getenv($key);

        return trim($value === false ? $default : $value);
    }

    private static function envNumber(string $key, float $default, float $min, float $max): float
    {
        $value = self::env($key);

        return is_numeric($value) ? max($min, min($max, (float) $value)) : $default;
    }
}
