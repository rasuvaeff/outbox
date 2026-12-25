<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

/**
 * Default generator: 32 hex characters over 128 random bits. It stays the
 * default: changing it would change the id scheme of every installation that
 * never bound a generator.
 *
 * @api
 */
final readonly class RandomHexIdGenerator implements MessageIdGeneratorInterface
{
    #[\Override]
    public function generate(): string
    {
        /** @var non-empty-string */
        return bin2hex(random_bytes(16));
    }
}
