<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

use ArrayIterator;
use Countable;
use DateTimeImmutable;
use IteratorAggregate;
use Traversable;

/**
 * A storage for tests and single-process tools. It follows the same contract
 * as a database backend — update-only worker writes, claim tokens, stale
 * claims — so code exercised against it meets the same refusals.
 *
 * @api
 *
 * @implements IteratorAggregate<string, OutboxMessage>
 */
final class InMemoryStorage implements ManageableStorageInterface, IteratorAggregate, Countable
{
    /** @var array<string, OutboxMessage> stored without a claim token */
    private array $messages = [];

    /** @var array<string, array{token: non-empty-string, at: DateTimeImmutable}> */
    private array $claims = [];

    /** @var int<0, max> */
    private int $claimBatches = 0;

    #[\Override]
    public function save(OutboxMessage $message): void
    {
        $id = $message->getId();
        $this->messages[$id] = $message->getClaimToken() === null ? $message : $message->withClaimToken(null);
        unset($this->claims[$id]);
    }

    #[\Override]
    public function saveBatch(array $messages): void
    {
        $ids = [];

        // all or nothing, as one INSERT of a database backend is
        foreach ($messages as $message) {
            $id = $message->getId();

            if (isset($this->messages[$id]) || isset($ids[$id])) {
                throw new DuplicateMessageException($id);
            }

            $ids[$id] = true;
        }

        foreach ($messages as $message) {
            $this->save($message);
        }
    }

    #[\Override]
    public function findPending(
        array $types = [],
        int $limit = 1000,
    ): array {
        return $this->findByStatus(OutboxStatus::Pending, $types, $limit);
    }

    #[\Override]
    public function findFailed(
        array $types = [],
        int $limit = 1000,
    ): array {
        return $this->findByStatus(OutboxStatus::Failed, $types, $limit);
    }

    #[\Override]
    public function requeue(OutboxMessage $message): bool
    {
        $id = $message->getId();
        $stored = $this->messages[$id] ?? null;

        if ($stored === null || $stored->getStatus() !== OutboxStatus::Failed) {
            return false;
        }

        $this->messages[$id] = $stored->withAttemptsReset();

        return true;
    }

    #[\Override]
    public function stats(): OutboxStats
    {
        $counts = [
            OutboxStatus::Pending->value => 0,
            OutboxStatus::Processing->value => 0,
            OutboxStatus::Published->value => 0,
            OutboxStatus::Failed->value => 0,
        ];
        $oldestPending = null;

        foreach ($this->messages as $message) {
            $counts[$message->getStatus()->value]++;

            if ($message->getStatus() === OutboxStatus::Pending
                && ($oldestPending === null || $message->getCreatedAt() < $oldestPending)
            ) {
                $oldestPending = $message->getCreatedAt();
            }
        }

        return new OutboxStats(
            pending: $counts[OutboxStatus::Pending->value],
            processing: $counts[OutboxStatus::Processing->value],
            published: $counts[OutboxStatus::Published->value],
            failed: $counts[OutboxStatus::Failed->value],
            oldestPendingCreatedAt: $oldestPending,
        );
    }

    #[\Override]
    public function claimReady(
        DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        array $types = [],
        int $limit = 1000,
    ): array {
        // one token per call, as a database backend writes one per UPDATE; a
        // counter keeps runs against this storage reproducible
        $token = 'claim-' . ($this->claimBatches + 1);
        $eligible = array_filter(
            $this->inClaimOrder(),
            fn(OutboxMessage $message): bool => $message->getStatus() === OutboxStatus::Pending
                && $this->hasType($message, $types)
                && $this->isReady($message, $readyThresholds, $maxAttempts),
        );
        $claimed = [];

        foreach (\array_slice($eligible, 0, $limit) as $message) {
            $id = $message->getId();
            $processing = $message->withStatus(OutboxStatus::Processing);
            $this->messages[$id] = $processing;
            $this->claims[$id] = ['token' => $token, 'at' => $now];
            $claimed[] = $processing->withClaimToken($token);
        }

        if ($claimed !== []) {
            $this->claimBatches++;
        }

        return $claimed;
    }

    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        $id = $message->getId();
        $stored = $this->messages[$id] ?? null;

        if ($stored === null || $stored->getStatus() !== OutboxStatus::Processing || !$this->holdsClaim($message)) {
            return false;
        }

        $this->messages[$id] = $message->withStatus(OutboxStatus::Pending)->withClaimToken(null);
        unset($this->claims[$id]);

