<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

use RuntimeException;

/**
 * A message could not be recorded because its id is already taken — by a
 * message the storage holds, or by another message of the same batch.
 *
 * {@see StorageInterface::saveBatch()} raises it instead of replacing a
 * message, on every backend alike, so a caller of
 * {@see Outbox::recordMany()} can tell a repeated id from a failed database.
 *
 * @api
 */
final class DuplicateMessageException extends RuntimeException
{
    /**
     * @param ?string $messageId the id that is taken, when the backend can
     *                           tell which one it was
     */
    public function __construct(
        public readonly ?string $messageId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            $messageId === null
                ? 'A message with the same id is already recorded'
                : sprintf('A message with the id "%s" is already recorded', $messageId),
            previous: $previous,
        );
    }
}
