<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox\Tests\Support\Sim;

use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Sim\Drain;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Rasuvaeff\PropertyTesting\StateMachine\Invariant;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;

/**
 * Deterministic simulation of two workers sharing one outbox, with injected
 * one-shot storage and publisher failures and virtual time. Every fault kind
 * is its own rule. `process()` runs whole: the workers interleave at batch
 * boundaries, which is where an in-memory storage is atomic.
 */
final class OutboxClusterMachine
{
    public const int MAX_ATTEMPTS = 3;

    public const int DELAY_SECONDS = 60;

    public readonly SimClock $clock;

    public readonly Faults $faults;

    public readonly FaultyStorage $storage;

    public readonly RecordingPublisher $publisher;

    public readonly Trace $trace;

    /** @var list<Processor> */
    private array $workers;

    /** @var list<string> */
    public array $recorded = [];

    /** @var array<string, true> rows only an operator can release: a lost claim reply */
    public array $orphaned = [];

    public function __construct()
    {
        $this->clock = new SimClock();
        $this->faults = new Faults();
        $this->trace = new Trace();
        $this->storage = new FaultyStorage(new InMemoryStorage(), $this->faults);
        $this->publisher = new RecordingPublisher();
        $policy = new RetryPolicy(maxAttempts: self::MAX_ATTEMPTS, delaySeconds: self::DELAY_SECONDS);
        $this->workers = [
            new Processor($this->storage, $this->publisher, $policy, $this->clock, batchSize: 3),
            new Processor($this->storage, $this->publisher, $policy, $this->clock, batchSize: 3),
        ];
    }

    #[Rule]
    public function record(): void
    {
        $id = 'm' . \count($this->recorded);
        $this->storage->inner->save(OutboxMessage::create(type: 'evt', payload: $id, createdAt: $this->clock->now(), id: $id));
        $this->recorded[] = $id;
    }

