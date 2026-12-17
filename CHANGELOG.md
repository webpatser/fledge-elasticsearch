# Changelog

## v0.1.1 - 2026-12-17

### Added

- `proceedOnConflicts()` and `onConflicts('abort'|'proceed')` on the query builder, reachable from Eloquent (`Model::where(...)->proceedOnConflicts()->delete()`), for `_delete_by_query` with `conflicts=proceed` as in pdphilip/elasticsearch. Invalid options throw `InvalidArgumentException`.
- `ilm()` namespace: `putLifecycle`, `getLifecycle`, `deleteLifecycle`, `explainLifecycle`, each with an `*Async()` twin.
- `indices()` endpoints: `createDataStream`, `getDataStream`, `deleteDataStream`, `close`, `open`, `rollover`, each with an `*Async()` twin. Param names follow elasticsearch-php v9.
- `FakeTransport::respondUsing()`: build responses from the recorded request (NDJSON lines decoded under `lines`) once the queue is empty.

### Documentation

- README: writes after more than 2 s of keep-alive idle open a fresh connection by design (no safe retry for a write on a stale socket).

### Tests

- Regression canary for the POST-after-idle pool deadlock, in a child process with a hard 15 s timeout.

## v0.1.0 - 2026-12-17

- Initial release.
