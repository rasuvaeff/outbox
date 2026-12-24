<?php

declare(strict_types=1);

namespace Rasuvaeff\Outbox\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(OutboxMessage::class)]
final class OutboxMessageTest
{
    private OutboxMessage $fixture;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->fixture = new OutboxMessage(
            id: 'test-id',
            type: 'order.created',
            payload: '{"orderId": 1}',
            status: OutboxStatus::Pending,
            createdAt: new DateTimeImmutable('2026-01-01 00:00:00'),
        );
    }

    public function createsWithAllProperties(): void
    {
        Assert::same($this->fixture->getId(), 'test-id');
        Assert::same($this->fixture->getType(), 'order.created');
        Assert::same($this->fixture->getPayload(), '{"orderId": 1}');
        Assert::same($this->fixture->getStatus(), OutboxStatus::Pending);
        Assert::same($this->fixture->getCreatedAt()->format('Y-m-d H:i:s'), '2026-01-01 00:00:00');
        Assert::same($this->fixture->getAttempts(), 0);
        Assert::null($this->fixture->getLastAttemptAt());
        Assert::null($this->fixture->getAggregateId());
    }

    public function createsViaFactoryMethod(): void
    {
        $message = OutboxMessage::create(
            type: 'user.registered',
            payload: '{"userId": 42}',
        );

        Assert::same($message->getType(), 'user.registered');
        Assert::same($message->getPayload(), '{"userId": 42}');
        Assert::same($message->getStatus(), OutboxStatus::Pending);
        Assert::same($message->getAttempts(), 0);
        Assert::null($message->getAggregateId());
        Assert::true(preg_match('/^[0-9a-f]{32}$/', $message->getId()) === 1);
    }

    public function createsWithAggregateId(): void
    {
        $message = OutboxMessage::create(
            type: 'order.created',
            payload: '{}',
            aggregateId: 'order-42',
        );

        Assert::same($message->getAggregateId(), 'order-42');
    }

    public function createsWithExplicitCreatedAt(): void
    {
        $at = new DateTimeImmutable('2026-06-01 10:00:00');

        $message = OutboxMessage::create(
            type: 'test',
            payload: '{}',
            createdAt: $at,
        );

        Assert::same($message->getCreatedAt()->format('Y-m-d H:i:s'), '2026-06-01 10:00:00');
    }

    public function factoryAcceptsAnExplicitId(): void
    {
        $message = OutboxMessage::create(type: 'order.created', payload: '{}', id: 'domain-event-1');

        Assert::same($message->getId(), 'domain-event-1');
    }

    public function factoryGeneratesTheHistoricalFormatWithoutAnId(): void
    {
        $message = OutboxMessage::create(type: 'order.created', payload: '{}');

        Assert::same(preg_match('/^[0-9a-f]{32}$/', $message->getId()), 1);
    }

    public function withStatusReturnsNewInstance(): void
    {
        $published = $this->fixture->withStatus(OutboxStatus::Published);

        Assert::same($published->getStatus(), OutboxStatus::Published);
        Assert::same($this->fixture->getStatus(), OutboxStatus::Pending);
        Assert::same($published->getId(), $this->fixture->getId());
    }

    public function withStatusPreservesAggregateId(): void
    {
        $message = OutboxMessage::create(type: 'test', payload: '{}', aggregateId: 'agg-1');
        $updated = $message->withStatus(OutboxStatus::Published);

        Assert::same($updated->getAggregateId(), 'agg-1');
    }

    public function withAttemptIncrementsAttemptsAndSetsTimestamp(): void
    {
        $at = new DateTimeImmutable('2026-06-01 12:00:00');
        $attempted = $this->fixture->withAttempt($at);

        Assert::same($attempted->getAttempts(), 1);
        Assert::same($this->fixture->getAttempts(), 0);
        Assert::same($attempted->getLastAttemptAt()?->format('Y-m-d H:i:s'), '2026-06-01 12:00:00');
    }

    public function withAttemptPreservesAggregateId(): void
    {
        $message = OutboxMessage::create(type: 'test', payload: '{}', aggregateId: 'agg-1');
        $attempted = $message->withAttempt(new DateTimeImmutable());

        Assert::same($attempted->getAggregateId(), 'agg-1');
    }

    public function throwsOnEmptyId(): void
    {
        Expect::exception(InvalidArgumentException::class);

        new OutboxMessage(
            id: '',
            type: 'test',
            payload: '{}',
            status: OutboxStatus::Pending,
            createdAt: new DateTimeImmutable(),
        );
    }

    public function throwsOnEmptyType(): void
    {
        Expect::exception(InvalidArgumentException::class);

        new OutboxMessage(
            id: 'id',
            type: '',
            payload: '{}',
            status: OutboxStatus::Pending,
            createdAt: new DateTimeImmutable(),
        );
    }

    public function throwsOnNegativeAttempts(): void
    {
        Expect::exception(InvalidArgumentException::class);

        new OutboxMessage(
            id: 'id',
            type: 'test',
            payload: '{}',
            status: OutboxStatus::Pending,
            createdAt: new DateTimeImmutable(),
            attempts: -1,
        );
    }

    public function priorityDefaultsToZeroAndSurvivesEveryTransition(): void
    {
        $plain = OutboxMessage::create(type: 'order.created', payload: '{}');
        Assert::same($plain->getPriority(), 0);

        $urgent = OutboxMessage::create(type: 'audit.entry', payload: '{}', priority: 10);
        $at = new DateTimeImmutable('2026-10-03 10:00:00');

        Assert::same($urgent->getPriority(), 10);
        Assert::same($urgent->withStatus(OutboxStatus::Processing)->getPriority(), 10);
        Assert::same($urgent->withAttempt($at)->getPriority(), 10);
        Assert::same($urgent->withAttempt($at)->withStatus(OutboxStatus::Failed)->withAttemptsReset()->getPriority(), 10);
    }

    public function priorityOutsideTheSmallintRangeIsRejected(): void
    {
        Assert::same(OutboxMessage::create(type: 'a', payload: '{}', priority: OutboxMessage::MIN_PRIORITY)->getPriority(), -32768);
        Assert::same(OutboxMessage::create(type: 'a', payload: '{}', priority: OutboxMessage::MAX_PRIORITY)->getPriority(), 32767);

        Expect::exception(InvalidArgumentException::class)->withMessage('Priority must be between -32768 and 32767');

        OutboxMessage::create(type: 'a', payload: '{}', priority: OutboxMessage::MAX_PRIORITY + 1);
    }

    public function priorityBelowTheRangeIsRejected(): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage('Priority must be between -32768 and 32767');

        OutboxMessage::create(type: 'a', payload: '{}', priority: OutboxMessage::MIN_PRIORITY - 1);
    }

    public function withAttemptsResetReturnsTheMessageAsNeverAttempted(): void
    {
        $createdAt = new DateTimeImmutable('2026-06-01 10:00:00');
        $failed = new OutboxMessage(
            id: 'msg-1',
            type: 'order.created',
            payload: '{"orderId": 42}',
            status: OutboxStatus::Failed,
            createdAt: $createdAt,
            attempts: 3,
            lastAttemptAt: new DateTimeImmutable('2026-06-01 11:00:00'),
            aggregateId: 'order-42',
        );

        $reset = $failed->withAttemptsReset();

        Assert::notSame($reset, $failed);
        Assert::same($reset->getStatus(), OutboxStatus::Pending);
        Assert::same($reset->getAttempts(), 0);
        Assert::null($reset->getLastAttemptAt());
        Assert::same($reset->getId(), 'msg-1');
        Assert::same($reset->getType(), 'order.created');
        Assert::same($reset->getPayload(), '{"orderId": 42}');
        Assert::same($reset->getCreatedAt(), $createdAt);
        Assert::same($reset->getAggregateId(), 'order-42');
        // the original is untouched
        Assert::same($failed->getStatus(), OutboxStatus::Failed);
        Assert::same($failed->getAttempts(), 3);
    }

    public function aMessageCarriesNoClaimTokenUntilAStorageStampsIt(): void
    {
        $message = OutboxMessage::create(type: 'test', payload: '{}');
        $claimed = $message->withClaimToken('claim-1');

        Assert::null($message->getClaimToken());
        Assert::same($claimed->getClaimToken(), 'claim-1');
        Assert::notSame($claimed, $message);
        Assert::null($claimed->withClaimToken(null)->getClaimToken());
    }

    public function theClaimTokenIsTheOnlyThingWithClaimTokenChanges(): void
    {
        $message = new OutboxMessage(
            id: 'msg-1',
            type: 'order.created',
            payload: '{"a":1}',
            status: OutboxStatus::Processing,
            createdAt: new DateTimeImmutable('2026-06-01 12:00:00'),
            attempts: 2,
            lastAttemptAt: new DateTimeImmutable('2026-06-01 12:05:00'),
            aggregateId: 'order-1',
            priority: 7,
        );

        $claimed = $message->withClaimToken('claim-9');

        Assert::same($claimed->getId(), 'msg-1');
        Assert::same($claimed->getType(), 'order.created');
        Assert::same($claimed->getPayload(), '{"a":1}');
        Assert::same($claimed->getStatus(), OutboxStatus::Processing);
        Assert::same($claimed->getCreatedAt(), $message->getCreatedAt());
        Assert::same($claimed->getAttempts(), 2);
        Assert::same($claimed->getLastAttemptAt(), $message->getLastAttemptAt());
        Assert::same($claimed->getAggregateId(), 'order-1');
        Assert::same($claimed->getPriority(), 7);
    }

    public function theClaimTokenSurvivesAStatusChangeAndAnAttempt(): void
    {
        $claimed = OutboxMessage::create(type: 'test', payload: '{}')->withClaimToken('claim-1');

        Assert::same($claimed->withStatus(OutboxStatus::Pending)->getClaimToken(), 'claim-1');
        Assert::same($claimed->withAttempt(new DateTimeImmutable())->getClaimToken(), 'claim-1');
    }

    public function aRequeuedMessageCarriesNoClaimToken(): void
    {
        $claimed = OutboxMessage::create(type: 'test', payload: '{}')->withClaimToken('claim-1');

        Assert::null($claimed->withAttemptsReset()->getClaimToken());
    }

    public function throwsOnAnEmptyClaimToken(): void
    {
        Expect::exception(InvalidArgumentException::class);

        new OutboxMessage(
            id: 'msg-1',
            type: 'test',
            payload: '{}',
            status: OutboxStatus::Processing,
            createdAt: new DateTimeImmutable(),
            claimToken: '',
        );
    }

    public function withClaimTokenRejectsAnEmptyToken(): void
    {
        $message = OutboxMessage::create(type: 'test', payload: '{}');
        $thrown = null;

        try {
            $message->withClaimToken('');
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'Claim token must not be empty');
    }
}
