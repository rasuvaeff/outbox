<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox\Tests\Support;

use DateTimeImmutable;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\StorageInterface;

/**
 * A storage whose claim hands out messages still waiting out their backoff —
 * what a real one does when time moves between its query and the caller's
 * loop. The readiness check in the caller is what has to cope.
 */
final readonly class EagerStorage implements StorageInterface
{
    public function __construct(
        private InMemoryStorage $inner,
    ) {}

    #[\Override]
    public function save(OutboxMessage $message): void
    {
        $this->inner->save($message);
    }

    #[\Override]
    public function saveBatch(array $messages): void
    {
        $this->inner->saveBatch($messages);
    }

    #[\Override]
    public function findPending(array $types = [], int $limit = 1000): array
    {
        return $this->inner->findPending($types, $limit);
    }

    #[\Override]
    public function claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000): array
    {
        // no thresholds: nothing is held back for its delay
        return $this->inner->claimReady($now, [], $maxAttempts, $types, $limit);
    }

    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        return $this->inner->release($message);
    }

    #[\Override]
    public function markPublished(OutboxMessage $message): void
    {
        $this->inner->markPublished($message);
    }

    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        $this->inner->markPublishedBatch($messages);
    }

    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        return $this->inner->markFailed($message);
    }

    #[\Override]
    public function getById(string $id): ?OutboxMessage
    {
        return $this->inner->getById($id);
    }
}
