# Upgrade guide

## 0.1 → 1.0

Three changes; the first and the third concern only code that implements or
calls a storage directly.

### `claimReady()` takes the moment of the call and a map of thresholds

```php
// before
$storage->claimReady($policy->readyThreshold($now), $policy->getMaxAttempts(), $types, $limit);

// after
$storage->claimReady($now, $policy->readyThresholds($now), $policy->getMaxAttempts(), $types, $limit);
```

`RetryPolicy::readyThreshold()` is gone; `readyThresholds()` returns
`[attempt count => DateTimeImmutable]`. `Processor` does this for you.

If you implement `StorageInterface`:

- The readiness condition reads the map: a message uses the threshold of the
  highest key at or below its attempt count, the lowest key below that, and
  nothing is held back when the map is empty. With the shipped `RetryPolicy`
  the map has one entry and the result is what the single threshold gave.
- Record `$now` as the time of the claim instead of reading a clock of your
  own.

Take the updated storage package rather than patching: `rasuvaeff/outbox-pdo`,
`rasuvaeff/yii3-outbox-db`.

`InMemoryStorage` no longer takes a clock: `new InMemoryStorage()`.

### `saveBatch()` refuses a repeated id with `DuplicateMessageException`

An id the storage already holds, or one that occurs twice in the list, throws
`Rasuvaeff\Outbox\DuplicateMessageException`, and nothing of the list is
recorded. `InMemoryStorage` used to replace the stored message silently; a
database storage failed with its driver's error. A test that relied on
`recordMany()` replacing a message has to record under a new id.

### An empty `types` list of `Processor` claims nothing

`Processor`'s `types` argument is now `?array`, `null` by default. `null` means
every type, as the empty list used to; an empty list now means none.

- You never pass `types`, or pass a non-empty list: nothing to do.
- You pass `types: []` to mean "everything": drop the argument or pass `null`.
- You pass a computed list: an empty result now makes `process()` claim
  nothing instead of everything. That is almost certainly what the code meant.

The storage methods (`claimReady()`, `findPending()`, `findFailed()`,
`deleteByAggregate()`) and `Outbox::requeueFailed()` are unchanged: there an
empty list still means all types.

## From `rasuvaeff/yii3-outbox` 1.8.3 to `rasuvaeff/outbox`

The package was renamed; the code is the same.

1. Upgrade `rasuvaeff/yii3-outbox` to 1.8.3 first if you are on an older version, and follow its own upgrade notes.
2. Replace the requirement: `composer remove rasuvaeff/yii3-outbox`, then `composer require rasuvaeff/outbox`. The new package conflicts with the old one, so every package that still requires `rasuvaeff/yii3-outbox` has to move in the same update (`rasuvaeff/yii3-outbox-db`, `rasuvaeff/yii3-outbox-clickhouse`, `rasuvaeff/yii3-ab-testing-outbox`, the webhooks bridge).
3. Replace the namespace in application code, configuration and tests. There are no class aliases.

| Before | After |
|---|---|
| `Rasuvaeff\Yii3Outbox\*` | `Rasuvaeff\Outbox\*` |

Status values and stored data are unchanged: no data migration is needed.

### The storage contract changed

| Before | After |
|---|---|
| `RetryAwareStorageInterface`, `BatchSavingStorageInterface`, `BatchAcknowledgingStorageInterface` | part of `StorageInterface` |
| `RequeueableStorageInterface`, `StatsAwareStorageInterface` | `ManageableStorageInterface` |
| `StorageInterface::claim($types, $limit)` | `claimReady($readyThreshold, $maxAttempts, $types, $limit)` |
| `$storage->save($message->withStatus(OutboxStatus::Pending))` in a worker | `$storage->release($message)` |
| `markFailed(): void` | `markFailed(): bool` |
| `$storage instanceof StatsAwareStorageInterface` / `RequeueableStorageInterface` | `$storage instanceof ManageableStorageInterface` |
| `DbOutboxStorage::releaseStaleClaims()`, `findStaleClaims()`, `deleteByStatus()` reached through the concrete class | the same methods on `ManageableStorageInterface` |

**If you only use `Outbox`, `Processor` and a storage package**, replacing the
namespace and the interface names above is all there is.

**If your code settles claimed messages itself** (a custom worker or exporter):

- return a message with `release()`, never `save()`. `save()` now means "record
  this message" and drops whatever claim the row carried;
- handle `false` from `release()` and `markFailed()`: the claim was lost and
  nothing was written. Log it and move on; do not retry;
- keep the copies `claimReady()` returned — the claim token travels with them
  through `withStatus()` and `withAttempt()`. A copy re-read with `getById()`
  has no token and is not fenced.

**If you implement `StorageInterface`**, see "Implementing storage" in the
README. The rules: worker writes are update-only; `release()` and `markFailed()`
check the token; `markPublished()` does not; `claimReady()` keeps handing out
messages whose attempts are spent.

**Behaviour to expect after the upgrade:**

- a message deleted while a worker is delivering it stays deleted;
- a worker that outlives the stale-claim threshold no longer returns a message
  another worker already published, and the attempt it spent is not recorded;
- `InMemoryStorage::markPublished()` / `markFailed()` on a message that was
  never saved do nothing — tests that used them to create a row need `save()`.
