---
name: rasuvaeff-outbox
description: >-
  Framework-agnostic transactional outbox pattern with rasuvaeff/outbox — Outbox,
  OutboxMessage, StorageInterface (save/claimReady/release), PublisherInterface,
  Processor, RetryPolicy. Use when writing, reviewing or debugging reliable
  event publishing (DB write + message send must not diverge), outbox workers,
  or retry handling in a project that has this package installed. Storage
  backends live in separate packages (e.g. rasuvaeff/yii3-outbox-db).
---

# rasuvaeff/outbox

Stateless core of the transactional outbox pattern: record messages next to
the business change, then a `Processor` publishes them with retries.
Namespace `Rasuvaeff\Outbox\`.

## Safety rules — verify these on every change

1. **Record in the SAME database transaction as the business change.** Calling
   `$outbox->record()` outside the transaction that persists the business
   entity defeats the entire pattern — a crash between the two writes loses or
   fabricates events.

2. **Delivery is at-least-once — consumers must be idempotent.** A message can
   be published twice (worker crash after publish, before `markPublished`).
   Deduplicate on the consumer side by `$message->getId()`.

3. **Concurrent workers fetch via `claimReady()`, never `findPending()`.**
   `claimReady()` atomically moves up to `$limit` `Pending` messages to
   `Processing` and stamps each with a claim token; `findPending()` is a
   read-only view and two workers would double-publish. Every claimed message
   MUST end in `markPublished()`, `markFailed()` or `release()` — never leave a
   message in `Processing` indefinitely.

   **A worker never calls `save()`.** `save()`/`saveBatch()` record a message
   and own the row; the worker's writes are update-only, and `release()` /
   `markFailed()` return `false` when the claim was lost (released as stale and
   taken over, row deleted or re-recorded). A `false` is not an error to retry:
   the message belongs to someone else now. `markPublished()` is not fenced —
   the delivery happened.

4. **Failed publish stays `Pending` while retries remain.** `Processor`
   increments attempts (`withAttempt($now)`) before publishing; on
   `PublishException` it releases the message back to `Pending` if
   `RetryPolicy::shouldRetry()` allows, and calls `markFailed()` when attempts
   are exhausted or the exception `isTerminal()` (no retry can fix it). A storage's
   `claimReady()` must keep handing out messages whose attempts are spent —
   nothing else can fail them.

5. **Pass the domain event's id when the message mirrors one.**
   `record(..., id: $domainEvent->getId())` — otherwise republishing the same
   domain event mints a new message id and the consumer (or the ClickHouse
   `ReplacingMergeTree` it lands in) has nothing stable to deduplicate on.
   Without `id:` the `MessageIdGeneratorInterface` runs; the default
   `RandomHexIdGenerator` keeps the historical 32-char hex format. The package
   ships no UUID implementation on purpose — `id` is `VARCHAR(255)` in the DB
   adapter, so bind a 5-line generator over symfony/uid or ramsey/uuid if you
   want time-ordered ids.

6. **Core never binds storage.** The core has no DB dependency; a backend
   package (`rasuvaeff/yii3-outbox-db`) or the application binds
   `StorageInterface`. `InMemoryStorage` is test-only. `OutboxMessage` is
   immutable (`withStatus()` / `withAttempt()` return new instances), and
   `Outbox`/`Processor` require an injected `Psr\Clock\ClockInterface`.

## Canonical usage

```php
use Rasuvaeff\Outbox\{Outbox, Processor, RetryPolicy};

// Inside the SAME transaction as the business change:
$message = $outbox->record(
    type: 'order.created',
    payload: json_encode(['orderId' => 42]),
    aggregateId: 'order-42', // optional
);

// Worker (cron/daemon), safe to run concurrently — uses claimReady():
$processor = new Processor(
    storage: $storage,
    publisher: $publisher,
    retryPolicy: new RetryPolicy(maxAttempts: 3, delaySeconds: 60),
    clock: $clock,
);
$result = $processor->process(); // ->published, ->failed, ->skipped
```

## Full API

The complete reference — `OutboxMessage` getters, `OutboxStatus` cases, the
full `StorageInterface`/`PublisherInterface` contracts, `Serializer` — ships
with the package: read `vendor/rasuvaeff/outbox/llms.txt` before guessing
a method name.
