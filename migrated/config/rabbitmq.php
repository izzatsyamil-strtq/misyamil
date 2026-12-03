<?php

declare(strict_types=1);

/**
 * MedCare CRM - RabbitMQ event publishing (PHP 8.3, ext-amqp).
 *
 * Publishes domain events to a durable topic exchange AFTER the database commit:
 *   queue_publish('billing.payment.recorded', $tenantId, ['invoice_id' => 42, ...]);
 *
 * Design:
 *  - FAIL OPEN. A broker outage never fails the business write: the error is logged and
 *    queue_publish() returns false. The connection is opened lazily (only when an event is
 *    published) and attempted at most once per request.
 *    Delivery is therefore at-most-once if the broker is down at publish time. For
 *    guaranteed delivery add a transactional outbox table (follow-up; needs a schema change).
 *  - DURABILITY. Durable exchange + durable queues + persistent messages + publisher
 *    confirms, so an ack means the broker has taken responsibility for the message.
 *    Rejected/expired messages go to a dead-letter exchange.
 *  - TENANT ISOLATION (CLAUDE.md rule 1). Every message carries tenant_id (body + header).
 *    Consumers must scope all work by it.
 *  - PCI DSS / PII (CLAUDE.md rule 2). Payloads carry identifiers and amounts only.
 *    queue_publish() refuses any payload containing a key from QUEUE_FORBIDDEN_KEYS.
 *  - CIRCUIT BREAKER (config/CircuitBreaker.php, circuit "rabbitmq"). Connect failures,
 *    publish errors and unconfirmed publishes are recorded across requests; while the
 *    circuit is open, queue_publish() returns false immediately (no connect attempt), so a
 *    broker outage cannot add RABBITMQ_TIMEOUT to every write request.
 *
 * Topology (declared idempotently on first publish of the request):
 *   exchange  RABBITMQ_EXCHANGE (topic, durable)          default "medcare.events"
 *   exchange  RABBITMQ_EXCHANGE.dlx (fanout, durable)
 *   queue     medcare.billing.payment_recorded  <- billing.payment.recorded
 *   queue     medcare.patients.created          <- patient.created
 *   queue     medcare.dead_letter               <- (all dead-lettered messages)
 *
 * Environment (see docker-compose.yml):
 *   RABBITMQ_HOST      empty = publishing disabled
 *   RABBITMQ_PORT      default 5672
 *   RABBITMQ_USER / RABBITMQ_PASSWORD   (never use "guest": it only works on localhost)
 *   RABBITMQ_VHOST     default "/"
 *   RABBITMQ_EXCHANGE  default "medcare.events"
 *   RABBITMQ_TIMEOUT   connect/read/write/confirm timeout in seconds, default 1.0
 *   QUEUE_ENABLED      default true when RABBITMQ_HOST is set; "0"/"false" disables
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

/** Payload keys that must never be published (card data, national id, raw PII). */
const QUEUE_FORBIDDEN_KEYS = [
    'card_number', 'card', 'pan', 'cvv', 'cvc', 'card_last4', 'expiry',
    'national_id', 'nric', 'address', 'dob', 'first_name', 'last_name', 'full_name',
    'email', 'phone', 'password', 'password_hash', 'notes', 'insurance_policy_no',
];

/** Queue name => routing key bound on the main exchange. */
const QUEUE_BINDINGS = [
    'medcare.billing.payment_recorded' => 'billing.payment.recorded',
    'medcare.patients.created'         => 'patient.created',
];

const QUEUE_DEAD_LETTER = 'medcare.dead_letter';

/**
 * @return array{host: string, port: int, user: string, password: string, vhost: string,
 *               exchange: string, timeout: float, enabled: bool}
 */
