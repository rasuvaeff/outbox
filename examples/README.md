# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `basic_usage.php` | Creating messages, processing outbox | No |
| `custom_storage.php` | Implementing `StorageInterface`: claim tokens, update-only worker writes, a message erased mid-delivery | No |
| `retry_policy.php` | Configuring retry behavior | No |
| `lost_claim.php` | A worker slower than the stale-claim threshold: its claim is taken over and its late failure changes nothing | No |
| `shared_storage.php` | Two scoped processors over one storage, a terminal publish failure, `stats()` and `requeueFailed()` | No |
