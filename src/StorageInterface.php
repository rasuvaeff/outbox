<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

use DateTimeImmutable;

/**
 * What the application and a worker need from a storage.
 *
 * Two kinds of writes go through it and they must not be confused:
 *
 * - {@see save()} and {@see saveBatch()} record a message. They are the
 *   application's, called through {@see Outbox}, and they own the row.
 * - {@see release()}, {@see markFailed()}, {@see markPublished()} and
 *   {@see markPublishedBatch()} record what a worker did with a message it
 *   claimed. They only ever update a row that exists. A worker that could
 *   insert would bring back a row the application deleted while the delivery
 *   was in flight.
 *
 * {@see claimReady()} stamps every message it hands out with a claim token
 * ({@see OutboxMessage::getClaimToken()}). `release()` and `markFailed()` are
 * fenced by it: a worker whose claim was released as stale and taken over by
 * another worker changes nothing and is told so. `markPublished()` is not
 * fenced — a delivered message is delivered, whoever holds the row now.
 *
 * The operator's side — statistics, requeue, stale claims, purges — is
 * {@see ManageableStorageInterface}.
 *
 * @api
 */
interface StorageInterface
{
    /**
     * Records the message: inserts it, or replaces the row with the same id.
     * Whatever claim the replaced row carried is gone.
     *
     * The outbox pattern only holds if this write commits atomically with the
     * business write it describes. The core cannot enforce that: it opens no
     * transaction and knows nothing about the caller's connection. An
     * implementation is therefore required to write through the very connection
     * the application uses for its business tables, and the application is
     * required to call {@see Outbox::record()} inside the same transaction as
     * the business write:
     *
     * ```php
     * $db->transaction(static function () use ($orders, $outbox, $order): void {
     *     $orders->insert($order);
     *     $outbox->record(type: 'order.created', payload: $json);
     * });
     * ```
     *
     * Commit the business row without the message and the event is lost;
     * commit the message without the business row and consumers observe an
     * event that never happened. A storage backed by a different database
     * (or by a message broker) cannot provide this guarantee at all.
     *
     * Replacing is deliberate: an application that records under a stable id
     * ("mail:7") re-records the same work by saving it again. It also means a
     * message replaced while its previous payload is being delivered is
     * acknowledged by that delivery — record new data under a new id.
     *
     * Not for workers: a claimed message goes back through {@see release()}.
     */
    public function save(OutboxMessage $message): void;

    /**
     * Records every message, under the same transactional contract as
     * {@see save()}: through the application's connection, inside the caller's
     * transaction. A backend writes them in as few statements as it can.
     *
     * New messages only: an id the storage already holds is the backend's
     * error to raise, not a replacement. An empty list is a no-op.
     *
     * @param list<OutboxMessage> $messages
     */
    public function saveBatch(array $messages): void;

    /**
     * Read-only listing of `Pending` messages, for dashboards and tests.
     * Nothing is claimed: two workers reading it get the same messages.
     *
     * @param list<string> $types restrict to these message types; empty = all types
     *
     * @return list<OutboxMessage>
     */
    public function findPending(array $types = [], int $limit = 1000): array;

    /**
     * Atomically transitions up to $limit `Pending` messages to `Processing`
     * and returns them, each carrying the claim token of this call. Messages
     * still waiting for their next attempt are skipped.
     *
     * A message qualifies when any of the following holds:
     *
     * - it has never been attempted (`getLastAttemptAt() === null`);
     * - it was last attempted at or before $readyThreshold;
     * - it has already spent $maxAttempts attempts.
     *
     * The last clause is not an optimisation and must not be dropped. A message
     * out of attempts cannot be retried, and the only thing left to do with it
     * is mark it `Failed` — which the caller can only do to a message it was
     * given. Filter it out and nothing ever terminates it: it stays `Pending`,
     * invisible to an alert watching `Failed`, forever.
     *
     * $readyThreshold comes from {@see RetryPolicy::readyThreshold()}. An
     * implementation must not derive it from the policy itself; the delay is
     * the core's business, not the backend's.
     *
     * Order: higher {@see OutboxMessage::getPriority()} first, then oldest
     * `createdAt` first — a backend must hand out every eligible message of a
     * higher priority before any of a lower one.
     *
     * The caller must settle every returned message with {@see markPublished()},
     * {@see markFailed()} or {@see release()} — never leave one in `Processing`.
     *
     * @param list<string> $types restrict to these message types; empty = all types
     *
     * @return list<OutboxMessage>
     */
    public function claimReady(
        DateTimeImmutable $readyThreshold,
        int $maxAttempts,
        array $types = [],
        int $limit = 1000,
    ): array;

    /**
     * Returns a claimed message to `Pending`, keeping the attempts and the
     * last-attempt time the given copy carries, and drops the claim.
     *
     * Update-only and fenced: the row must exist, be `Processing`, and — when
     * the copy carries a claim token — still hold that token. Otherwise
     * nothing is written and the method returns false: the claim was lost
     * (released as stale, taken over, or the row was deleted or replaced), and
     * the message is somebody else's now.
     */
    public function release(OutboxMessage $message): bool;

    /**
     * Marks the message `Published`, with the attempts and the last-attempt
     * time the given copy carries. Whether the row is kept as `Published` or
     * removed is the storage's policy.
     *
     * Update-only: a row that no longer exists is not created. Not fenced, on
     * purpose: the delivery happened, so the acknowledgement is right whatever
     * state the row is in and whoever claimed it since — refusing it would
     * only guarantee a second delivery.
     */
    public function markPublished(OutboxMessage $message): void;

    /**
     * {@see markPublished()} for every given message, in as few writes as the
     * backend allows, under the same policy. An empty list is a no-op.
     *
     * @param list<OutboxMessage> $messages
     */
    public function markPublishedBatch(array $messages): void;

    /**
     * Marks the message `Failed`, with the attempts and the last-attempt time
     * the given copy carries, and drops the claim.
     *
     * Update-only and fenced. A copy with a claim token needs the row to be
     * `Processing` under that token; a copy without one (read with
     * {@see getById()} or {@see findPending()}) needs the row to be `Pending`
     * or `Processing`. Otherwise nothing is written and the method returns
     * false — a message published meanwhile must not turn `Failed`.
     */
    public function markFailed(OutboxMessage $message): bool;

    public function getById(string $id): ?OutboxMessage;
}
