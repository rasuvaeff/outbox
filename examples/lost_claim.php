<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\PublishException;
use Rasuvaeff\Outbox\RetryPolicy;

/**
 * A worker slower than the stale-claim threshold. While it is still talking to
 * the receiver, the operator's job releases its claim and a second worker
 * delivers the message. The first worker then times out — and its "put it
 * back, I failed" must not undo what the second one recorded.
 */
$clock = new class implements ClockInterface {
    public DateTimeImmutable $now;

    public function __construct()
    {
        $this->now = new DateTimeImmutable('2026-06-01 12:00:00');
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
};

$storage = new InMemoryStorage($clock);
$policy = new RetryPolicy(maxAttempts: 3, delaySeconds: 60);

$fastPublisher = new class implements PublisherInterface {
    public function publish(OutboxMessage $message): void
    {
        echo "[fast worker] delivered {$message->getId()}\n";
    }
};
$fastWorker = new Processor($storage, $fastPublisher, $policy, $clock);

$slowPublisher = new class ($storage, $clock, $fastWorker) implements PublisherInterface {
    public function __construct(
        private readonly InMemoryStorage $storage,
        private readonly object $clock,
        private readonly Processor $fastWorker,
    ) {}

    public function publish(OutboxMessage $message): void
    {
        echo "[slow worker] sending {$message->getId()} under {$message->getClaimToken()}...\n";

        // twenty minutes pass; the maintenance job runs, the other worker picks the message up
        $this->clock->now = $this->clock->now->modify('+20 minutes');
        $released = $this->storage->releaseStaleClaims($this->clock->now->modify('-15 minutes'));
        echo "[maintenance] released {$released} stale claim(s)\n";
        $this->fastWorker->process();

        throw new PublishException('the receiver timed out', $message);
    }
};
$slowWorker = new Processor($storage, $slowPublisher, $policy, $clock);

(new Outbox($storage, $clock))->record(type: 'order.created', payload: '{"orderId": 1}', id: 'order-1');

$result = $slowWorker->process();

echo "[slow worker] failed: {$result->failed}\n";
echo '[storage] order-1 is ' . ($storage->getById('order-1')?->getStatus()->value ?? 'gone') . "\n";
