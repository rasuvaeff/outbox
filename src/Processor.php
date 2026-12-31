<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @api
 */
final readonly class Processor
{
    /**
     * @param list<string>|null $types the message types this processor claims;
     *                                 null = every type in the storage. Several
     *                                 consumers sharing one storage each name
     *                                 their own types, or one of them
     *                                 acknowledges what another was supposed to
     *                                 deliver. An empty list is a scope with
     *                                 nothing in it: the processor claims
     *                                 nothing. A list computed at runtime — the
     *                                 types that have a subscriber — may well
     *                                 come out empty, and reading that as
     *                                 "every type" would hand this processor
     *                                 exactly the messages it has no use for
     */
    public function __construct(
        private StorageInterface $storage,
        private PublisherInterface $publisher,
        private RetryPolicy $retryPolicy,
        private ClockInterface $clock,
        private int $batchSize = 100,
        private LoggerInterface $logger = new NullLogger(),
        private ?array $types = null,
    ) {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be at least 1');
        }

        foreach ($types ?? [] as $type) {
            if ($type === '') {
                throw new InvalidArgumentException('Message type must not be empty');
            }
        }
    }

    /**
     * Publishes one claimed batch.
     *
     * Every message the batch claimed leaves `Processing`: published, released
     * back to `Pending` for a later retry, or marked `Failed` once the
     * {@see RetryPolicy} has no attempts left. That holds for the exceptional
     * path too — whatever aborts the batch, the message it was on gets its
     * outcome recorded (an attempt that started counts) and the messages it
     * claimed but never attempted are released, all before the exception
     * propagates.
     *
     * Those writes reach for the same storage that may be the reason the batch
     * aborted, so each gets a second try: a single failed call — a deadlock, a
     * serialization failure, a dropped connection — does not strand a row. A
     * storage that keeps failing cannot be told anything, and those rows stay
     * `Processing` until it comes back and someone moves them. What the abort
     * path does guarantee is that its own failures are logged rather than
     * thrown — the caller receives the exception that aborted the batch, never
     * one raised while reacting to it. A logger that throws changes nothing
     * either: its exceptions are dropped.
     *
     * @throws \Throwable whatever the publisher threw that was not a
     *                    {@see PublishException}, or whatever the storage threw
     *                    while recording the outcome of a message
     */
    public function process(): ProcessingResult
    {
        $now = $this->clock->now();
        $messages = $this->claimBatch($now);
        $published = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($messages as $index => $message) {
            // How to record this message's outcome if the batch aborts before
            // that record is made. Set before every write, so a write that
            // throws leaves behind exactly the outcome it failed to record.
            $settle = function () use ($message): void {
                $this->putBack($message);
            };

            try {
                // Attempts already spent: this message is not waiting for
                // anything, it is done. Releasing it back to Pending — which a
                // plain isReadyForRetry() check does — makes it circle claim ->
                // skip -> release forever, invisible to an alert watching Failed.
                if (!$this->retryPolicy->shouldRetry($message)) {
                    $this->terminateExhausted($message);
                    $failed++;

                    continue;
                }

                if (!$this->retryPolicy->isReadyForRetry($message, $now)) {
                    $this->giveBack($message);
                    $skipped++;

                    continue;
                }

                $message = $message->withAttempt($now);
                $attempted = $message;
                // From here on the attempt counts, whatever ends it.
                $settle = function () use ($attempted): void {
                    $this->persistFailure($attempted);
                };

                try {
                    $this->publisher->publish($message);
                } catch (PublishException $e) {
                    $this->warn('Failed to publish outbox message', [
                        'messageId' => $message->getId(),
                        'attempts' => $message->getAttempts(),
                        'terminal' => $e->isTerminal(),
                        'error' => $e->getMessage(),
                    ]);

                    if ($e->isTerminal()) {
                        // The publisher knows no retry can fix this; spending
                        // the remaining attempts would only delay the alert.
                        $settle = function () use ($attempted): void {
                            $this->fail($attempted);
                        };
                        $this->fail($message);
                    } else {
                        $this->persistFailure($message);
                    }

                    $failed++;

                    continue;
                } catch (\Throwable $e) {
                    // A publisher that lets something other than
                    // PublishException escape is a bug, and this method rethrows
                    // it rather than pretending the delivery merely failed.
                    $this->error('Outbox publisher threw an unexpected exception', [
                        'messageId' => $message->getId(),
                        'attempts' => $message->getAttempts(),
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                    ]);

                    throw $e;
                }

                $settle = function () use ($attempted): void {
                    $this->acknowledgeAgain($attempted);
                };

                try {
                    $this->storage->markPublished($message);
                } catch (\Throwable $e) {
                    // The message reached its consumer; only the record of that
                    // did not. Blaming the publisher here sends an operator to
                    // debug the wrong component during a storage incident.
                    //
                    // The acknowledgement gets a second try below. If that one
                    // fails too, the message goes back to Pending and a later
                    // run will publish it again: this package delivers at least
                    // once, and the message id is the consumer's deduplication
                    // key. The alternative — leaving it Processing — is a row
                    // nothing in this API can move.
                    $this->error('Outbox message was published but could not be marked published', [
                        'messageId' => $message->getId(),
                        'attempts' => $message->getAttempts(),
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                    ]);

                    throw $e;
                }

                $published++;
            } catch (\Throwable $e) {
                // Whatever ended this message, it is still claimed, and so is
                // the rest of the batch: nothing in this API would move them out
                // of Processing on its own. The write that just failed may well
                // have been a one-off — a deadlock, a serialization failure —
                // so the current message gets its outcome recorded again.
                $this->settleDuringAbort($settle, $message);
                $this->release(\array_slice($messages, $index + 1));

                throw $e;
            }
        }

        return new ProcessingResult(
            published: $published,
            failed: $failed,
            skipped: $skipped,
        );
    }

    /**
     * Claims a batch, letting the storage apply the retry policy itself when it
     * can.
     *
     * The `isReadyForRetry()` check in the loop above stays either way. It is
     * not redundant with the pushdown: a plain {@see StorageInterface} has no
     * way to honour it, and one that does may still hand back more than asked —
     * time moves between the query and this loop. The pushdown removes work; it
     * is not what makes the result correct.
     *
     * @return list<OutboxMessage>
     */
    private function claimBatch(DateTimeImmutable $now): array
    {
        // the storage reads an empty list as "all types"; here it is a scope
        // that holds none
        if ($this->types === []) {
            return [];
        }

        return $this->storage->claimReady(
            now: $now,
            readyThresholds: $this->retryPolicy->readyThresholds($now),
            maxAttempts: $this->retryPolicy->getMaxAttempts(),
            types: $this->types ?? [],
            limit: $this->batchSize,
        );
    }

    /**
     * Applies the retry policy to a message whose delivery did not complete.
     */
    private function persistFailure(OutboxMessage $message): void
    {
        if ($this->retryPolicy->shouldRetry($message)) {
            $this->giveBack($message);

            return;
        }

        $this->fail($message);
    }

    /**
     * A delivered message whose acknowledgement failed: the same write once
     * more, or a deadlock on the last attempt would leave a delivered message
     * `Failed`. Only when it fails again is the attempt recorded as any other.
     */
    private function acknowledgeAgain(OutboxMessage $message): void
    {
        try {
            $this->storage->markPublished($message);
        } catch (\Throwable) {
            $this->persistFailure($message);
        }
    }

    /**
     * Records the current message's outcome on a batch that is already
     * aborting. The write gets a second try: the first one failing is how the
     * batch got here, and a single failed call is not a storage that is down.
     * Failures are logged rather than thrown — they would otherwise replace the
     * exception the caller needs to see with a symptom of it.
     *
     * @param Closure(): void $write
     */
    private function settleDuringAbort(Closure $write, OutboxMessage $message): void
    {
        if (!$this->tryDuringAbort($write, $message, 'Failed to persist an outbox message while aborting the batch')) {
            $this->tryDuringAbort($write, $message, 'Failed to persist an outbox message while aborting the batch');
        }
    }

    /**
     * Puts back messages this batch claimed but never attempted. One that
     * arrived with no attempts left is terminated rather than saved as
     * `Pending` — exactly what the loop above would have done on reaching it,
     * and the only way the release does not recreate the state this class
     * exists to avoid.
     *
     * Each message is released independently, with the same second try as
     * the current message; a failure is logged, not thrown: the storage may
     * well be what aborted the batch, and the caller must still receive that
     * original exception.
     *
     * @param list<OutboxMessage> $messages
     */
    private function release(array $messages): void
    {
        foreach ($messages as $message) {
            $putBack = function () use ($message): void {
                $this->putBack($message);
            };

            if (!$this->tryDuringAbort($putBack, $message, 'Failed to release a claimed outbox message')) {
                $this->tryDuringAbort($putBack, $message, 'Failed to release a claimed outbox message');
            }
        }
    }

    /**
     * @param Closure(): void $write
     */
    private function tryDuringAbort(Closure $write, OutboxMessage $message, string $failure): bool
    {
        try {
            $write();

            return true;
        } catch (\Throwable $e) {
            $this->error($failure, [
                'messageId' => $message->getId(),
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * What the loop does with a message it does not attempt: back to
     * `Pending`, or `Failed` once no attempts are left.
     */
    private function putBack(OutboxMessage $message): void
    {
        if ($this->retryPolicy->shouldRetry($message)) {
            $this->giveBack($message);

            return;
        }

        $this->terminateExhausted($message);
    }

    private function terminateExhausted(OutboxMessage $message): void
    {
        $this->warn('Outbox message exhausted its retries', [
            'messageId' => $message->getId(),
            'attempts' => $message->getAttempts(),
        ]);

        $this->fail($message);
    }

    /**
     * Returns a claimed message to `Pending`. A refusal means the claim is no
     * longer this worker's — released as stale and taken over, or the row was
     * deleted or re-recorded — so there is nothing left to do with the message
     * here but say so.
     */
    private function giveBack(OutboxMessage $message): void
    {
        if (!$this->storage->release($message)) {
            $this->logLostClaim($message, 'release');
        }
    }

    private function fail(OutboxMessage $message): void
    {
        if (!$this->storage->markFailed($message)) {
            $this->logLostClaim($message, 'markFailed');
        }
    }

    private function logLostClaim(OutboxMessage $message, string $write): void
    {
        $this->warn('Outbox message claim was lost before its outcome was recorded', [
            'messageId' => $message->getId(),
            'attempts' => $message->getAttempts(),
            'write' => $write,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function warn(string $message, array $context): void
    {
        $this->log(fn() => $this->logger->warning($message, $context));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function error(string $message, array $context): void
    {
        $this->log(fn() => $this->logger->error($message, $context));
    }

    /**
     * A logger that fails must not decide what happens to a message: an
     * exception here would leave claimed messages `Processing`, or replace the
     * one that aborted the batch.
     *
     * @param Closure(): void $write
     */
    private function log(Closure $write): void
    {
        try {
            $write();
        } catch (\Throwable) {
        }
    }
}