    #[Rule]
    public function work(int $worker): void
    {
        try {
            $result = $this->workers[$worker]->process();
            $this->trace->add(\sprintf('w%d: +%d published, %d failed, %d skipped', $worker, $result->published, $result->failed, $result->skipped));
        } catch (\Throwable $e) {
            $this->trace->add(\sprintf('w%d threw: %s', $worker, $e->getMessage()));
        }

        foreach ($this->storage->lostClaims as $id) {
            $this->orphaned[$id] = true;
        }

        $this->storage->lostClaims = [];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function workGenerators(): array
    {
        return ['worker' => Gen::intBetween(0, 1)];
    }

    #[Rule]
    public function advance(int $seconds): void
    {
        $this->clock->advance($seconds);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function advanceGenerators(): array
    {
        return ['seconds' => Gen::intBetween(1, 2 * self::DELAY_SECONDS)];
    }

    /**
     * The operator's `outbox:release-stale` from yii3-outbox-db: between steps
     * no worker holds a claim, so every `Processing` row is stale.
     */
    #[Rule]
    public function releaseStale(): void
    {
        foreach ($this->processing() as $message) {
            $this->storage->inner->save($message->withStatus(OutboxStatus::Pending));
        }

        $this->orphaned = [];
    }

    #[Rule]
    public function publishFailsRetryably(): void
    {
        $this->publisher->arm('retryable');
    }

    #[Rule]
    public function publishFailsTerminally(): void
    {
        $this->publisher->arm('terminal');
    }

    #[Rule]
    public function publisherThrowsUnexpectedly(): void
    {
        $this->publisher->arm('bug');
    }

    #[Rule]
    public function claimFails(): void
    {
        $this->faults->arm('claim');
    }

    #[Rule]
    public function claimReplyLost(): void
    {
        $this->faults->arm('claim', FaultMode::FailAfterWrite);
    }

    #[Rule]
    public function saveFails(): void
    {
        $this->faults->arm('save');
    }

    #[Rule]
    public function saveReplyLost(): void
    {
        $this->faults->arm('save', FaultMode::FailAfterWrite);
    }

    #[Rule]
    public function markPublishedFails(): void
    {
        $this->faults->arm('markPublished');
    }

    #[Rule]
    public function markPublishedReplyLost(): void
    {
        $this->faults->arm('markPublished', FaultMode::FailAfterWrite);
    }

    #[Rule]
    public function markFailedFails(): void
    {
        $this->faults->arm('markFailed');
    }

    #[Rule]
    public function markFailedReplyLost(): void
    {
        $this->faults->arm('markFailed', FaultMode::FailAfterWrite);
    }

    /**
     * Faults are one-shot and every write on an aborting batch gets a second
     * try, so each one gets through (#49): whatever a worker claimed leaves
     * `Processing` by the time `process()` returns, except rows a lost claim
     * reply never handed to it.
     */
    #[Invariant]
    public function nothingIsLeftProcessing(): void
    {
        foreach ($this->processing() as $message) {
            if (!isset($this->orphaned[$message->getId()])) {
                throw new SimulationViolation(\sprintf(
                    '%s stays Processing after a one-shot fault (attempts %d); faults fired: %s',
                    $message->getId(),
                    $message->getAttempts(),
                    implode(', ', $this->faults->fired()),
                ), $this->trace);
            }
        }
    }

    #[Invariant]
    public function publishedOnlyAfterADelivery(): void
    {
        foreach ($this->storage->inner as $message) {
            if ($message->getStatus() === OutboxStatus::Published && $this->publisher->delivered->count($message->getId()) === 0) {
                throw new SimulationViolation($message->getId() . ' is Published but never reached the consumer', $this->trace);
            }
        }
    }

    #[Invariant]
    public function onlyRecordedMessagesAreDelivered(): void
    {
        $unknown = array_diff(array_keys($this->publisher->calls->all()), $this->recorded);

        if ($unknown !== []) {
            throw new SimulationViolation('published unknown ids: ' . implode(', ', $unknown), $this->trace);
        }
    }

    #[Invariant]
    public function noExhaustedMessageWaitsAsPending(): void
    {
        foreach ($this->storage->inner as $message) {
            if ($message->getStatus() === OutboxStatus::Pending && $message->getAttempts() >= self::MAX_ATTEMPTS) {
                throw new SimulationViolation($message->getId() . ' is Pending with its attempts spent', $this->trace);
            }
        }
    }

    #[Invariant]
    public function failedOnlyWhenExhaustedOrRejected(): void
    {
        foreach ($this->storage->inner as $message) {
            $id = $message->getId();

            if ($message->getStatus() === OutboxStatus::Failed
                && $message->getAttempts() < self::MAX_ATTEMPTS
                && !isset($this->publisher->terminallyRejected[$id])) {
                throw new SimulationViolation($id . ' is Failed with attempts left and no terminal rejection', $this->trace);
            }
        }
    }

    /**
     * Faults stop, the operator releases what a lost claim stranded, and the
     * workers run with time moving past every backoff until nothing waits.
     */
    public function drain(): void
    {
        $this->faults->disarm();
        $this->publisher->disarm();

        (new Drain(maxRounds: 4 * self::MAX_ATTEMPTS))->run(
            fn(): bool => $this->unsettled() === [],
            function (): void {
                $this->releaseStale();
                $this->clock->advance(self::DELAY_SECONDS);
                $this->work(0);
                $this->work(1);
            },
            $this->trace,
        );
    }

    /** @return list<string> ids neither Published nor Failed */
    public function unsettled(): array
    {
        $ids = [];

        foreach ($this->storage->inner as $message) {
            if (!\in_array($message->getStatus(), [OutboxStatus::Published, OutboxStatus::Failed], strict: true)) {
                $ids[] = $message->getId();
            }
        }

        return $ids;
    }

    /** @return list<OutboxMessage> */
    private function processing(): array
    {
        $found = [];

        foreach ($this->storage->inner as $message) {
            if ($message->getStatus() === OutboxStatus::Processing) {
                $found[] = $message;
            }
        }

        return $found;
    }
}
