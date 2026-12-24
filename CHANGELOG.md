# Changelog

## Unreleased

- First release under the new name. This is `rasuvaeff/yii3-outbox` 1.8.3 moved to `rasuvaeff/outbox`: the package never depended on Yii, and the name now says so. The namespace is `Rasuvaeff\Outbox` (was `Rasuvaeff\Yii3Outbox`); classes, behaviour, statuses and the `Serializer` format are unchanged. There are no class aliases, and the package declares a `conflict` with `rasuvaeff/yii3-outbox`, so the two cannot be installed side by side. See `UPGRADE.md`. The history up to 1.8.3 stays in the [yii3-outbox changelog](https://github.com/rasuvaeff/yii3-outbox/blob/master/CHANGELOG.md).
