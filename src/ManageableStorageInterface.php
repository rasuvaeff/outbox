<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

use DateTimeImmutable;

/**
 * The operator's side of a storage: what a dashboard, a maintenance job and a
 * console command need, and a worker does not.
 *
 * @api
 */
interface ManageableStorageInterface extends StorageInterface
{
    /**
     * A point-in-time snapshot of how many messages the storage holds per
     * status; two calls around a concurrent write may disagree, and that is
     * fine for a gauge.
     *
     * The numbers are what an operator alerts on — `Processing` that only
     * grows means workers die mid-batch, `Failed` that only grows means a
     * publisher is broken.
     */
    public function stats(): OutboxStats;

    /**
     * `Failed` messages, in claim order.
     *
     * @param list<string> $types restrict to these message types; empty = all types
     *
     * @return list<OutboxMessage>
     */
    public function findFailed(array $types = [], int $limit = 1000): array;

    /**
     * Puts a `Failed` message back to `Pending` with its attempts reset, as
     * {@see OutboxMessage::withAttemptsReset()} describes, so that the next
     * claim treats it as never attempted.
     *
     * Only a message the storage currently holds as `Failed` is touched: one
     * that is `Pending`, `Processing` or `Published` by the time this runs —
     * a worker or another operator got there first — is left as it is, and
     * the method returns false.
     */
    public function requeue(OutboxMessage $message): bool;

    /**
     * Messages still `Processing` whose claim was made before $claimedBefore —
     * what a worker killed between the claim and the outcome leaves behind. A
     * `Processing` message with no claim time on record counts as stale.
     * In claim order.
     *
     * @return list<OutboxMessage>
     */
    public function findStaleClaims(DateTimeImmutable $claimedBefore, int $limit = 1000): array;

    /**
     * Puts up to $limit stale claims ({@see findStaleClaims()}) back to
     * `Pending` without spending an attempt, and returns how many it moved.
     *
     * The worker that held such a claim may still be alive and merely slow.
     * Its {@see StorageInterface::release()} and
     * {@see StorageInterface::markFailed()} are then refused by the claim
     * token; its `markPublished()` still lands, which is the point.
     *
     * Because no attempt is spent, {@see RetryPolicy} does not cap these
     * returns: a message that kills its worker every time comes back for ever
     * until somebody passes it to {@see StorageInterface::markFailed()}.
     *
     * @return int<0, max>
     */
    public function releaseStaleClaims(DateTimeImmutable $claimedBefore, int $limit = 1000): int;

    /**
     * Deletes every message in the given status, or only those created before
     * $olderThan, and returns how many.
     *
     * @return int<0, max>
     */
    public function deleteByStatus(OutboxStatus $status, ?DateTimeImmutable $olderThan = null): int;

    /**
     * Deletes every message of the given aggregates, whatever its status, and
     * returns how many — for erasing what the outbox still holds about a
     * subject. Call it inside the transaction that erases the subject itself.
     *
     * A message a worker is delivering at that moment may still reach its
     * consumer; it cannot come back into the storage, because a worker's
     * writes never insert.
     *
     * @param list<string> $aggregateIds an empty list deletes nothing
     * @param list<string> $types restrict to these message types; empty = all types
     *
     * @return int<0, max>
     */
    public function deleteByAggregate(array $aggregateIds, array $types = []): int;
}
