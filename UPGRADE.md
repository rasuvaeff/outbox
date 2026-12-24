# Upgrade guide

## From `rasuvaeff/yii3-outbox` 1.8.3 to `rasuvaeff/outbox`

The package was renamed; the code is the same.

1. Upgrade `rasuvaeff/yii3-outbox` to 1.8.3 first if you are on an older version, and follow its own upgrade notes.
2. Replace the requirement: `composer remove rasuvaeff/yii3-outbox`, then `composer require rasuvaeff/outbox`. The new package conflicts with the old one, so every package that still requires `rasuvaeff/yii3-outbox` has to move in the same update (`rasuvaeff/yii3-outbox-db`, `rasuvaeff/yii3-outbox-clickhouse`, `rasuvaeff/yii3-ab-testing-outbox`, the webhooks bridge).
3. Replace the namespace in application code, configuration and tests. There are no class aliases.

| Before | After |
|---|---|
| `Rasuvaeff\Yii3Outbox\*` | `Rasuvaeff\Outbox\*` |

Class names, method signatures, status values and stored data are unchanged: no data migration is needed.
