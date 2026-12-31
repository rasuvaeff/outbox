# rasuvaeff/outbox

[![Stable Version](https://poser.pugx.org/rasuvaeff/outbox/v/stable)](https://packagist.org/packages/rasuvaeff/outbox)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/outbox/downloads)](https://packagist.org/packages/rasuvaeff/outbox)
[![Build](https://github.com/rasuvaeff/outbox/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/outbox/actions)
[![Static analysis](https://github.com/rasuvaeff/outbox/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/outbox/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/outbox/level.svg)](https://shepherd.dev/github/rasuvaeff/outbox)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/outbox/php)](https://packagist.org/packages/rasuvaeff/outbox)
[![License](https://poser.pugx.org/rasuvaeff/outbox/license)](https://packagist.org/packages/rasuvaeff/outbox)
[Русская версия](README.ru.md)

Framework-agnostic transactional outbox pattern implementation. Provides a stateless core
for reliably publishing messages with configurable retry policies.

> Using an AI coding assistant? [llms.txt](llms.txt) has a compact API reference you can use.
> Projects using the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get this package's agent skill synced into `.agents/skills/` automatically on install.

## Requirements

- PHP 8.3 – 8.6
- `psr/clock` ^1.0
- `psr/log` ^3.0

## Installation

```bash
composer require rasuvaeff/outbox
```

## Usage

### Recording a message

```php
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\Outbox;

$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable { return new DateTimeImmutable(); }
};

$storage = new InMemoryStorage(); // rasuvaeff/outbox-pdo or rasuvaeff/yii3-outbox-db for a real one
$outbox = new Outbox(storage: $storage, clock: $clock);

$message = $outbox->record(
    type: 'order.created',
    payload: json_encode(['orderId' => 42]),
    aggregateId: 'order-42',
);
```

### The transactional guarantee

The pattern is only worth its name when the outbox write commits **atomically
with the business write it describes**. The core cannot enforce this: it opens
no transaction and knows nothing about your connection. Two obligations are
therefore yours:

1. Call `record()` inside the same database transaction as the business write.
2. Use a storage that writes through the same connection as your business
   tables — `rasuvaeff/outbox-pdo` takes the application's `\PDO` and
   `rasuvaeff/yii3-outbox-db` a `ConnectionInterface` for exactly this reason.

```php
$db->transaction(static function () use ($orders, $outbox, $order, $json): void {
    $orders->insert($order);

    $outbox->record(
        type: 'order.created',
        payload: $json,
        aggregateId: $order->id,
    );
});
```

Break either obligation and the guarantee is void: commit the order without the
message and the event is lost forever; commit the message without the order and
consumers observe an event that never happened. A storage backed by a different
database — or by a message broker — cannot provide this guarantee at all, and
`InMemoryStorage` is a test double, not a durable one.

### Message ids

The message id is the primary key of the outbox table and what a consumer
downstream deduplicates on. Two ways to control it:

**Pass the domain event's id** — the right choice whenever the message mirrors
an event that already has an identifier. Republishing the same event then
cannot mint a second id, so the consumer has something stable to deduplicate
on:

```php
$outbox->record(
    type: 'order.created',
    payload: $json,
    aggregateId: 'order-42',
    id: $domainEvent->getId(),
);
```

**Bind a generator** for messages that have no domain id. The default
`RandomHexIdGenerator` gives 32 random hex characters;
a time-ordered id makes inserts append instead of scattering across InnoDB
pages and gives batches a stable order:

```php
use Rasuvaeff\Outbox\MessageIdGeneratorInterface;

// symfony/uid
final readonly class Uuid7IdGenerator implements MessageIdGeneratorInterface
{
    public function generate(): string
    {
        return \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
    }
}

// ramsey/uuid — equally monotonic within the same millisecond
final readonly class RamseyUuid7IdGenerator implements MessageIdGeneratorInterface
{
    public function generate(): string
    {
        return \Ramsey\Uuid\Uuid::uuid7()->toString();
    }
}

$outbox = new Outbox(storage: $storage, clock: $clock, idGenerator: new Uuid7IdGenerator());
```

The package ships no UUID implementation and depends on no UUID library —
the bundled storages hold an id of up to 255 bytes, so any format fits and the
choice stays yours.

### Recording several messages at once

A request that produces five events records five messages. `recordMany()`
takes drafts — everything `record()` takes, minus what the outbox fills in —
reads the clock once so the batch is one moment in the outbox's history, and
writes them through `saveBatch()` — one statement where the backend can. New
messages only: an id the storage already holds is the backend's error. Same
transactional obligation as `record()`:

```php
use Rasuvaeff\Outbox\OutboxMessageDraft;

$messages = $outbox->recordMany([
    new OutboxMessageDraft(type: 'order.created', payload: $created, aggregateId: 'order-42'),
    new OutboxMessageDraft(type: 'order.paid', payload: $paid, aggregateId: 'order-42', id: $paidEvent->getId()),
]);
// list<OutboxMessage>, in the order given; an empty list touches nothing
```

### Message priority

One outbox usually carries both bulk traffic (an HTTP journal, thousands of
rows a minute) and a few messages somebody is waiting for (an audit entry the
admin expects to see within seconds). When the sink is down and a backlog
builds up, a purely time-ordered claim drains the whole bulk backlog before
those few messages. `priority` reorders the claim:

```php
$outbox->record(type: 'audit.entry', payload: $json, priority: 10);
$outbox->record(type: 'http.exchange', payload: $json);               // priority 0
```

A storage hands out messages by `priority` descending, then `createdAt`
ascending — every eligible message of a higher priority before any of a lower
one; equal priorities keep the old time order, so an outbox that never sets a
priority behaves exactly as before. The retry policy still applies: a
high-priority message in its backoff window is not claimed.

The order is strict — there is no aging. A type that produces messages faster
than the consumer drains them would starve everything below it, so give a
priority above 0 only to low-volume types that never fill a claim on their own.
The range is `OutboxMessage::MIN_PRIORITY`..`MAX_PRIORITY` (-32768..32767, a
`SMALLINT` in every SQL backend); outside it the draft or message throws
`InvalidArgumentException`. `Serializer` carries the field; JSON without it
deserializes with priority 0.
`InMemoryStorage`, `rasuvaeff/outbox-pdo` and `rasuvaeff/yii3-outbox-db` all
store the priority and order the claim by it.

### Implementing storage

A storage serves two callers, and their writes must not be confused:

- `save()` and `saveBatch()` **record** a message. They belong to the
  application, go through `Outbox`, and own the row: `save()` inserts or
  replaces by id.
- `release()`, `markFailed()`, `markPublished()` and `markPublishedBatch()`
  record what a **worker** did with a message it claimed. They only ever update
  a row that exists.

A worker that could insert would bring back a row the application deleted while
the delivery was in flight — a purge, an erasure of a subject's data. That is
why the two are separate methods and not one upsert.

`claimReady()` is the primitive the whole polling loop rests on — `Processor`
calls it, never `findPending()`. It must atomically move messages to
`Processing` and return them, so that two workers polling the same table never
receive the same message, and it stamps each returned copy with a **claim
token**. `findPending()` is the read-only counterpart: safe for dashboards and
diagnostics, unsafe as a worker's fetch.

```php
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\Outbox\OutboxMessage;

final class DbStorage implements StorageInterface
{
    public function save(OutboxMessage $message): void
    {
        // INSERT INTO outbox ... ON CONFLICT(id) DO UPDATE ..., claimed_by = NULL
        // Must run on the caller's connection so it commits with the business write.
    }

    public function saveBatch(array $messages): void
    {
        // INSERT INTO outbox (...) VALUES (...), (...), (...)  -- new rows only;
        // a unique violation becomes DuplicateMessageException
    }

    public function claimReady(
        DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        array $types = [],
        int $limit = 1000,
    ): array {
        // Atomically: SELECT ids WHERE status = 'pending' [AND type IN (:types)]
        //     AND (attempts >= :maxAttempts
        //          OR last_attempt_at IS NULL
        //          OR last_attempt_at <= :thresholdForItsAttemptCount)
        //   ORDER BY priority DESC, created_at LIMIT :limit
        // then UPDATE outbox SET status = 'processing', claimed_by = :token, claimed_at = :now
        //   WHERE id IN (...) AND status = 'pending'
        // and return the rows read back by :token, each ->withClaimToken($token).
    }

    public function release(OutboxMessage $message): bool
    {
        // UPDATE outbox SET status = 'pending', attempts = ?, last_attempt_at = ?, claimed_by = NULL
        //   WHERE id = ? AND status = 'processing' AND claimed_by = :token
        // return whether a row was updated
    }

    public function markPublished(OutboxMessage $message): void
    {
        // UPDATE outbox SET status = 'published', ... WHERE id = ?   -- no token, no status
    }

    public function markPublishedBatch(array $messages): void
    {
        // UPDATE outbox SET status = 'published', ... WHERE id IN (:ids)
    }

    public function markFailed(OutboxMessage $message): bool
    {
        // UPDATE outbox SET status = 'failed', ... WHERE id = ?
        //   AND status = 'processing' AND claimed_by = :token      -- a claimed copy
        //   AND status IN ('pending', 'processing')                -- a copy without a token
    }

    public function findPending(array $types = [], int $limit = 1000): array
    {
        // SELECT * FROM outbox WHERE status = 'pending' [AND type IN (:types)] LIMIT :limit
        // Read-only: two workers would both get the same rows.
    }

    public function getById(string $id): ?OutboxMessage
    {
        // SELECT * FROM outbox WHERE id = ?
    }
}
```

The `attempts >= :maxAttempts` clause is not an optimisation and must not be
dropped. A message out of attempts cannot be retried, and the only thing left to
do with it is mark it `Failed` — which `Processor` can only do to a message the
storage handed it. Filter it out and nothing ever terminates it: it stays
`Pending`, invisible to an alert watching `Failed`, forever.

`$readyThresholds` comes from `RetryPolicy::readyThresholds($now)`: for an
attempt count, the latest `lastAttemptAt` that is ready at `$now`. The delay is
the core's business, and an implementation must not reconstruct it. A message
uses the threshold of the highest key at or below its attempt count; below the
lowest key it uses the lowest; with an empty map nothing is held back.
`RetryPolicy` waits the same delay after every attempt and gives a map of one
entry, but a storage must read it as a map — that is what lets a growing delay
arrive later without a new storage contract. In SQL it is one comparison per
key:

```sql
OR (attempts <= 1 AND last_attempt_at <= :t1)
OR (attempts  = 2 AND last_attempt_at <= :t2)
OR (attempts >= 3 AND last_attempt_at <= :t3)
```

`$now` is the moment of the claim by the caller's clock. A storage that records
when a claim was taken, for `findStaleClaims()`, records `$now`: the thresholds
and the age of a claim are then measured by one clock, not by the worker's and
the database's.

`saveBatch()` records new messages only. An id the storage already holds, or
one that occurs twice in the list, is a `DuplicateMessageException` and nothing
of the list is recorded — on every backend alike, so a caller of
`Outbox::recordMany()` can tell a repeated id from a failed database.
`ProcessingResult::$skipped` counts messages a batch claimed and then found not
ready; a storage that applies the threshold hands out none, so it reads `0`.

Whether an acknowledged row is kept as `Published` or deleted outright is the
storage's decision, not the caller's, and it applies to `markPublished()` and
`markPublishedBatch()` alike. `Processor` publishes one message at a time and
uses `markPublished()`: batching its acknowledgements would widen the window in
which a crash redelivers messages already handed to the publisher. A consumer
that delivers a batch as a unit — one bulk insert into an analytical store —
acknowledges it with `markPublishedBatch()`.

### Claim tokens and lost claims

A worker can lose its claim while it is still delivering: it was slower than
the stale-claim threshold, the claim was released and another worker took the
message over; or the application deleted or re-recorded the row. What the worker
writes afterwards is written about a message that is no longer its own.

| The worker then calls | Result |
|---|---|
| `release()` | Refused, `false`: the row is not `Processing` under this token. Nothing is written — a published message does not go back to `Pending`, a deleted one does not reappear |
| `markFailed()` | Refused, `false`: a message another worker delivered must not turn `Failed` |
| `markPublished()` | Lands. The delivery happened, so the acknowledgement is right whoever holds the row; refusing it would only guarantee a second delivery. A deleted row stays deleted |

`Processor` logs a refusal as a warning
(`Outbox message claim was lost before its outcome was recorded`, with
`messageId`, `attempts` and `write`) and moves on: the message is somebody
else's. The attempt the slow worker spent is not recorded.

A copy without a token — read with `getById()` or `findPending()` — is not
fenced: `release()` needs only a `Processing` row, `markFailed()` a `Pending` or
`Processing` one.

Two things follow for the application:

- **Record new data under a new id.** `save()` replaces by id, so re-recording
  `mail:7` while its previous payload is being delivered lets that delivery's
  acknowledgement close the new message too.
- **Delivery stays at-least-once.** A message taken over is delivered by both
  workers; the id is what the consumer deduplicates on.

### Operating the outbox

`ManageableStorageInterface` extends `StorageInterface` with what a dashboard, a
maintenance job and a console command need, and a worker does not.
`InMemoryStorage`, `rasuvaeff/outbox-pdo` and `rasuvaeff/yii3-outbox-db` implement it.

```php
use Rasuvaeff\Outbox\ManageableStorageInterface;

if ($storage instanceof ManageableStorageInterface) {
    $stats = $storage->stats();
    $stats->pending;                          // int
    $stats->processing;                       // int
    $stats->failed;                           // int
    $stats->published;                        // int
    $stats->total();                          // sum
    $stats->countOf(OutboxStatus::Failed);    // by enum case
    $stats->oldestPendingCreatedAt;           // ?DateTimeImmutable
    $stats->oldestPendingAgeSeconds($now);    // ?int — the gauge to alert on

    $storage->releaseStaleClaims($now->modify('-15 minutes')); // int: claims put back
    $storage->deleteByStatus(OutboxStatus::Published, $now->modify('-7 days'));
    $storage->deleteByAggregate(['user-42']); // erase what the outbox holds about a subject
}

$moved = $outbox->requeueFailed(types: ['order.created'], limit: 500);
// every Failed message of that type is Pending again with attempts reset;
// a storage that is not manageable makes this throw LogicException
```

- **Backlog.** `Processing` that only grows means workers die mid-batch;
  `Failed` that only grows means a publisher is broken. The snapshot is a gauge,
  not a ledger: two calls around a concurrent write may disagree.
- **Stale claims.** A worker killed between the claim and the outcome leaves its
  messages `Processing`. `findStaleClaims()` lists claims older than a
  threshold, `releaseStaleClaims()` puts them back to `Pending` without spending
  an attempt. Run it on a schedule, with a threshold well above the longest
  delivery — a claim released too early means a second delivery.
- **A message that kills its worker.** Releasing a claim spends no attempt, so
  the retry policy does not stop a message that brings its worker down every
  time. It comes back for ever, together with the messages claimed in the same
  batch, and its id keeps turning up in `findStaleClaims()`. Fail it by hand:
  read it with `getById($id)` and pass the copy to `markFailed()`, then release
  the rest. A smaller batch holds up fewer neighbours.
- **Requeue.** A message reaches `Failed` when its attempts run out or a
  publisher declares the failure terminal. `requeue()` only moves a message the
  storage *currently* holds as `Failed` — one a worker or another operator got
  to first is left alone and not counted.
- **Purges.** `deleteByStatus()` drops everything in a status, optionally only
  what was created before a moment. `deleteByAggregate()` drops every message of
  the given aggregates whatever its status (an empty list deletes nothing); call
  it inside the transaction that erases the subject. A message being delivered at
  that moment may still reach its consumer, but it cannot come back into the
  storage.

### Implementing a publisher

```php
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\PublishException;

final class RabbitPublisher implements PublisherInterface
{
    public function publish(OutboxMessage $message): void
    {
        try {
            // publish to RabbitMQ, Kafka, etc.
        } catch (\Throwable $e) {
            throw new PublishException(
                message: $e->getMessage(),
                outboxMessage: $message,
                previous: $e,
            );
        }
    }
}
```

Every `PublishException` is retried until the `RetryPolicy` runs out of
attempts. When the publisher knows no retry can fix it — the receiver is gone
(410), the payload was rejected as malformed — it says so, and `Processor`
marks the message `Failed` at once instead of spending the remaining attempts
on delaying the alert:

```php
throw PublishException::terminal(
    message: sprintf('Endpoint %s returned 410 Gone', $endpoint),
    outboxMessage: $message,
);
```

### Processing the outbox

```php
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;

$processor = new Processor(
    storage: $storage,
    publisher: $publisher,
    retryPolicy: new RetryPolicy(maxAttempts: 3, delaySeconds: 60),
    clock: $clock,
    batchSize: 100,
);

$result = $processor->process();
// $result->published — successfully published
// $result->failed   — publish failures and messages that ran out of attempts
// $result->skipped  — claimed but not yet ready for retry; 0 against a storage
//                     that applies the backoff in the claim, as it should
```

### Sharing a storage between consumers

`Processor` claims **every** pending message in the storage, whatever its
type. On a storage shared with another consumer that claims by type — a
`ClickHouseOutboxExporter` from `rasuvaeff/yii3-outbox-clickhouse`, a second
`Processor` with a different publisher — that is data loss: the unscoped
processor claims the other consumer's messages, its publisher does whatever it
does with a type it never expected (a webhook publisher with no endpoints for
it acknowledges silently), and the message is `Published` before the consumer
it was meant for ever sees it.

Scope each processor to the types it owns:

```php
$webhooks = new Processor(
    storage: $storage,
    publisher: $webhookPublisher,
    retryPolicy: $policy,
    clock: $clock,
    types: ['order.created', 'order.paid'],
);

$broker = new Processor(
    storage: $storage,
    publisher: $rabbitPublisher,
    retryPolicy: $policy,
    clock: $clock,
    types: ['inventory.reserved'],
);
```

The scope is forwarded to `claimReady()`, so a scoped processor
never even sees a foreign message. Without a scope (`types: null`, the
default) the processor claims everything — right for the common case of one
storage, one consumer.

An empty list is a scope with nothing in it: `types: []` claims nothing. That
matters when the list is computed — the types that currently have a
subscriber, say: when it comes out empty, the processor must not fall back to
claiming every type, which are exactly the messages it has no use for.

### Retry behaviour

When a publish fails:
- If attempts < `maxAttempts` → message stays `Pending`, will be retried after `delaySeconds`
- If attempts >= `maxAttempts` → message is marked `Failed` (terminal)
- If the publisher threw `PublishException::terminal()` → message is marked
  `Failed` at once, whatever the attempt count; the warning log carries
  `terminal: true`

Every message a batch claims leaves `Processing`. A message that is claimed
with its attempts already spent — restored from a backup, or left behind by a
`markFailed()` that never reached the database — is marked `Failed` on sight
rather than released back to `Pending`, which would make it circle claim → skip →
release forever with no alert on `Failed` ever firing.

A publisher that throws something other than `PublishException` is a bug, and
`process()` rethrows it: the failure is not silently retried as if it were a
delivery problem. Before the exception propagates, the current message is
persisted per the retry policy and every message the batch had claimed but not
yet attempted is released back to `Pending` (or failed, if it too was out of
attempts), so nothing is left in `Processing` for a human to find with raw SQL.

The same applies when the storage — not the publisher — is what fails. If
`markPublished()` throws after `publish()` succeeded, the message reached its
consumer and only the record of that did not. The acknowledgement gets a second
try; if that fails too, the message goes back to `Pending` and a later run
publishes it again. **This package delivers at least once**, and the
message id is what a consumer deduplicates on; leaving the row `Processing`
instead would be a row nothing in this API can move. That branch logs
`Outbox message was published but could not be marked published`, not the
publisher warning — during a storage incident an operator should not be sent to
debug the publisher.

The same holds for every other write of an outcome — `release()` after a
retryable failure, `markFailed()` after a terminal one or on an exhausted
message: if it throws, the message is still written with the outcome it was
meant to get, the attempt it just spent counted.

A write that is *refused* rather than failing is a different matter: the worker
lost its claim, and the message is left to whoever holds it now — see
[Claim tokens and lost claims](#claim-tokens-and-lost-claims).

The release is best-effort by construction: it reaches for the same storage that
may be the reason the batch aborted. Each of its writes — the current message's
outcome and every message put back — gets a second try, so a single failed call
(a deadlock, a serialization failure, a dropped connection) does not leave a row
in `Processing`; a storage that stays down cannot be told anything. What it does
guarantee is that its own failures are logged
(`Failed to persist an outbox message while aborting the batch`,
`Failed to release a claimed outbox message`) rather than thrown — the
exception you catch is always the one that aborted the batch, never a symptom
raised while reacting to it. A logger that throws changes nothing either: its
exceptions are dropped.

```php
$policy = new RetryPolicy(maxAttempts: 3, delaySeconds: 60);

$policy->shouldRetry($message);           // bool — attempts remaining?
$policy->isReadyForRetry($message, $now); // bool — delay elapsed?
$policy->readyThresholds($now);           // [attempts => DateTimeImmutable] — the same
                                          // question as boundaries a storage can filter on
```

### Using InMemoryStorage for tests

```php
use Rasuvaeff\Outbox\InMemoryStorage;

$storage = new InMemoryStorage();
$storage->save($message);

$pending = $storage->findPending();
$storage->count();
$storage->clear();
```

It follows the same contract as a database backend — update-only worker writes,
claim tokens (`claim-1`, `claim-2`, … so runs are reproducible), stale claims,
purges — and implements `ManageableStorageInterface`.

## API reference

### Outbox

| Method | Description |
|---|---|
| `__construct(storage, clock, idGenerator?)` | Main entry point; default generator = `RandomHexIdGenerator` |
| `record(type, payload, aggregateId?, id?, priority = 0)` | Create and persist message, returns `OutboxMessage`. `id` = the domain event's id; omitted → generator. `priority`: higher is claimed first — see [Message priority](#message-priority). Call inside the business transaction |
| `recordMany(list<OutboxMessageDraft>)` | Same for several messages: one clock read, one `saveBatch()`. New messages only. Returns `list<OutboxMessage>` in the order given; `[]` touches nothing |
| `requeueFailed(types = [], limit = 1000)` | Moves `Failed` messages back to `Pending` with attempts reset through `ManageableStorageInterface`; returns how many moved. `LogicException` when the storage is not manageable |

### OutboxMessageDraft

| Property | Description |
|---|---|
| `type`, `payload`, `aggregateId?`, `id?`, `priority = 0` | What `record()` takes; `type` and `id` must not be empty. Consumed by `recordMany()` |

### StorageInterface

| Method | Description |
|---|---|
| `save(message)` | Records: inserts, or replaces the row with the same id and drops its claim. Must commit with the business write — see [The transactional guarantee](#the-transactional-guarantee). Not for workers |
| `saveBatch(messages)` | Records several new messages in as few writes as the backend allows, under the `save()` contract. A duplicate id is the backend's error. Empty list is a no-op |
| `claimReady(now, readyThresholds, maxAttempts, types = [], limit = 1000)` | **Atomically** moves up to `limit` `Pending` messages to `Processing` and returns them with a claim token, higher `priority` first, then oldest first. Takes a message when it has never been attempted, was last attempted at or before `readyThreshold`, or has already spent `maxAttempts` attempts. What `Processor` uses; safe for concurrent workers |
| `release(message)` | Claimed → `Pending`, keeping the copy's attempts. Update-only, fenced by the claim token; `false` when the claim was lost |
| `markPublished(message)` | Terminal success. Update-only, not fenced |
| `markPublishedBatch(messages)` | `markPublished()` for every message, in as few writes as the backend allows. Empty list is a no-op |
| `markFailed(message)` | Terminal failure. Update-only, fenced; `false` when the claim was lost or the message is already `Published`/`Failed` |
| `findPending(types = [], limit = 1000)` | Read-only listing of `Pending` messages. No atomicity — for dashboards, not for workers |
| `getById(id)` | `?OutboxMessage` |

`types` filters by message type (empty = all), which is how several consumers
share one outbox. Since `claimReady()` hands a message to exactly one caller,
the type sets of independent consumers must not overlap — otherwise each message
reaches only whichever worker claimed it first.

### ManageableStorageInterface

Extends `StorageInterface` — see [Operating the outbox](#operating-the-outbox).

| Method | Description |
|---|---|
| `stats()` | An `OutboxStats` snapshot |
| `findFailed(types = [], limit = 1000)` | `Failed` messages, in claim order |
| `requeue(message)` | `Failed` → `Pending` with attempts reset (`OutboxMessage::withAttemptsReset()`). Returns `false`, touching nothing, when the storage no longer holds the message as `Failed` |
| `findStaleClaims(claimedBefore, limit = 1000)` | `Processing` messages claimed before the threshold, or with no claim time on record |
| `releaseStaleClaims(claimedBefore, limit = 1000)` | Puts them back to `Pending` without spending an attempt; returns how many |
| `deleteByStatus(status, olderThan?)` | Deletes messages in a status, optionally only those created before `olderThan`; returns how many |
| `deleteByAggregate(aggregateIds, types = [])` | Deletes every message of the aggregates, whatever its status; an empty list deletes nothing; returns how many |

### OutboxStats

| Property/Method | Description |
|---|---|
| `$pending`, `$processing`, `$published`, `$failed` | Counts; each non-negative |
| `$oldestPendingCreatedAt` | `?DateTimeImmutable`; `null` when nothing is pending |
| `total()` | Sum of the four counts |
| `countOf(status)` | The count for an `OutboxStatus` case |
| `oldestPendingAgeSeconds(now)` | Seconds since the oldest pending message was created, never negative; `null` without a timestamp |

### OutboxMessage

| Method | Description |
|---|---|
| `create(type, payload, aggregateId?, createdAt?, id?, priority = 0)` | Factory; `id` omitted → 32-char hex |
| `getId()` | Message ID: the one passed to `record()`, or 32 hex characters from the default generator |
| `getType()` | Message type |
| `getPayload()` | Raw payload string |
| `getStatus()` | `OutboxStatus` enum |
| `getCreatedAt()` | `DateTimeImmutable` |
| `getAttempts()` | Number of publish attempts |
| `getLastAttemptAt()` | `?DateTimeImmutable` |
| `getAggregateId()` | `?string` |
| `getPriority()` | `int`, default 0; higher is claimed first. Kept by every `with*()` |
| `withStatus(status)` | Returns new instance with status |
| `withAttempt(at)` | Returns new instance with incremented attempts and timestamp |
| `withAttemptsReset()` | Returns new instance as never attempted: `Pending`, zero attempts, no last attempt, no claim token. What a requeue stores |
| `getClaimToken()` | `?string`: the token of the claim this copy was handed out under; `null` for a copy that was not claimed. Kept by `withStatus()` and `withAttempt()`; not serialized |
| `withClaimToken(token)` | For storage implementations: stamps the copy handed out by `claimReady()` |

### MessageIdGeneratorInterface

| Implementation | Produces |
|---|---|
| `RandomHexIdGenerator` (default) | 32 hex characters, 128 random bits |
| your own | anything non-empty; `id` is `VARCHAR(255)` in the DB adapter |

### OutboxStatus

| Case | Value | Meaning |
|---|---|---|
| `Pending` | `'pending'` | Awaiting publication, including retries with `attempts > 0` |
| `Processing` | `'processing'` | Claimed by a worker; no other worker may take it |
| `Published` | `'published'` | Terminal success |
| `Failed` | `'failed'` | Terminal failure: retries exhausted or declared terminal by the publisher. Movable only by a requeue |

### RetryPolicy

| Method | Description |
|---|---|
| `__construct(maxAttempts, delaySeconds)` | Default: 3 attempts, 60s delay |
| `shouldRetry(message)` | Checks attempt count |
| `isReadyForRetry(message, now)` | Checks attempts + delay elapsed |
| `readyThresholds(now)` | `[1 => now - delaySeconds]`: the same check as boundaries per attempt count a storage can filter on. Feeds `StorageInterface::claimReady()` |

### Processor

| Method | Description |
|---|---|
| `__construct(storage, publisher, retryPolicy, clock, batchSize, logger, types)` | Default batch: 100. `types` (`?list<string>`, default `null` = every type; `[]` = none) scopes what this processor claims — see [Sharing a storage between consumers](#sharing-a-storage-between-consumers) |
| `process()` | Returns `ProcessingResult` |

### PublishException

| Method | Description |
|---|---|
| `__construct(message, outboxMessage, code = 0, previous = null, terminal = false)` | What a publisher throws on a delivery failure; retried per `RetryPolicy` |
| `terminal(message, outboxMessage, code = 0, previous = null)` | Static factory for a failure no retry can fix; `Processor` marks the message `Failed` at once |
| `getOutboxMessage()`, `isTerminal()` | Accessors |

### ProcessingResult

| Property/Method | Description |
|---|---|
| `$published` | Count of successfully published messages |
| `$failed` | Count of publish failures this run, plus messages claimed with no attempts left |
| `$skipped` | Count of claimed messages not ready for retry. `0` against a storage that applies the backoff in the claim |
| `total()` | Sum of all counters |

### Serializer

`Serializer` implements `SerializerInterface` — the extension point a storage
backend or transport uses to move a message across a boundary as a string. Swap
in your own implementation for a different wire format; the interface is the
contract, `Serializer` is the JSON default.

| Method | Description |
|---|---|
| `serialize(message)` | Message to JSON |
| `deserialize(data)` | JSON to Message |

`deserialize()` rejects every malformed input with `InvalidArgumentException` —
missing fields, wrong types, an unknown status, an unparsable or empty
datetime. A caller catching "bad input" never has to also catch `ValueError` or
`DateMalformedStringException` from a field the parser forgot to guard.

## Security

- Storage implementations must use parameterized queries for all user values.
- Message payload is stored as-is; validate before saving if needed.

## Examples

See [examples/](examples/) for complete usage examples.

## Development

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
