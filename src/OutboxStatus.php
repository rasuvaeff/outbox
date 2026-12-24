<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox;

/**
 * @api
 */
enum OutboxStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Published = 'published';
    case Failed = 'failed';
}
