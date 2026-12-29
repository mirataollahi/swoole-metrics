# Swoole Metrics

Lightweight, dependency-free metrics for long-running, multi-worker Swoole applications. Stores a fixed schema in shared memory using `Swoole\Table`, with atomic native counters, per-worker sampling timers, and no database/Redis/framework requirement.

## Requirements

- 64-bit PHP 8.2+
- `ext-swoole` 5.1.x or 6.x
- Fork-based Swoole mode (`SWOOLE_PROCESS` recommended). Thread mode and OpenSwoole are not supported.
- Integration tests on Linux also need `pcntl` and (for the HTTP test) `posix`.

## Installation

```bash
composer require craftix/swoole-metrics
```

## Quick start

Create the manager **before** `Server::start()` so workers inherit the same table. Initialize it once in each monitored worker's `WorkerStart`.

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use Craftix\Swoole\Metrics\MetricManager;
use Craftix\Swoole\Metrics\Formatter\PrometheusFormatter;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;

$server = new Server('127.0.0.1', 9501, SWOOLE_PROCESS);
$server->set(['worker_num' => 4, 'max_request' => 0]);

$metrics = new MetricManager(
    workerCount: 4,
    metrics: ['app_requests'],
    server: $server, // Optional: samples Server::stats().
);

$server->on('WorkerStart', static function (Server $server, int $workerId) use ($metrics): void {
    $metrics->initialize($workerId);
});

$server->on('WorkerStop', static function () use ($metrics): void {
    $metrics->stop();
});

$server->on('Request', static function (Request $request, Response $response) use ($metrics): void {
    if (($request->server['request_uri'] ?? '/') === '/metrics') {
        $response->header('Content-Type', 'text/plain; version=0.0.4');
        $response->end($metrics->format(new PrometheusFormatter()));
        return;
    }

    $metrics->increment('app_requests');
    $response->end('OK');
});

$server->start();
$metrics->destroy(); // Only after ALL workers/readers stopped.
```

Keep metrics endpoints private or authenticated. The library does not open a network listener itself.

## Metric types and aggregation

Each metric has a `MetricScope` and a `MetricType`:

- `MetricScope::WORKER` — one row per worker; aggregated for server-wide reports.
- `MetricScope::SERVER` — one shared row; usually used for server-wide gauges/stats.
- `MetricType::COUNTER` — monotonic counter; only supports `Aggregation::SUM`.
- `MetricType::GAUGE` — point-in-time value; supports `SUM`, `MAX`, or `LAST`.

```php
use Craftix\Swoole\Metrics\Aggregation;
use Craftix\Swoole\Metrics\MetricDefinition;
use Craftix\Swoole\Metrics\MetricManager;
use Craftix\Swoole\Metrics\MetricScope;
use Craftix\Swoole\Metrics\MetricType;

$metrics = new MetricManager(
    workerCount: 4,
    metrics: [
        // Custom string names are supported (ASCII identifier, 1-63 chars).
        'app_requests',
        'jobs_processed_total',
        new MetricDefinition('latency_seconds', floatingPoint: true, help: 'Request latency'),
        new MetricDefinition('queue_depth', type: MetricType::GAUGE, aggregation: Aggregation::SUM),
        new MetricDefinition('peak_queue', type: MetricType::GAUGE, aggregation: Aggregation::MAX),
        new MetricDefinition('last_worker_state', type: MetricType::GAUGE, aggregation: Aggregation::LAST),
        new MetricDefinition('global_jobs', MetricScope::SERVER, help: 'Jobs across the server'),
    ],
);
```

Rules:
- Register all metrics before forking. Duplicate/unknown names throw.
- Names must match `[a-zA-Z][a-zA-Z0-9_]{0,62}` and cannot be `worker_count`, `current_worker`, `ram_usage_mb`, or `workers`.
- Counters already sum across workers, so prefer `WORKER` scope for high-throughput counters. Server-scoped counters share one contended row.
- `set()` accepts signed values; `increment()`/`decrement()` accept non-negative deltas only.
- Integer metrics accept only ints; float metrics accept ints or finite floats.

String-backed enums also work anywhere a metric name is accepted. You can extend collection by subclassing `MetricManager` and overriding `collectMetrics()` (return absolute values; never yield or grow arrays there).

## Built-in metrics

`Metric::values()` returns all built-in names. `includeDefaultMetrics: false` disables them.

| Metric | Scope | Type / aggregation | Source |
| --- | --- | --- | --- |
| `coroutine_num` | Worker | Gauge / SUM | `Coroutine::stats()` or `server->stats()` |
| `ram_usage` | Worker | Gauge / SUM | `memory_get_usage(true)` |
| `request_count` | Worker | Counter / SUM | `worker_request_count` |
| `response_count` | Worker | Counter / SUM | `worker_response_count` |
| `cpu_usage` | Server | Gauge / LAST | System 1-minute load average (not CPU %) |
| `connection_count` | Server | Gauge / LAST | `connection_num` |
| `accept_client_count` | Server | Counter / SUM | `accept_count` |
| `abort_client_count` | Server | Counter / SUM | `abort_count` |
| `close_client_count` | Server | Counter / SUM | `close_count` |

Missing server stats fields keep their previous value. Only the designated `serverMetricWorkerId` (default `0`) publishes server-scoped samples.

## Reading and formatting

`getAllMetrics()` returns the legacy array shape. `snapshot()` returns an immutable `MetricsSnapshot`.

```php
$array = $metrics->getAllMetrics();        // Flat aggregate.
$array = $metrics->getAllMetrics(true);    // Includes nested workers keyed by worker ID.

