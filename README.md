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
use Craftix\Swoole\Metrics\Definition\Aggregation;
use Craftix\Swoole\Metrics\Definition\MetricDefinition;
use Craftix\Swoole\Metrics\MetricManager;
use Craftix\Swoole\Metrics\Definition\MetricScope;
use Craftix\Swoole\Metrics\Definition\MetricType;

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

Every `server->stats()` field is mapped to exactly one metric; global stats stay server-wide and worker-local stats stay per-worker. Missing fields (for example task stats when task workers are disabled, or fields added/removed in another Swoole version) are ignored safely and keep their previous value. Unknown future fields are ignored.

| Metric | Scope | Type / aggregation | Source | Swoole scope |
| --- | --- | --- | --- | --- |
| `coroutine_num` | Worker | Gauge / SUM | `coroutine_num` or `Coroutine::stats()` | Worker-local |
| `coroutine_peek_num` | Worker | Gauge / SUM | `coroutine_peek_num` | Worker-local |
| `worker_concurrency` | Worker | Gauge / SUM | `worker_concurrency` | Worker-local |
| `ram_usage` | Worker | Gauge / SUM | `memory_get_usage(true)` | Worker-local |
| `worker_request_count` | Worker | Counter / SUM | `worker_request_count` | Worker-local |
| `worker_response_count` | Worker | Counter / SUM | `worker_response_count` | Worker-local |
| `worker_dispatch_count` | Worker | Counter / SUM | `worker_dispatch_count` | Worker-local |
| `cpu_usage` | Server | Gauge / LAST | 1-minute load average (not CPU %) | Global/system |
| `start_time` | Server | Gauge / LAST | `start_time` | Global |
| `connection_count` | Server | Gauge / LAST | `connection_num` | Global |
| `concurrency` | Server | Gauge / LAST | `concurrency` | Global |
| `accept_client_count` | Server | Counter / SUM | `accept_count` | Global |
| `abort_client_count` | Server | Counter / SUM | `abort_count` | Global |
| `close_client_count` | Server | Counter / SUM | `close_count` | Global |
| `request_count` | Server | Counter / SUM | `request_count` | Global |
| `response_count` | Server | Counter / SUM | `response_count` | Global |
| `dispatch_count` | Server | Counter / SUM | `dispatch_count` | Global |
| `total_recv_bytes` | Server | Counter / SUM | `total_recv_bytes` | Global |
| `total_send_bytes` | Server | Counter / SUM | `total_send_bytes` | Global |
| `pipe_packet_msg_id` | Server | Gauge / LAST | `pipe_packet_msg_id` | Global |
| `session_round` | Server | Gauge / LAST | `session_round` | Global |
| `min_fd` | Server | Gauge / LAST | `min_fd` | Global |
| `max_fd` | Server | Gauge / LAST | `max_fd` | Global |
| `worker_num` | Server | Gauge / LAST | `worker_num` | Global |
| `task_worker_num` | Server | Gauge / LAST | `task_worker_num` | Global |
| `user_worker_num` | Server | Gauge / LAST | `user_worker_num` | Global |
| `idle_worker_num` | Server | Gauge / LAST | `idle_worker_num` | Global |
| `task_idle_worker_num` | Server | Gauge / LAST | `task_idle_worker_num` | Global |
| `tasking_num` | Server | Gauge / LAST | `tasking_num` | Global |
| `task_count` | Server | Gauge / LAST | `task_count` | Global |
| `task_queue_num` | Server | Gauge / LAST | `task_queue_num` | Global |
| `task_queue_bytes` | Server | Gauge / LAST | `task_queue_bytes` | Global |

Notes:
- Global stats (`request_count`, `response_count`, `connection_num`, `total_recv_bytes`, etc.) are already summed by Swoole across workers. Do not use `worker_request_count` for server-wide totals unless you intentionally want the sum of current worker-lifetime counters.
- Only the designated `serverMetricWorkerId` (default `0`) publishes global/server-scoped samples.
- `request_count`/`response_count` are global Swoole totals and may lag by one sampling interval; `worker_request_count`/`worker_response_count` are current worker-local values.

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
