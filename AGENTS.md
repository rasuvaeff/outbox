# AGENTS.md — outbox

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/outbox` implements the transactional outbox pattern for any PHP project.
It provides a stateless core for storing messages in an outbox and publishing
them reliably with retry policies. Namespace: `Rasuvaeff\Outbox`.

Public API:
- `Outbox` — facade: `record(type, payload, aggregateId?, id?, priority = 0)` → `OutboxMessage`
- `MessageIdGeneratorInterface` — produces the message id when none is passed
- `RandomHexIdGenerator` — default: 32 random hex characters
- `OutboxMessage` — immutable message value object with `aggregateId` support
- `OutboxStatus` — enum: `Pending`, `Processing`, `Published`, `Failed`
- `SerializerInterface` / `Serializer` — JSON serialization
- `StorageInterface` — what the application and a worker need: `save`, `saveBatch`
  (record), `claimReady`, `release`, `markPublished`, `markPublishedBatch`,
  `markFailed` (worker), `findPending`, `getById`
- `ManageableStorageInterface` — the operator's side: `stats`, `findFailed`,
  `requeue`, `findStaleClaims`, `releaseStaleClaims`, `deleteByStatus`,
  `deleteByAggregate`
- `PublisherInterface` — publishing contract
- `PublishException` — thrown on publish failure
- `RetryPolicy` — configurable max attempts and delay, plus `readyThresholds()`
- `DuplicateMessageException` — `saveBatch()` met an id that is already taken
- `Processor` — fetches pending messages and publishes them, returns `ProcessingResult`
- `ProcessingResult` — published/failed/skipped counters
- `InMemoryStorage` — test implementation of `ManageableStorageInterface`

DB storages are separate packages: `rasuvaeff/outbox-pdo` (plain PDO) and
`rasuvaeff/yii3-outbox-db` (Yii DB).

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Storage is pluggable, and `save()` carries an unenforceable contract.**
   Never hardcode DB assumptions in core — use `StorageInterface` everywhere.
   That interface also states the invariant the whole pattern rests on:
   `Outbox::record()` must run inside the caller's business transaction, and the
   implementation must write through the caller's connection. The core opens no
   transaction and cannot enforce it, so it must stay documented in the
   `StorageInterface::save()` PHPDoc, both READMEs and `llms.txt`. Do not
   silently drop it.
4. **Preserve the public contract.** Update README + tests with any API change.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- `OutboxMessage` is `final readonly` — use `withStatus(OutboxStatus)` and
  `withAttempt(DateTimeImmutable)` for modifications (both return new instances).
- `Processor::process()` increments attempts before publishing via `withAttempt($now)`.
- **Retry flow**: if publish fails and `shouldRetry` returns true →
  `storage->release($message)` (back to `Pending`). Otherwise `markFailed`.
- **A worker's write never inserts, and `release()`/`markFailed()` are fenced by
  the claim token.** This is the reason the package split from the old
  `save()`-for-everything contract: an unconditional upsert let a failed
  delivery re-create a row the application had deleted (an erasure of a
  subject's data), and let a worker whose claim was released as stale move a
  published message back to `Pending` or to `Failed`. Do not reintroduce a
  `save()` call on any worker path, and do not make `release()`/`markFailed()`
  succeed for a row they do not hold — a `false` is logged
  (`Outbox message claim was lost before its outcome was recorded`) and the
  message is left to its new holder. `OutboxClusterMachine` pins both
  (`publishedIsFinal`, `forgottenStaysGone`) through the rules that reach into
  a delivery in flight (`claimExpiresDuringPublish`, `forgottenDuringPublish`).
- **`markPublished()` is not fenced, on purpose.** The delivery happened;
  refusing the acknowledgement would guarantee a second delivery. It is still
  update-only. The price is documented in the READMEs: a message re-recorded
  under the same id while its old payload is in flight is acknowledged by that
  delivery — new data goes under a new id.
- **Nothing leaves `process()` in `Processing`, and nothing stays `Pending`
  without attempts left.** A message claimed with its attempts already spent is
  failed on sight instead of being released back to `Pending` (it would circle
  claim → skip → release forever). A publisher throwing anything other than
  `PublishException` is rethrown — it is a bug, not a delivery failure — but
  only after the current message is persisted per the retry policy and the rest
  of the claimed batch is released. **Every write on an aborting batch gets a
  second try** (#49): the first failure is how the batch got there, and one
  failed call (deadlock, serialization failure) is not a storage that is down.
  The current message's outcome is the one it was meant to get — the `$settle`
  closure in `process()` is reassigned before each outcome write, so it always
  names the write that may have failed. `ProcessorOneShotFaultTest` pins every
  path and `ProcessorSimulationTest` (rasuvaeff/property-testing-sim) searches
  for new ones; raise its `runs`/`maxLength` locally after touching
  `process()`. Both invariants are pinned by a property
  test in `ProcessorTest`; do not "simplify" either branch away.
- `RetryPolicy::isReadyForRetry()` takes `DateTimeImmutable $now` — caller provides
  the clock, not the policy.
- **`claimReady()` must keep taking exhausted messages.** The readiness
  predicate in `claimReady()` exists to stop claiming messages that
  are still in backoff, but a message whose attempts are spent has to keep
  arriving: only `markFailed()` terminates it, and `Processor` can only fail a
  message the storage handed it. Drop the `attempts >= maxAttempts` disjunct
  and those rows stay `Pending` forever with no alert on `Failed` firing —
  the same trap the yii3-outbox 1.4.0 claim → skip → save fix closed, one layer down.
  `RetryPolicy::readyThresholds()` is the single source of the boundaries; a
  backend must never rebuild them from `delaySeconds`.
- **`claimReady()` takes a map of thresholds and the caller's `$now`** (1.0).
  `readyThresholds` is attempt count => the latest `lastAttemptAt` that is
  ready: the highest key at or below a message's count applies, the lowest key
  covers smaller counts, an empty map holds nothing back. `RetryPolicy` has one
  delay and returns one entry, but the contract is the map: a growing delay
  can then be added to the policy without touching `StorageInterface` — which
  a single threshold could not express, and which would have cost a major of
  the core and of every backend. A backend that reads only the first entry
  passes with today's policy and breaks with tomorrow's; `outbox-testing`
  feeds a multi-entry map for that reason. `$now` is what a storage records as
  the claim time, so `InMemoryStorage` has no clock of its own any more.
- **`saveBatch()` never replaces.** An id already stored, or twice in the
  list, is a `DuplicateMessageException` and nothing of the list is recorded.
  `InMemoryStorage` used to loop over `save()` and replace silently, while a
  database backend failed with a driver error: a test green on the reference
  storage was red in production.
- **`ProcessingResult::$skipped` is `0` against a correct storage.** It counts
  messages the batch claimed and then found not ready, and `claimReady()` hands
  out none. The check in the loop stays — time moves between the storage's
  query and the loop. A test asserting a non-zero `skipped` needs a storage that
  hands out messages still in backoff: `tests/Support/EagerStorage`
  (`ProcessorTest::eagerStorage()`), not `InMemoryStorage` directly.
- **`claimReady()` is what `Processor::process()` calls, not `findPending()`.** It
  must atomically move up to `$limit` `Pending` messages to `Processing` and
  return them, so concurrent workers never receive the same message. Every
  claimed message must end in `markPublished()`, `markFailed()` or
  `release()` — nothing may stay `Processing`. Docs that
  show `findPending()` as a worker's fetch teach non-atomic polling; keep the
  distinction explicit in README/`llms.txt`.
- **Claim order is `priority DESC, createdAt ASC`** (1.8.0). Strict, no aging:
  a high-priority type that outpaces the consumer starves everything below it,
  which is documented as the producer's responsibility (low-volume types only),
  not something the core compensates for. Equal priorities keep the historical
  time order, so the default `0` changes nothing. `InMemoryStorage::inClaimOrder()`
  is the reference; a backend must hand out every eligible higher-priority
  message before any lower one — a property test in `InMemoryStorageTest` pins it.
- `findPending(array $types = [], int $limit = 1000)` is the read-only
  counterpart: it must return `Pending` messages with any attempt count —
  `RetryPolicy` filters which are ready for retry — but it locks and marks
  nothing, so it is for dashboards and diagnostics, never a worker.
- `$types` restricts to those message types (empty = all) so several consumers
  (e.g. a generic `Processor` and a ClickHouse exporter) can share one outbox.
  Since `claimReady()` hands a message to exactly one caller, their type sets must not
  overlap, or an overlapping message reaches only the first claimer.
- **In the storage an empty `$types` is "all"; in `Processor` it is "none".**
  `Processor(types: null)` (the default) is every type, `types: []` claims
  nothing and does not call the storage at all. The asymmetry is deliberate: a
  processor's scope is often computed (the types that have a subscriber), and
  an empty result read as "all" made it claim the whole outbox for a publisher
  that then acknowledged messages it had nothing to do with. Do not "unify"
  the two readings in either direction.
- `InMemoryStorage` does not persist between requests — test use only. It
  implements `Countable` and `IteratorAggregate` alongside
  `ManageableStorageInterface`, and it is the reference for the contract:
  `outbox-testing` checks other storages against the behaviour pinned in
  `InMemoryStorageTest`. Claim tokens are `claim-N` from a counter so that
  simulation runs are reproducible.
- `Outbox` and `Processor` require `Psr\Clock\ClockInterface` injection.
- **Message id: domain id first, generator second.** `record(id: ...)` skips the
  generator entirely — that is the path that keeps republished domain events
  deduplicable downstream. `RandomHexIdGenerator` must stay the default:
  changing it silently rewrites every installation's id scheme.
- **No UUID library in `require` — deliberately.** `id` is `VARCHAR(255)` in
  `yii3-outbox-db`, so any format fits and the choice belongs to the
  application; the README shows the five-line generator for symfony/uid and
  ramsey/uuid. Unlike `yii3-audit-log` (whose column is `VARCHAR(32)`, where
  the hex-32 UUIDv7 trick is subtle enough to ship as a tested class), this
  package has no reason to pick a library for the user.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.

- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit; and
  `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects the public API or release
  process, also run `make release-check`. Paste the output.
