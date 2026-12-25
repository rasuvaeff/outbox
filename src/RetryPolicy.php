<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * @api
 */
final readonly class RetryPolicy
{
    public function __construct(
        private int $maxAttempts = 3,
        private int $delaySeconds = 60,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Max attempts must be at least 1');
        }

        if ($delaySeconds < 0) {
            throw new InvalidArgumentException('Delay seconds must be non-negative');
        }
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    public function getDelaySeconds(): int
    {
        return $this->delaySeconds;
    }

    public function shouldRetry(OutboxMessage $message): bool
    {
        if ($message->getStatus() === OutboxStatus::Published) {
            return false;
        }

        return $message->getAttempts() < $this->maxAttempts;
    }

    /**
     * For an attempt count, the instant a message must have been last
     * attempted at or before to be ready for another attempt now.
     *
     * `isReadyForRetry()` asks the question one message at a time; this asks it
     * once, as boundaries a storage can push into its own query. The two are
     * the same inequality — `lastAttemptAt + delay <= now` rearranged — so a
     * backend filtering on these thresholds selects exactly the messages the
     * per-message check would have accepted.
     *
     * The threshold of the highest key applies to every larger attempt count
     * as well. This policy waits the same delay after every attempt, so the map
     * has one entry; a storage must still read it as a map, because that is
     * what lets a policy with a growing delay come later without a new
     * storage contract.
     *
     * @return array<int, DateTimeImmutable> attempt count => latest
     *         `lastAttemptAt` that is ready at $now
     *
     * @see StorageInterface::claimReady()
     */
    public function readyThresholds(DateTimeImmutable $now): array
    {
        return [1 => $now->modify('-' . $this->delaySeconds . ' seconds')];
    }

    public function isReadyForRetry(OutboxMessage $message, DateTimeImmutable $now): bool
    {
        if (!$this->shouldRetry($message)) {
            return false;
        }

        $lastAttempt = $message->getLastAttemptAt();

        if ($lastAttempt === null) {
            return true;
        }

        $nextAttemptAt = $lastAttempt->modify('+' . $this->delaySeconds . ' seconds');

        return $now >= $nextAttemptAt;
    }
}
