<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox\Tests\Support\Sim;

use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\PublishException;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;

/**
 * Records what reached the consumer; the next call can be armed to fail.
 */
final class RecordingPublisher implements PublisherInterface
{
    public readonly EffectLedger $delivered;

    public readonly EffectLedger $calls;

    /** @var array<string, true> */
    public array $terminallyRejected = [];

    private ?string $armed = null;

    public function __construct()
    {
        $this->delivered = new EffectLedger();
        $this->calls = new EffectLedger();
    }

    public function arm(string $failure): void
    {
        $this->armed = $failure;
    }

    public function disarm(): void
    {
        $this->armed = null;
    }

    #[\Override]
    public function publish(OutboxMessage $message): void
    {
        $this->calls->record($message->getId());
        $failure = $this->armed;
        $this->armed = null;

        if ($failure === 'terminal') {
            $this->terminallyRejected[$message->getId()] = true;
        }

        match ($failure) {
            null => $this->delivered->record($message->getId()),
            'retryable' => throw new PublishException('injected retryable failure', $message),
            'terminal' => throw PublishException::terminal('injected terminal failure', $message),
            default => throw new \LogicException('injected publisher bug'),
        };
    }
}
