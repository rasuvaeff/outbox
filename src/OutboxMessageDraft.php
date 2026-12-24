<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

use InvalidArgumentException;

/**
 * What {@see Outbox::recordMany()} needs to know about one message before the
 * clock and the id generator have been consulted.
 *
 * @api
 */
final readonly class OutboxMessageDraft
{
    /**
     * @param ?string $id the domain event's identifier when the message mirrors
     *                    one; null lets the {@see Outbox} generate one
     * @param int $priority higher is claimed first; equal priorities keep
     *                      `createdAt` order. The order is strict (no aging), so
     *                      give a priority above 0 only to low-volume types.
     *                      Bounded by {@see OutboxMessage::MIN_PRIORITY} and
     *                      {@see OutboxMessage::MAX_PRIORITY}
     */
    public function __construct(
        public string $type,
        public string $payload,
        public ?string $aggregateId = null,
        public ?string $id = null,
        public int $priority = 0,
    ) {
        if ($type === '') {
            throw new InvalidArgumentException('Message type must not be empty');
        }

        if ($id === '') {
            throw new InvalidArgumentException('Message id must not be empty');
        }
        if ($priority < OutboxMessage::MIN_PRIORITY || $priority > OutboxMessage::MAX_PRIORITY) {
            throw new InvalidArgumentException(sprintf('Priority must be between %d and %d', OutboxMessage::MIN_PRIORITY, OutboxMessage::MAX_PRIORITY));
        }
    }
}
