<?php

declare(strict_types=1);

namespace MedCare\Tests;

use CircuitBreaker;
use CircuitOpenException;
use FileCircuitStateStore;
use InMemoryCircuitStateStore;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

// File scope (not setUpBeforeClass) so #[CoversClass] targets exist even with a stale classmap.
require_once dirname(__DIR__) . '/config/CircuitBreaker.php';

/**
 * Unit tests for config/CircuitBreaker.php. No network, no database: a fake clock drives
 * the state machine and the in-memory / file stores hold state.
 */
#[CoversClass(CircuitBreaker::class)]
#[CoversClass(InMemoryCircuitStateStore::class)]
#[CoversClass(FileCircuitStateStore::class)]
#[CoversClass(CircuitOpenException::class)]
#[Group('unit')]
#[Group('resilience')]
final class CircuitBreakerTest extends TestCase
{
    private float $now = 1_000_000.0;

    private ?string $errorLog = null;

    protected function setUp(): void
    {
        // Transition logs go to a temp file instead of STDERR during the run.
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'cb-log-');
        ini_set('error_log', $this->errorLog);
        CircuitBreaker::resetRegistry();
    }

    protected function tearDown(): void
    {
        ini_restore('error_log');
        if ($this->errorLog !== null && is_file($this->errorLog)) {
            unlink($this->errorLog);
        }
        CircuitBreaker::resetRegistry();
    }

    private function breaker(?\CircuitStateStore $store = null, int $threshold = 3): CircuitBreaker
    {
        return new CircuitBreaker(
            name: 'test_dep',
            store: $store ?? new InMemoryCircuitStateStore(),
            failureThreshold: $threshold,
            failureWindow: 60.0,
            cooldown: 30.0,
            probeTimeout: 10.0,
            clock: fn (): float => $this->now,
        );
    }

    public function testStartsClosedAndAllowsRequests(): void
    {
        $breaker = $this->breaker();

        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
        self::assertTrue($breaker->allowsRequest());
    }

    public function testOpensAfterThresholdFailuresWithinWindow(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure();
        $breaker->recordFailure();
        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());

        $breaker->recordFailure();
        self::assertSame(CircuitBreaker::STATE_OPEN, $breaker->state());
        self::assertFalse($breaker->allowsRequest());
    }

    public function testFailuresOutsideWindowDoNotAccumulate(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure();
        $breaker->recordFailure();
        $this->now += 61.0; // window expired: counting restarts
        $breaker->recordFailure();

        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
    }

    public function testSuccessWhileClosedResetsFailureCount(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordSuccess();
        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
    }

    public function testAllowsExactlyOneProbeAfterCooldown(): void
    {
        $store = new InMemoryCircuitStateStore();
        $this->tripOpen($this->breaker($store));

        $this->now += 29.0;
        self::assertFalse($this->breaker($store)->allowsRequest(), 'still cooling down');

        $this->now += 1.0;
        $workerA = $this->breaker($store);
        $workerB = $this->breaker($store);

        self::assertTrue($workerA->allowsRequest(), 'first caller becomes the probe');
        self::assertSame(CircuitBreaker::STATE_HALF_OPEN, $workerA->state());
        self::assertFalse($workerB->allowsRequest(), 'second caller is rejected while the probe runs');
    }

    public function testSuccessfulProbeClosesCircuit(): void
    {
        $breaker = $this->breaker();
        $this->tripOpen($breaker);
        $this->now += 30.0;

        self::assertTrue($breaker->allowsRequest());
        $breaker->recordSuccess();

        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
        self::assertTrue($breaker->allowsRequest());
    }

    public function testFailedProbeReopensForAFullCooldown(): void
    {
        $breaker = $this->breaker();
        $this->tripOpen($breaker);
        $this->now += 30.0;

        self::assertTrue($breaker->allowsRequest());
        $breaker->recordFailure();

        self::assertSame(CircuitBreaker::STATE_OPEN, $breaker->state());
        $this->now += 29.0;
        self::assertFalse($breaker->allowsRequest());
        $this->now += 1.0;
        self::assertTrue($breaker->allowsRequest());
    }

    public function testSilentProbeIsReplacedAfterProbeTimeout(): void
    {
        $breaker = $this->breaker();
        $this->tripOpen($breaker);
        $this->now += 30.0;

        self::assertTrue($breaker->allowsRequest()); // probe claimed, never reports back
        $this->now += 9.0;
        self::assertFalse($breaker->allowsRequest());
        $this->now += 1.0;
        self::assertTrue($breaker->allowsRequest(), 'a new probe is allowed after probeTimeout');
    }

    public function testLateSuccessDoesNotCloseAnOpenCircuit(): void
    {
        $breaker = $this->breaker();
        $this->tripOpen($breaker);

        $breaker->recordSuccess(); // request admitted before the circuit opened

        self::assertSame(CircuitBreaker::STATE_OPEN, $breaker->state());
    }

    public function testCallUsesFallbackWhenOpen(): void
    {
        $breaker = $this->breaker();
        $this->tripOpen($breaker);
        $operationRan = false;

        $result = $breaker->call(
            function () use (&$operationRan): string {
                $operationRan = true;

                return 'live';
            },
            fallback: static fn (\Throwable $e): string => $e instanceof CircuitOpenException ? 'fallback' : 'wrong',
        );

        self::assertSame('fallback', $result);
        self::assertFalse($operationRan);
    }

    public function testCallThrowsCircuitOpenExceptionWithoutFallback(): void
    {
        $breaker = $this->breaker();
        $this->tripOpen($breaker);

        $this->expectException(CircuitOpenException::class);
        $breaker->call(static fn (): string => 'live');
    }

    public function testCircuitOpenExceptionIsARuntimeException(): void
    {
        // Pages catch RuntimeException from db_connect(); an open circuit must be caught the same way.
        self::assertInstanceOf(RuntimeException::class, new CircuitOpenException('mysql'));
    }

    public function testCallRecordsInfrastructureFailures(): void
    {
        $breaker = $this->breaker(threshold: 2);

        for ($i = 0; $i < 2; $i++) {
            $breaker->call(
                static fn (): never => throw new RuntimeException('connect timeout'),
                fallback: static fn (): string => 'fallback',
            );
        }

        self::assertSame(CircuitBreaker::STATE_OPEN, $breaker->state());
    }

    public function testCallDoesNotCountOrSwallowBusinessErrors(): void
    {
        $breaker   = $this->breaker(threshold: 1);
        $isFailure = static fn (\Throwable $e): bool => !$e instanceof LogicException;

        try {
            $breaker->call(
                static fn (): never => throw new LogicException('validation failed'),
                fallback: static fn (): string => 'must not be used',
                isFailure: $isFailure,
            );
            self::fail('Business error must be rethrown, not replaced by the fallback.');
        } catch (LogicException) {
            // expected
        }

        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
    }

    public function testDisabledBreakerAlwaysAllows(): void
    {
        $breaker = new CircuitBreaker(
            name: 'test_dep',
            store: new InMemoryCircuitStateStore(),
            failureThreshold: 1,
            enabled: false,
            clock: fn (): float => $this->now,
        );

        $breaker->recordFailure();

        self::assertTrue($breaker->allowsRequest());
        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
    }

    public function testCorruptStateIsTreatedAsClosed(): void
    {
        $store = new InMemoryCircuitStateStore();
        $store->update('medcare:circuit:test_dep', static fn (): array => ['state' => 'bogus', 'failures' => 'x']);

        self::assertTrue($this->breaker($store)->allowsRequest());
        self::assertSame(CircuitBreaker::STATE_CLOSED, $this->breaker($store)->state());
    }

    public function testFileStoreSharesStateBetweenInstances(): void
    {
        $directory = sys_get_temp_dir() . '/medcare-cb-test-' . bin2hex(random_bytes(6));

        try {
            $this->tripOpen($this->breaker(new FileCircuitStateStore($directory)));

            // A different instance (as another Apache worker would have) sees the open circuit.
            self::assertFalse($this->breaker(new FileCircuitStateStore($directory))->allowsRequest());
        } finally {
            array_map('unlink', glob($directory . '/*.json') ?: []);
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testRejectsInvalidCircuitName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CircuitBreaker::for('Bad Name!');
    }

    public function testForReturnsSharedInstanceConfiguredFromEnvironment(): void
    {
        putenv('CIRCUIT_TEST_ENV_FAILURE_THRESHOLD=7');

        try {
            $breaker = CircuitBreaker::for('test_env');

            self::assertSame($breaker, CircuitBreaker::for('test_env'));
            self::assertSame(7, $breaker->failureThreshold);
        } finally {
            putenv('CIRCUIT_TEST_ENV_FAILURE_THRESHOLD');
        }
    }

    private function tripOpen(CircuitBreaker $breaker): void
    {
        for ($i = 0; $i < $breaker->failureThreshold; $i++) {
            $breaker->recordFailure();
        }
        self::assertSame(CircuitBreaker::STATE_OPEN, $breaker->state());
    }
}
