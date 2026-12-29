# Changelog

## 1.0.2

- Expanded built-in `server->stats()` coverage to all documented/observed fields with correct global vs worker-local scopes and no duplicate metrics.
- Handle missing, added, or non-numeric Swoole stats keys safely across Swoole versions.
- Organized definitions under `Craftix\Swoole\Metrics\Definition` and snapshots under `Craftix\Swoole\Metrics\Snapshot`.
- Updated tests and README for the complete stats list and folder layout.

## 1.0.1

- Organized stores under `Craftix\Swoole\Metrics\Store` and formatters under `Craftix\Swoole\Metrics\Formatter`.
- Check the store destroy result and keep constructor cleanup exceptions isolated.

## 1.0.0

- Fixed-schema Swoole Table storage with worker and server aggregation scopes.
- Optional runtime and server sampling, idempotent worker lifecycle, atomic counters.
- Custom metric definitions and string-backed enums; subclassable collector.
- Added metric types (`COUNTER`, `GAUGE`) and worker aggregation strategies (`SUM`, `MAX`, `LAST`).
- Added immutable `MetricsSnapshot` API and `AbstractFormatter`, `PrometheusFormatter`, `JsonFormatter`.
- Added `MetricStore` abstraction with `TableMetricStore` and `InMemoryMetricStore` under `Craftix\Swoole\Metrics\Store`.
- Organized formatters under `Craftix\Swoole\Metrics\Formatter`.
- Added optional metric help text for exporters.
- API, lifecycle, multi-process stress and HTTP integration tests.
- Renamed package from `craftix/swoole-metric-manager` to `craftix/swoole-metrics`; namespace moved to `Craftix\Swoole\Metrics`.
