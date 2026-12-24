<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox\Tests;

use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\Outbox\Tests\Support\Sim\FaultyStorage;
use Rasuvaeff\Outbox\Tests\Support\Sim\RecordingPublisher;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\InjectedFault;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;

/**
 * One storage call fails once — a deadlock, a serialization failure — while a
 * batch records a message's outcome. Each scenario of #49: the message still
 * leaves `Processing` with the outcome it was meant to get, and the caller
 * still receives the exception that aborted the batch.
 */
#[Test]
#[Covers(Processor::class)]
final class ProcessorOneShotFaultTest
{
    /**
     * @param non-empty-string|null $publisherFailure
     * @param non-empty-string $storageFault
     * @param class-string<\Throwable> $thrown
     */
    #[DataProvider('scenarios')]
    public function theCurrentMessageGetsItsOutcomeDespiteOneFailedWrite(
        int $attemptsBefore,
        bool $ready,
        bool $plainStorage,
        ?string $publisherFailure,
        string $storageFault,
        string $thrown,
        OutboxStatus $status,
        int $attemptsAfter,
    ): void {
        $clock = new SimClock();
        $faults = new Faults();
        $inner = new InMemoryStorage();
        $faulty = new FaultyStorage($inner, $faults);
        $publisher = new RecordingPublisher();
        $inner->save(
            OutboxMessageBuilder::create()
                ->withId('m0')
                ->withStatus(OutboxStatus::Pending)
                ->withAttempts($attemptsBefore)
                ->withLastAttemptAt($attemptsBefore === 0 ? null : $clock->now()->modify($ready ? '-1 hour' : '-1 second'))
                ->build(),
        );
        $processor = new Processor(
            storage: $plainStorage ? Understudy::delegate(StorageInterface::class, $faulty) : $faulty,
            publisher: $publisher,
            retryPolicy: new RetryPolicy(maxAttempts: 3, delaySeconds: 60),
            clock: $clock,
        );

        if ($publisherFailure !== null) {
            $publisher->arm($publisherFailure);
        }

        $faults->arm($storageFault);

        $caught = null;

        try {
            $processor->process();
        } catch (\Throwable $e) {
            $caught = $e;
        }

        Assert::instanceOf($caught, $thrown);
        Assert::same($faults->fired(), [$storageFault]);
        $row = $inner->getById('m0');
        Assert::notNull($row);
        Assert::same($row->getStatus(), $status);
        Assert::same($row->getAttempts(), $attemptsAfter);
    }

    public static function scenarios(): iterable
    {
        yield 'retryable publish failure, save fails' => [0, true, false, 'retryable', 'save', InjectedFault::class, OutboxStatus::Pending, 1];
        yield 'terminal publish failure, markFailed fails' => [0, true, false, 'terminal', 'markFailed', InjectedFault::class, OutboxStatus::Failed, 1];
        yield 'last retryable attempt, markFailed fails' => [2, true, false, 'retryable', 'markFailed', InjectedFault::class, OutboxStatus::Failed, 3];
        yield 'claimed exhausted, markFailed fails' => [3, true, false, null, 'markFailed', InjectedFault::class, OutboxStatus::Failed, 3];
        yield 'plain storage, not ready, save fails' => [1, false, true, null, 'save', InjectedFault::class, OutboxStatus::Pending, 1];
        yield 'published, markPublished fails' => [0, true, false, null, 'markPublished', InjectedFault::class, OutboxStatus::Pending, 1];
        yield 'publisher bug, the only save fails' => [0, true, false, 'bug', 'save', \LogicException::class, OutboxStatus::Pending, 1];
    }

    public function aWriteThatSucceedsOnAnAbortingBatchIsNotRepeated(): void
    {
        $faults = new Faults();
        $inner = new InMemoryStorage();
        $publisher = new RecordingPublisher();
        $storage = Understudy::delegate(StorageInterface::class, new FaultyStorage($inner, $faults));

        foreach (['m0', 'm1'] as $id) {
            $inner->save(OutboxMessageBuilder::create()->withId($id)->withStatus(OutboxStatus::Pending)->build());
        }

        $processor = new Processor(
            storage: $storage,
            publisher: $publisher,
            retryPolicy: new RetryPolicy(maxAttempts: 3, delaySeconds: 60),
            clock: new SimClock(),
        );
        $publisher->arm('terminal');
        $faults->arm('markFailed');

        try {
            $processor->process();
        } catch (InjectedFault) {
        }

        // markFailed: the one that failed, then the second try that worked.
        verify(fn() => $storage->markFailed(Arg::any()), times: 2);
        // save: m1 put back once.
        verify(fn() => $storage->save(Arg::any()), times: 1);
    }

    public function theRestOfTheBatchSurvivesAOneShotFaultOnItsRelease(): void
    {
        $clock = new SimClock();
        $faults = new Faults();
        $inner = new InMemoryStorage();
        $publisher = new RecordingPublisher();

        foreach (['m0', 'm1'] as $id) {
            $inner->save(OutboxMessageBuilder::create()->withId($id)->withStatus(OutboxStatus::Pending)->build());
        }

        $processor = new Processor(
            storage: new FaultyStorage($inner, $faults),
            publisher: $publisher,
            retryPolicy: new RetryPolicy(maxAttempts: 3, delaySeconds: 60),
            clock: $clock,
        );
        $publisher->arm('terminal');
        $faults->arm('markFailed');
        $faults->arm('save');

        $caught = null;

        try {
            $processor->process();
        } catch (\Throwable $e) {
            $caught = $e;
        }

        Assert::instanceOf($caught, InjectedFault::class);
        Assert::same($faults->fired(), ['markFailed', 'save']);
        Assert::same($inner->getById('m0')?->getStatus(), OutboxStatus::Failed);
        Assert::same($inner->getById('m1')?->getStatus(), OutboxStatus::Pending);
        Assert::same($inner->getById('m1')?->getAttempts(), 0);
        Assert::same($publisher->calls->all(), ['m0' => 1]);
    }
}