function rabbitmq_config(): array
{
    static $config = null;

    if ($config !== null) {
        return $config;
    }

    $env = static fn (string $key, string $default = ''): string
        => trim((string) (getenv($key) !== false ? getenv($key) : $default));

    $host    = $env('RABBITMQ_HOST');
    $enabled = filter_var($env('QUEUE_ENABLED', '1'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    $port    = $env('RABBITMQ_PORT', '5672');
    $timeout = $env('RABBITMQ_TIMEOUT', '1.0');

    $config = [
        'host'     => $host,
        'port'     => ctype_digit($port) ? (int) $port : 5672,
        'user'     => $env('RABBITMQ_USER'),
        'password' => $env('RABBITMQ_PASSWORD'),
        'vhost'    => $env('RABBITMQ_VHOST', '/') ?: '/',
        'exchange' => $env('RABBITMQ_EXCHANGE', 'medcare.events') ?: 'medcare.events',
        'timeout'  => is_numeric($timeout) ? max(0.1, (float) $timeout) : 1.0,
        'enabled'  => $enabled && $host !== '',
    ];

    return $config;
}

function queue_enabled(): bool
{
    return rabbitmq_config()['enabled'];
}

/**
 * Log a broker failure without credentials or message bodies.
 */
function rabbitmq_log_error(string $context, Throwable $e, ?string $routingKey = null, ?string $messageId = null): void
{
    $message = sprintf('[AMQP ERROR] %s | %s', $context, $e::class);

    if ($routingKey !== null) {
        $message .= ' | routing_key ' . $routingKey;
    }
    if ($messageId !== null) {
        $message .= ' | message_id ' . $messageId;
    }

    error_log($message);
}

/**
 * Return the shared channel (publisher confirms on, topology declared), or null when
 * publishing is disabled/unavailable. Pass $markDown = true after a failure; it also
 * records the failure on the "rabbitmq" circuit.
 */
function rabbitmq_channel(bool $markDown = false): ?AMQPChannel
{
    static $connection = null; // kept referenced for the channel's lifetime
    static $channel    = null;
    static $down       = false;

    if ($markDown) {
        $down       = true;
        $channel    = null;
        $connection = null;
        CircuitBreaker::for('rabbitmq')->recordFailure();

        return null;
    }

    if ($down || !queue_enabled()) {
        return null;
    }

    if ($channel instanceof AMQPChannel && $channel->isConnected()) {
        return $channel;
    }

    if (!extension_loaded('amqp')) {
        error_log('[AMQP ERROR] connect | ext-amqp is not loaded; publishing disabled');
        $down = true;

        return null;
    }

    $breaker = CircuitBreaker::for('rabbitmq');
    if (!$breaker->allowsRequest()) {
        // Circuit open: skip the broker (at-most-once, same as any other broker outage).
        $down = true;

        return null;
    }

    $cfg = rabbitmq_config();

    try {
        $conn = new AMQPConnection([
            'host'            => $cfg['host'],
            'port'            => $cfg['port'],
            'vhost'           => $cfg['vhost'],
            'login'           => $cfg['user'],
            'password'        => $cfg['password'],
            'connect_timeout' => $cfg['timeout'],
            'read_timeout'    => $cfg['timeout'],
            'write_timeout'   => $cfg['timeout'],
        ]);
        $conn->connect();

        $ch = new AMQPChannel($conn);
        $ch->confirmSelect();

        rabbitmq_declare_topology($ch);
    } catch (AMQPException $e) {
        rabbitmq_log_error('connect', $e);
        $breaker->recordFailure();
        $down = true;

        return null;
    }

    $breaker->recordSuccess();
    $connection = $conn;

    return $channel = $ch;
}

/**
 * Declare exchanges, queues and bindings. Idempotent; safe to call from workers too.
 *
 * @throws AMQPException
 */
function rabbitmq_declare_topology(AMQPChannel $channel): void
{
    $cfg = rabbitmq_config();
    $dlx = $cfg['exchange'] . '.dlx';

    $deadLetterExchange = new AMQPExchange($channel);
    $deadLetterExchange->setName($dlx);
    $deadLetterExchange->setType(AMQP_EX_TYPE_FANOUT);
    $deadLetterExchange->setFlags(AMQP_DURABLE);
    $deadLetterExchange->declareExchange();

    $deadLetterQueue = new AMQPQueue($channel);
    $deadLetterQueue->setName(QUEUE_DEAD_LETTER);
    $deadLetterQueue->setFlags(AMQP_DURABLE);
    $deadLetterQueue->declareQueue();
    $deadLetterQueue->bind($dlx, '');

    $exchange = new AMQPExchange($channel);
    $exchange->setName($cfg['exchange']);
    $exchange->setType(AMQP_EX_TYPE_TOPIC);
    $exchange->setFlags(AMQP_DURABLE);
    $exchange->declareExchange();

    foreach (QUEUE_BINDINGS as $queueName => $routingKey) {
        $queue = new AMQPQueue($channel);
        $queue->setName($queueName);
        $queue->setFlags(AMQP_DURABLE);
        $queue->setArguments(['x-dead-letter-exchange' => $dlx]);
        $queue->declareQueue();
        $queue->bind($cfg['exchange'], $routingKey);
    }
}

/**
 * Return the first forbidden key found anywhere in $payload, or null.
 *
 * @param array<array-key, mixed> $payload
 */
function queue_find_forbidden_key(array $payload): ?string
{
    foreach ($payload as $key => $value) {
        if (is_string($key) && in_array(strtolower($key), QUEUE_FORBIDDEN_KEYS, true)) {
            return $key;
        }
        if (is_array($value)) {
            $found = queue_find_forbidden_key($value);
            if ($found !== null) {
                return $found;
            }
        }
    }

    return null;
}

/**
 * Publish a tenant-scoped domain event. Call AFTER the database transaction commits.
 *
 * Returns true only when the broker confirmed (acked) the message. Never throws for
 * broker problems; the caller's write has already succeeded.
 *
 * @param array<string, scalar|null|array<array-key, scalar|null>> $data Identifiers and amounts only.
 */
function queue_publish(string $routingKey, int $tenantId, array $data): bool
{
    if ($tenantId <= 0 || preg_match('/^[a-z0-9_]+(?:\.[a-z0-9_]+){0,7}$/D', $routingKey) !== 1) {
        error_log('[AMQP ERROR] publish | invalid routing key or tenant');

        return false;
    }

    $forbidden = queue_find_forbidden_key($data);
    if ($forbidden !== null) {
        // Log the key name only, never the value.
        error_log(sprintf('[AMQP ERROR] publish refused | routing_key %s | forbidden payload key "%s"', $routingKey, $forbidden));

        return false;
    }

    $channel = rabbitmq_channel();
    if ($channel === null) {
        return false;
    }

    $messageId = bin2hex(random_bytes(16));

    try {
        $body = json_encode([
            'message_id'  => $messageId,
            'type'        => $routingKey,
            'occurred_at' => date(DATE_ATOM),
            'tenant_id'   => $tenantId,
            'data'        => $data,
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        $acked  = false;
        $nacked = false;
        // Returning false from a confirm callback ends waitForConfirm().
        $channel->setConfirmCallback(
            static function () use (&$acked): bool {
                $acked = true;

                return false;
            },
            static function () use (&$nacked): bool {
                $nacked = true;

                return false;
            },
        );

        $exchange = new AMQPExchange($channel);
        $exchange->setName(rabbitmq_config()['exchange']);
        $exchange->publish($body, $routingKey, AMQP_NOPARAM, [
            'content_type'  => 'application/json',
            'delivery_mode' => 2, // persistent
            'message_id'    => $messageId,
            'type'          => $routingKey,
            'timestamp'     => time(),
            'app_id'        => 'medcare-crm',
            'headers'       => ['tenant_id' => $tenantId],
        ]);

        $channel->waitForConfirm(rabbitmq_config()['timeout']);

        if (!$acked || $nacked) {
            error_log(sprintf('[AMQP ERROR] publish not confirmed | routing_key %s | message_id %s', $routingKey, $messageId));
            CircuitBreaker::for('rabbitmq')->recordFailure();

            return false;
        }

        CircuitBreaker::for('rabbitmq')->recordSuccess();

        return true;
    } catch (AMQPException $e) {
        rabbitmq_log_error('publish', $e, $routingKey, $messageId);
        rabbitmq_channel(markDown: true);

        return false;
    } catch (JsonException $e) {
        rabbitmq_log_error('publish', $e, $routingKey, $messageId);

        return false;
    }
}
