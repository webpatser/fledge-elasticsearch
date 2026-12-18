# Changelog

## v0.2.1 - 2026-12-18

### Added

- Per-request timeouts: `Client::withTimeout(?float $seconds)` returns a client on the same transport and pool whose requests (sync, `*Async()`, namespaces, msearch, bulk, the bulk window) use that timeout instead of `options.timeout`, shorter or longer. An expired request closes its socket and frees the pool slot. `0` means no limit, `null` the configured timeout. Never sent to Elasticsearch as a query param.
- `Request::$timeout` and `HttpTransport::timeoutFor()`, so a custom transport can honour the per-request timeout.
- `FakeTransport::lastTimeout()` to assert the timeout a request carried.

### Changed

- The request timeout (configured or per request) is now one deadline across all retry attempts: each retry gets the time left, and an expired deadline fails at once without further retries. A read that timed out was previously resent with a fresh full timeout.
- A request whose deadline passes while it waits for a pooled connection no longer marks its node dead.

## v0.2.0 - 2026-12-17

### Added

- `esql()` namespace: `query()` with named or positional params (never interpolated), `submit()`, `getAsyncQuery()`, `stopAsyncQuery()`, `deleteAsyncQuery()` and `from()`, each with an `*Async()` twin. Options include `include_execution_metadata`, `settings`, `tables` and `allow_partial_results`; a non-JSON `format` is rejected. Without `limit()` ES|QL returns at most 1000 rows. `EsqlResult` maps responses (row or columnar) to associative rows. `EsqlAsyncQuery::wait()` polls on fibers.
- Fluent ES|QL builder, `Model::esql()` and `esql()->from()`: `where` family, `keep`, `drop`, `eval`, `rename`, `stats(by:)`, `sort`, `limit(by:)`, `dedup` (compiles to `LIMIT 1 BY`, preview in 9.4 and 9.5), `lookupJoin`, `fork`, `fuse`, `raw`, `toEsql()` and `get()`, `first()`, `pluck()`, `count()`, `async()`. Values always go as `?pN` params; `Model::esql()` hydrates models while rows carry `_id`.
- Vector and hybrid search on the query builder and Eloquent: `knn()`, `semantic()`, `orSemantic()`, `hybrid()` with `Retrievers` (`standard`, `knn`, `rrf`, `linear`), `rerank()` (`text_similarity_reranker`) and `minScore()`.
- Schema: `denseVector()`, `semanticText()`, `sparseVector()`, `rankFeature()` and `rankFeatures()` on `Blueprint`.
- `inference()` namespace: `put`, `get`, `update`, `delete`, `infer`, plus `embed`, `sparseEmbed`, `completion` and `rerank` returning Collections, each with an `*Async()` twin.
- `asyncSearch()` namespace (`submit`, `get`, `status`, `delete`) with `AsyncSearchHandle::wait()`, `reindex(array $params)` in the elasticsearch-php style, and `reindexTask(from:, to:)` (plus `reindexTaskAsync()`) returning a `PendingTask` with `wait()`, `status()` and `cancel()`.
- A shared poller behind every `wait()`: it rejects a `pollInterval` of zero or less, long-polls async search and ES|QL, and a cancelled task throws `TaskFailedException`.
- `WaitTimeoutException` and `TaskFailedException`.
- `embed()` handles byte and bit embedding endpoints.
- `toEsql()` puts each command on its own line. Hybrid and `rerank()` default `rank_window_size` to `max(from + size, 10)`; the `rrf` and `linear` retrievers need an Enterprise or trial license (Basic answers 403).

### Changed

- README: the aggregation entry of the not-supported list now covers the DSL builder only; ES|QL `stats()` covers aggregations.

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