        return true;
    }

    #[\Override]
    public function markPublished(OutboxMessage $message): void
    {
        $id = $message->getId();

        if (!isset($this->messages[$id])) {
            return;
        }

        $this->messages[$id] = $message->withStatus(OutboxStatus::Published)->withClaimToken(null);
        unset($this->claims[$id]);
    }

    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        foreach ($messages as $message) {
            $this->markPublished($message);
        }
    }

    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        $id = $message->getId();
        $stored = $this->messages[$id] ?? null;

        if ($stored === null) {
            return false;
        }

        $status = $stored->getStatus();
        $allowed = $message->getClaimToken() === null
            ? $status === OutboxStatus::Pending || $status === OutboxStatus::Processing
            : $status === OutboxStatus::Processing && $this->holdsClaim($message);

        if (!$allowed) {
            return false;
        }

        $this->messages[$id] = $message->withStatus(OutboxStatus::Failed)->withClaimToken(null);
        unset($this->claims[$id]);

        return true;
    }

    #[\Override]
    public function getById(string $id): ?OutboxMessage
    {
        return $this->messages[$id] ?? null;
    }

    #[\Override]
    public function findStaleClaims(
        DateTimeImmutable $claimedBefore,
        int $limit = 1000,
    ): array {
        $matching = array_filter(
            $this->inClaimOrder(),
            fn(OutboxMessage $message): bool => $this->isStale($message, $claimedBefore),
        );

        return \array_slice($matching, 0, $limit);
    }

    #[\Override]
    public function releaseStaleClaims(
        DateTimeImmutable $claimedBefore,
        int $limit = 1000,
    ): int {
        $released = 0;

        foreach ($this->findStaleClaims($claimedBefore, $limit) as $message) {
            $id = $message->getId();
            $this->messages[$id] = $message->withStatus(OutboxStatus::Pending);
            unset($this->claims[$id]);
            $released++;
        }

        return $released;
    }

    #[\Override]
    public function deleteByStatus(OutboxStatus $status, ?DateTimeImmutable $olderThan = null): int
    {
        return $this->delete(
            static fn(OutboxMessage $message): bool => $message->getStatus() === $status
                && ($olderThan === null || $message->getCreatedAt() < $olderThan),
        );
    }

    #[\Override]
    public function deleteByAggregate(array $aggregateIds, array $types = []): int
    {
        return $this->delete(
            fn(OutboxMessage $message): bool => in_array($message->getAggregateId(), $aggregateIds, strict: true)
                && $this->hasType($message, $types),
        );
    }

    #[\Override]
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->messages);
    }

    #[\Override]
    public function count(): int
    {
        return count($this->messages);
    }

    public function clear(): void
    {
        $this->messages = [];
        $this->claims = [];
        $this->claimBatches = 0;
    }

    /**
     * @param list<string> $types
     *
     * @return list<OutboxMessage>
     */
    private function findByStatus(OutboxStatus $status, array $types, int $limit): array
    {
        $matching = array_filter(
            $this->inClaimOrder(),
            fn(OutboxMessage $message): bool => $message->getStatus() === $status && $this->hasType($message, $types),
        );

        return \array_slice($matching, 0, $limit);
    }

    /**
     * @param callable(OutboxMessage): bool $matches
     *
     * @return int<0, max>
     */
    private function delete(callable $matches): int
    {
        $deleted = 0;

        foreach ($this->messages as $id => $message) {
            if ($matches($message)) {
                unset($this->messages[$id], $this->claims[$id]);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @param list<string> $types
     */
    private function hasType(OutboxMessage $message, array $types): bool
    {
        return $types === [] || in_array($message->getType(), $types, strict: true);
    }

    /**
     * A copy without a token is not fenced; a copy with one must name the
     * claim the row is held under right now.
     */
    private function holdsClaim(OutboxMessage $message): bool
    {
        $token = $message->getClaimToken();

        return $token === null || ($this->claims[$message->getId()]['token'] ?? null) === $token;
    }

    private function isStale(OutboxMessage $message, DateTimeImmutable $claimedBefore): bool
    {
        if ($message->getStatus() !== OutboxStatus::Processing) {
            return false;
        }

        $claim = $this->claims[$message->getId()] ?? null;

        return $claim === null || $claim['at'] < $claimedBefore;
    }

    /**
     * Higher priority first, then oldest first: the order a backend's
     * `ORDER BY priority DESC, created_at ASC` produces.
     *
     * @return list<OutboxMessage>
     */
    private function inClaimOrder(): array
    {
        $ordered = $this->messages;
        usort(
            $ordered,
            static fn(OutboxMessage $a, OutboxMessage $b): int => [$b->getPriority(), $a->getCreatedAt()] <=> [$a->getPriority(), $b->getCreatedAt()],
        );

        return $ordered;
    }

    /**
     * @param array<int, DateTimeImmutable> $readyThresholds
     */
    private function isReady(OutboxMessage $message, array $readyThresholds, int $maxAttempts): bool
    {
        $attempts = $message->getAttempts();
        $lastAttemptAt = $message->getLastAttemptAt();

        if ($attempts >= $maxAttempts || !$lastAttemptAt instanceof DateTimeImmutable) {
            return true;
        }

        if ($readyThresholds === []) {
            return true;
        }

        ksort($readyThresholds);
        // below the lowest key the lowest threshold applies
        $applicable = reset($readyThresholds);

        // otherwise the highest key at or below this attempt count wins: the
        // map ends where the delay stopped growing
        foreach ($readyThresholds as $count => $threshold) {
            if ($count <= $attempts) {
                $applicable = $threshold;
            }
        }

        return $lastAttemptAt <= $applicable;
    }
}