$snapshot = $metrics->snapshot(true);
$snapshot->metrics;                        // Aggregated metric values.
$snapshot->workers;                        // Per-worker values.
$snapshot->definitions;                    // MetricDefinition objects.
$snapshot->toArray();                      // Legacy array shape.
```

Formatters extend `Craftix\Swoole\Metrics\Formatter\AbstractFormatter` and receive a `MetricsSnapshot`:

```php
use Craftix\Swoole\Metrics\Formatter\JsonFormatter;
use Craftix\Swoole\Metrics\Formatter\PrometheusFormatter;

// Prometheus text format (aggregate samples):
$text = (new PrometheusFormatter())->format($metrics->snapshot());

// Prometheus with per-worker labels (requires includeWorkers snapshot):
$text = (new PrometheusFormatter(perWorker: true))->format($metrics->snapshot(true));

// JSON (includes workers by default):
$json = (new JsonFormatter(pretty: true))->format($metrics->snapshot(true));

// Or via the manager convenience method:
$text = $metrics->format(new PrometheusFormatter());
```

Register custom output by implementing `format(MetricsSnapshot $snapshot): string` in a subclass of `AbstractFormatter`.

## Storage

The default `Craftix\Swoole\Metrics\Store\TableMetricStore` wraps a fixed-schema `Swoole\Table` allocated once before fork. For tests or single-process use, `Craftix\Swoole\Metrics\Store\InMemoryMetricStore` provides the same `MetricStore` contract without shared memory. You can pass any `MetricStore` implementation via the constructor `store:` argument.

```php
use Craftix\Swoole\Metrics\Store\InMemoryMetricStore;
use Craftix\Swoole\Metrics\MetricManager;

$metrics = new MetricManager(1, ['jobs'], intervalMilliseconds: 0, store: new InMemoryMetricStore());
```

## Public API

| Method | Description |
| --- | --- |
| `initialize(int $workerId): void` | Binds this process to a worker ID and starts optional sampling. |
| `increment($metric, ?int $workerId = null, int\|float $amount = 1): void` | Atomic increment. |
| `decrement($metric, ?int $workerId = null, int\|float $amount = 1): void` | Atomic decrement. |
| `set($metric, int\|float $number, ?int $workerId = null): void` | Sets one metric value. |
| `get($metric, ?int $workerId = null): int\|float` | Reads one value. |
| `snapshot(?bool $includeWorkers = null): MetricsSnapshot` | Immutable metrics snapshot. |
| `getAllMetrics(?bool $includeWorkers = null): array` | Legacy aggregate array. |
| `format(AbstractFormatter $formatter, ?bool $includeWorkers = null): string` | Formats a snapshot. |
| `getWorkerMetrics(?int $workerId = null): array` | Worker-scoped metrics for one worker. |
| `updateMetrics(): bool` | Manual collection; returns false if overlapping/cancelled. |
| `getSamplingStatus(?int $workerId = null): array` | Last worker sample time and failure count. |
| `getServerSampledAt(): int` | Last server-wide sample timestamp. |
| `getWorkerId(): ?int` | Initialized local worker ID, or null. |
| `getWorkerCount(): int` | Configured worker count. |
| `getTimerId(): ?int` | Local timer ID, or null. |
| `getMemorySize(): int` | Allocated shared-table size in bytes. |
| `getDefinitions(): array` | Registered definitions keyed by name. |
| `stop(): void` | Clears only the local timer. |
| `destroy(): void` | Releases storage from the creating process; irreversible. |

## Lifecycle and performance notes

- Construct the manager before forking and initialize worker IDs inside each child. `initialize()` resets a new process's worker row; same-process repeated calls are idempotent.
- One timer per manager per worker. Static callbacks + `WeakReference` avoid retaining the manager; `stop()` and `__destruct()` clear the timer.
- Fixed rows (`0..workerCount-1` + server row) keep memory bounded. Never use request IDs/labels as metric names.
- `destroy()` is only valid in the creating process after all workers/readers have exited. Never call it in `WorkerStop`.
- No static caches or per-request history; arrays created by `snapshot()`/formatters are temporary.
- The designated server publisher has no automatic failover; check `getServerSampledAt()` for staleness.
- Reports are eventually consistent across rows; they are not a cross-worker transaction.
- Runtime collection uses `Coroutine::stats()`, `memory_get_usage(true)`, and load average; collectors must be bounded, non-blocking, and non-yielding.

## Testing

```bash
composer install
composer test          # Unit tests (tests/MetricManagerTest.php)
composer test:stress   # Multi-process stress test
composer test:server   # Real Swoole HTTP server test
vendor/bin/phpunit     # All suites (server test runs in a separate process)
```

Increase stress iterations:

```bash
METRICS_STRESS_ITERATIONS=5000000 composer test:stress
```

Without native Swoole, the limited process-local double can run unit tests only:

```bash
METRICS_TEST_DOUBLE=1 php -d auto_prepend_file=tests/support/double.php vendor/bin/phpunit tests/MetricManagerTest.php
```

## License

MIT. See [LICENSE](LICENSE).
