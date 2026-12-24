<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox\Tests\Support;

use DateTimeImmutable;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStats;
use Rasuvaeff\Outbox\OutboxStatus;

/**
 * Stateful-test harness around an {@see InMemoryStorage}: it remembers the ids of
 * saved messages in order so a publish/fail command can target one by index.
 *
 * The system under test for the model-based property in
 * {@see \Rasuvaeff\Outbox\Tests\InMemoryStorageTest}.
 */
final class OutboxHarness
{
    private readonly InMemoryStorage $storage;

    /** @var list<string> */
    private array $ids = [];

    private int $seq = 0;

    public function __construct()
    {
        $this->storage = new InMemoryStorage();
    }

    public function save(): void
    {
        $message = OutboxMessage::create(
            type: 'evt',
            payload: 'payload-' . $this->seq,
            createdAt: new DateTimeImmutable('@' . $this->seq),
        );
        ++$this->seq;

        $this->storage->save($message);
        $this->ids[] = $message->getId();
    }

    public function claim(): void
    {
        $this->storage->claimReady(readyThreshold: new DateTimeImmutable('@4102444800'), maxAttempts: 1000);
    }

    public function publish(int $index): void
    {
        $message = $this->messageAt($index);

        if ($message !== null) {
            $this->storage->markPublished($message);
        }
    }

    public function fail(int $index): void
    {
        $message = $this->messageAt($index);

        if ($message !== null) {
            $this->storage->markFailed($message);
        }
    }

    public function requeue(int $index): void
    {
        $message = $this->messageAt($index);

        if ($message !== null) {
            $this->storage->requeue($message);
        }
    }

    public function stats(): OutboxStats
    {
        return $this->storage->stats();
    }

    /**
     * The `createdAt` of the oldest message that is currently Pending, in
     * save order — what {@see OutboxStats::$oldestPendingCreatedAt} must
     * report.
     */
    public function oldestPendingCreatedAt(): ?DateTimeImmutable
    {
        foreach ($this->ids as $id) {
            $message = $this->storage->getById($id);

            if ($message?->getStatus() === OutboxStatus::Pending) {
                return $message->getCreatedAt();
            }
        }

        return null;
    }

    /**
     * The status of every saved message, in save order — mirrors the model.
     *
     * @return list<string>
     */
    public function statuses(): array
    {
        return array_map(
            fn(string $id): string => ($this->storage->getById($id)?->getStatus() ?? OutboxStatus::Pending)->value,
            $this->ids,
        );
    }

    public function pendingCount(): int
    {
        return count($this->storage->findPending());
    }

    private function messageAt(int $index): ?OutboxMessage
    {
        if ($index < 0 || $index >= count($this->ids)) {
            return null;
        }

        return $this->storage->getById($this->ids[$index]);
    }
}
