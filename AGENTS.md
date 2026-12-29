# AGENTS.md — Swoole Metrics Package Guide

## Project overview

`craftix/swoole-metrics` is a lightweight, dependency-free metrics package for long-running, multi-worker, fork-based Swoole applications (PHP 8.2+, ext-swoole 5.1/6.x). It stores a fixed schema in shared memory, uses native atomic increments, and keeps memory bounded by design.

## Source layout

- `src/MetricManager.php` — lifecycle, schema registration, atomic updates, sampling timer, aggregation/snapshot API.
- `src/Metric.php` — built-in metric enum and definitions.
- `src/Definition/MetricDefinition.php` — immutable metric schema (name, scope, type, aggregation, float flag, help) (`Craftix\Swoole\Metrics\Definition`).
- `src/Definition/MetricScope.php` — `WORKER` / `SERVER`.
- `src/Definition/MetricType.php` — `COUNTER` / `GAUGE`.
- `src/Definition/Aggregation.php` — `SUM` / `MAX` / `LAST`.
- `src/Store/MetricStore.php` — storage contract (`Craftix\Swoole\Metrics\Store`).
- `src/Store/TableMetricStore.php` — default `Swoole\Table` store.
- `src/Store/InMemoryMetricStore.php` — process-local store for tests/single-process usage.
- `src/Snapshot/MetricsSnapshot.php` — immutable snapshot DTO (`metrics`, `workers`, `definitions`, metadata) (`Craftix\Swoole\Metrics\Snapshot`).
- `src/Formatter/AbstractFormatter.php` — formatter base class (`Craftix\Swoole\Metrics\Formatter`).
- `src/Formatter/PrometheusFormatter.php` — Prometheus text format exporter.
- `src/Formatter/JsonFormatter.php` — JSON exporter.
- `examples/` — runnable examples.
- `tests/MetricManagerTest.php` — unit tests.
- `integration-tests/StressTest.php` — fork-based concurrency/heap test.
- `integration-tests/ServerTest.php` — real Swoole HTTP server test.
- `tests/support/double.php` — minimal Swoole double for no-extension environments (unit tests only).

## Commands

```bash
composer install
composer test            # unit tests
composer test:stress     # integration stress test
composer test:server     # integration HTTP server test
vendor/bin/phpunit       # all suites; ServerTest is #[RunInSeparateProcess]
METRICS_STRESS_ITERATIONS=5000000 composer test:stress
METRICS_TEST_DOUBLE=1 php -d auto_prepend_file=tests/support/double.php vendor/bin/phpunit tests/MetricManagerTest.php
```

Always run `composer test`, `composer test:stress`, and `composer test:server` after changes. Run HTTP/stress integration tests separately when debugging; never mix the Swoole test double with native Swoole.

## Invariants and rules

- **Fixed schema/rows:** Metric names are registered before forking. Rows are fixed (`0..workerCount-1` and a `server` row). No dynamic rows, labels, request IDs, or cardinality growth.
- **Atomicity:** Use native `MetricStore::incr/decr`; never implement counter updates as PHP read-modify-write.
- **Metric names:** ``\A[a-zA-Z][a-zA-Z0-9_]{0,62}\z`` only; reject reserved report keys `worker_count`, `current_worker`, `ram_usage_mb`, `workers`. Leading `__` is intentionally disallowed to protect internal columns.
- **Types:** `COUNTER` only allows `Aggregation::SUM`; `GAUGE` allows `SUM`, `MAX`, `LAST`.
- **Swoole stats mapping:** Map each `$server->stats()` key to exactly one metric (no duplicate metrics). Global stats (`request_count`, `response_count`, `connection_num`, `total_recv_bytes`, `total_send_bytes`, task/worker counters, etc.) must use `MetricScope::SERVER` and only the designated publisher writes them. Worker-local stats (`worker_request_count`, `worker_response_count`, `worker_dispatch_count`, `worker_concurrency`, `coroutine_num`, `coroutine_peek_num`) must use `MetricScope::WORKER`. Always guard against missing/new keys across Swoole versions and accept only numeric values; never throw because a stats key is absent.
- **Folder structure:** Root `src/` holds `MetricManager` and `Metric`; `src/Definition/` holds schema enums/definitions; `src/Store/` holds stores; `src/Formatter/` holds formatters; `src/Snapshot/` holds `MetricsSnapshot`. Keep PSR-4 namespaces aligned with folders.
- **Memory safety:** Never keep static references to managers, collectors, snapshots, or rows. Timer callbacks must use static closures + `WeakReference`. Do not retain per-request data. No unbounded arrays/log queues. Temporary arrays in snapshot/formatters must be local and released.
- **Lifecycle:** Construct before fork; `initialize()` in each worker; `stop()` clears the local timer; `destroy()` only in the creating process after all workers/readers stop. Never call `destroy()` in `WorkerStop`. Do not initialize the same manager in two workers in one process.
- **Collectors (`collectMetrics()`):** Must be bounded, non-blocking, non-yielding, and return absolute values for registered names. Missing names retain previous values. Do not merge network calls or request history.
- **Formatters:** Subclass `AbstractFormatter` and implement `format(MetricsSnapshot $snapshot): string`. Keep formatting stateless and allocation-bounded. Use `PrometheusFormatter`/`JsonFormatter` for built-in formats.
- **Stores:** Implement `MetricStore` for new backends; default must remain `TableMetricStore` for shared multi-worker Swoole. `InMemoryMetricStore` is only for tests/single-process.
- **Docblocks:** All new classes, methods, properties, and enum cases should have clear docblocks matching the existing style.
- **Backward compatibility:** Keep existing constructor named parameters and `getAllMetrics()`/`get()`/`initialize()`/`stop()`/`destroy()` behavior unless explicitly changed. Preserve single-pass behavior and existing error types (`InvalidArgumentException`, `LogicException`, `RuntimeException`).
- **Style:** `declare(strict_types=1);`, PSR-12-ish, 4 spaces, strict typing, explicit return types, no external runtime dependencies.
- **Tests:** Keep the suite green. Add/update tests for every behavior change. Server/stress integration tests fork processes and must stay isolated from the unit suite (`#[RunInSeparateProcess]` on server test; separate composer scripts). Do not remove the memory-growth assertion in `StressTest`.
- **Docs:** Update `README.md` when public API, constructor options, metrics, formatters, stores, or testing commands change. Keep it concise and example-driven. Update `CHANGELOG.md` for notable changes.

## Known environment notes

- Swoole may print a deprecation notice about `swoole_event_rshutdown()` on PHP 8.4/Swoole 6.3 during shutdown; this is extension-level noise, not a test failure.
- `phpunit.xml.dist` defines separate suites for unit, stress, and server tests. Avoid reintroducing `zend.assertions` in `phpunit.xml.dist` (PHP warns when set at runtime).
- The server test uses `#[RunInSeparateProcess]` because starting Swoole timers in the parent unit-test process before a fork can break the forked HTTP server.
