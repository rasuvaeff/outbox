<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox\Tests;

use Rasuvaeff\Outbox\DuplicateMessageException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(DuplicateMessageException::class)]
final class DuplicateMessageExceptionTest
{
    public function namesTheIdThatIsTaken(): void
    {
        $exception = new DuplicateMessageException('order-7');

        Assert::same($exception->messageId, 'order-7');
        Assert::same($exception->getMessage(), 'A message with the id "order-7" is already recorded');
        Assert::null($exception->getPrevious());
    }

    /**
     * A database reports a unique violation without saying which row of a
     * multi-row insert caused it.
     */
    public function standsWithoutAnIdWhenTheBackendCannotTellWhichOne(): void
    {
        $cause = new \RuntimeException('SQLSTATE[23000]');
        $exception = new DuplicateMessageException(previous: $cause);

        Assert::null($exception->messageId);
        Assert::same($exception->getMessage(), 'A message with the same id is already recorded');
        Assert::same($exception->getPrevious(), $cause);
    }
}
