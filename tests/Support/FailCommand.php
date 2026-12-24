<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox\Tests\Support;

use Rasuvaeff\PropertyTesting\StateMachine\Command;

/**
 * Model-based command: mark the message at $index Failed (a no-op when fewer
 * than $index + 1 messages exist).
 */
final readonly class FailCommand implements Command
{
    public function __construct(private int $index) {}

    #[\Override]
    public function preCondition(mixed $model): bool
    {
        return true;
    }

    #[\Override]
    public function nextState(mixed $model): mixed
    {
        \assert(is_array($model));

        if ($this->index < 0 || $this->index >= count($model)) {
            return $model;
        }

        // a copy read back from the storage carries no claim token, so the
        // storage fails only what is still on its way: Pending or Processing
        if ($model[$this->index] === 'pending' || $model[$this->index] === 'processing') {
            $model[$this->index] = 'failed';
        }

        return $model;
    }

    #[\Override]
    public function run(mixed $model, mixed $system): mixed
    {
        \assert($system instanceof OutboxHarness);

        $system->fail($this->index);

        return $system->statuses();
    }

    #[\Override]
    public function postCondition(mixed $model, mixed $result): bool
    {
        return $result === $this->nextState($model);
    }

    #[\Override]
    public function __toString(): string
    {
        return 'Fail(' . $this->index . ')';
    }
}
