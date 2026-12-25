<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\Outbox\DuplicateMessageException;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\Outbox\StorageInterface;

/**
 * The smallest storage that honours the contract. The two rules that matter:
 *
 * - save()/saveBatch() record a message and own the row;
 * - release(), markFailed() and markPublished() only ever update a row that
 *   exists, and the first two check the claim token.
 */
$storage = new class implements StorageInterface {
    /** @var array<string, OutboxMessage> */
    private array $messages = [];

    /** @var array<string, string> message id => token of the claim it is held under */
    private array $claims = [];

    private int $claimBatches = 0;

    public function save(OutboxMessage $message): void
    {
        $this->messages[$message->getId()] = $message->withClaimToken(null);
        unset($this->claims[$message->getId()]);
        echo "[Storage] Saved: {$message->getId()}\n";
    }

    public function saveBatch(array $messages): void
    {
        $ids = [];

        // new messages only, and all or nothing
        foreach ($messages as $message) {
            if (isset($this->messages[$message->getId()]) || isset($ids[$message->getId()])) {
                throw new DuplicateMessageException($message->getId());
            }

            $ids[$message->getId()] = true;
        }

        foreach ($messages as $message) {
            $this->save($message);
        }
    }

    public function findPending(array $types = [], int $limit = 1000): array
    {
        return array_slice($this->pending($types), 0, $limit);
    }

    /**
     * Concurrent workers must claim instead of reading: the transition to
     * Processing is what stops two workers from publishing the same message.
     * A message still waiting out its backoff is left alone; one that has no
     * attempts left is handed out so that the caller can fail it.
     */
    public function claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000): array
    {
        ksort($readyThresholds);

        $token = 'claim-' . ++$this->claimBatches;
        $claimed = [];

        foreach ($this->pending($types) as $message) {
            if (count($claimed) >= $limit) {
                break;
            }

            $lastAttemptAt = $message->getLastAttemptAt();

            if ($message->getAttempts() < $maxAttempts && $lastAttemptAt !== null && $readyThresholds !== []) {
                // the threshold for this attempt count: the highest key at or
                // below it, or the lowest key when the count is smaller still
                $threshold = reset($readyThresholds);

                foreach ($readyThresholds as $count => $candidate) {
                    if ($count <= $message->getAttempts()) {
                        $threshold = $candidate;
                    }
                }

                if ($lastAttemptAt > $threshold) {
                    continue;
                }
            }

            $processing = $message->withStatus(OutboxStatus::Processing);
            $this->messages[$message->getId()] = $processing;
            $this->claims[$message->getId()] = $token;
            $claimed[] = $processing->withClaimToken($token);
        }

        return $claimed;
    }

    public function release(OutboxMessage $message): bool
    {
        if (!$this->isProcessing($message) || !$this->holdsClaim($message)) {
            echo "[Storage] Refused release: {$message->getId()}\n";

            return false;
        }

        $this->settle($message, OutboxStatus::Pending);
        echo "[Storage] Released: {$message->getId()}\n";

        return true;
    }

    public function markPublished(OutboxMessage $message): void
    {
        // update-only, not fenced: a delivered message is delivered
        if (isset($this->messages[$message->getId()])) {
            $this->settle($message, OutboxStatus::Published);
            echo "[Storage] Marked published: {$message->getId()}\n";
        }
    }

    public function markPublishedBatch(array $messages): void
    {
        foreach ($messages as $message) {
            $this->markPublished($message);
        }
    }

    public function markFailed(OutboxMessage $message): bool
    {
        $status = ($this->messages[$message->getId()] ?? null)?->getStatus();
        $allowed = $message->getClaimToken() === null
            ? $status === OutboxStatus::Pending || $status === OutboxStatus::Processing
            : $status === OutboxStatus::Processing && $this->holdsClaim($message);

        if (!$allowed) {
            echo "[Storage] Refused markFailed: {$message->getId()}\n";

            return false;
        }

        $this->settle($message, OutboxStatus::Failed);
        echo "[Storage] Marked failed: {$message->getId()}\n";

        return true;
    }

    public function getById(string $id): ?OutboxMessage
    {
        return $this->messages[$id] ?? null;
    }

    public function forget(string $id): void
    {
        unset($this->messages[$id], $this->claims[$id]);
        echo "[Storage] Deleted: {$id}\n";
    }

    private function settle(OutboxMessage $message, OutboxStatus $status): void
    {
        $this->messages[$message->getId()] = $message->withStatus($status)->withClaimToken(null);
        unset($this->claims[$message->getId()]);
    }

    private function isProcessing(OutboxMessage $message): bool
    {
        return ($this->messages[$message->getId()] ?? null)?->getStatus() === OutboxStatus::Processing;
    }

    private function holdsClaim(OutboxMessage $message): bool
    {
        $token = $message->getClaimToken();

        return $token === null || ($this->claims[$message->getId()] ?? null) === $token;
    }

    /**
     * @param list<string> $types
     *
     * @return list<OutboxMessage>
     */
    private function pending(array $types): array
    {
        return array_values(
            array_filter(
                $this->messages,
                static fn(OutboxMessage $m): bool => $m->getStatus() === OutboxStatus::Pending
                    && ($types === [] || in_array($m->getType(), $types, true)),
            ),
        );
    }
};

$claimAll = static fn(): array => $storage->claimReady(
    now: new DateTimeImmutable('2026-06-01 12:00:00'),
    readyThresholds: (new RetryPolicy(maxAttempts: 3, delaySeconds: 0))->readyThresholds(new DateTimeImmutable('2026-06-01 12:00:00')),
    maxAttempts: 3,
    types: ['user.registered'],
);

$storage->save(OutboxMessage::create(type: 'user.registered', payload: '{"userId": 1}', id: 'delivered'));
// a message that mirrors a domain event carries that event's id, so a
// republish cannot produce a second id downstream
$storage->save(OutboxMessage::create(type: 'user.registered', payload: '{"userId": 2}', id: 'user-registered-2'));
$storage->save(OutboxMessage::create(type: 'user.registered', payload: '{"userId": 3}', id: 'erased'));

[$delivered, $retried, $erased] = $claimAll();
echo '[Worker] Claimed 3 under ' . $delivered->getClaimToken() . "\n";

$storage->markPublished($delivered);

// A delivery that failed: the message goes back with the attempt it spent.
$storage->release($retried->withAttempt(new DateTimeImmutable('2026-06-01 12:00:00')));

// The application erased the third message while the worker was still
// delivering it. Whatever the worker reports afterwards, the row stays gone.
$storage->forget('erased');
$storage->release($erased);
$storage->markPublished($erased);

echo '[Storage] erased is ' . ($storage->getById('erased') === null ? 'gone' : 'back') . "\n";
echo '[Storage] user-registered-2 is ' . ($storage->getById('user-registered-2')?->getStatus()->value ?? 'gone')
    . ' after ' . ($storage->getById('user-registered-2')?->getAttempts() ?? 0) . " attempt\n";
