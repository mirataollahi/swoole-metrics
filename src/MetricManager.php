<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics;

use BackedEnum;
use Closure;
use Craftix\Swoole\Metrics\Definition\Aggregation;
use Craftix\Swoole\Metrics\Definition\MetricDefinition;
use Craftix\Swoole\Metrics\Definition\MetricScope;
use Craftix\Swoole\Metrics\Formatter\AbstractFormatter;
use Craftix\Swoole\Metrics\Snapshot\MetricsSnapshot;
use Craftix\Swoole\Metrics\Store\MetricStore;
use Craftix\Swoole\Metrics\Store\TableMetricStore;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Server;
use Swoole\Timer;
use Throwable;
use WeakReference;

/** Fixed-schema, shared-memory metric manager for fork-based Swoole applications. */
class MetricManager
{
    /** Shared row reserved for server-wide metrics. */
    private const SERVER_ROW = 'server';

    /** Internal column containing the last successful sample time. */
    private const SAMPLED_AT = '__sampled_at';

    /** Internal column containing the number of failed samples in this worker lifetime. */
    private const FAILURES = '__failures';

    /** Backing row/column store, allocated once before workers are forked. */
    private ?MetricStore $store;

    /** PID that allocated the store; only this process may explicitly destroy it. */
    private int $ownerPid;

    /** @var array<string, MetricDefinition> Fixed metric schema. */
    private array $definitions = [];

    /** @var array<string, MetricDefinition> Worker-scoped subset of the schema. */
    private array $workerDefinitions = [];

    /** @var array<string, MetricDefinition> Server-scoped subset of the schema. */
    private array $serverDefinitions = [];

    /** @var array<string, int> Precomputed zero values for worker initialization. */
    private array $resetData = [];

    /** ID of the local worker, or null before initialization. */
    private ?int $workerId = null;

    /** Process owning the local lifecycle and timer. */
    private ?int $workerPid = null;

    /** The only recurring timer owned by this manager in the local process. */
    private ?int $timerId = null;

    /** Guard against overlapping collector invocations in coroutines. */
    private bool $collecting = false;

    /** Lifecycle version used to discard samples interrupted by stop(). */
    private int $generation = 0;

    /** Monotonic time of the next permitted error notification, in nanoseconds. */
    private int $nextErrorAt = 0;

    /** @var (Closure(Throwable, int): void)|null Optional bounded error notification callback. */
    private ?Closure $onError;

    /** Include nested worker metrics in snapshots by default when enabled. */
    public bool $showWorkersMetrics = false;

    /**
     * Allocate the shared metric table before starting a server or process pool.
     *
     * @param int $workerCount Number of monitored worker IDs (0 through workerCount - 1).
     * @param iterable<MetricDefinition|string|BackedEnum> $metrics Additional custom metric definitions.
     * @param int $intervalMilliseconds Sampling interval; zero disables automatic sampling.
     * @param Server|null $server Optional Swoole server whose stats() will be sampled.
     * @param bool $collectRuntime Collect PHP memory, coroutine count and system load.
     * @param bool $includeDefaultMetrics Register the built-in metrics.
     * @param int $serverMetricWorkerId Worker responsible for sampling server-wide values.
     * @param callable(Throwable, int): void|null $onError Optional rate-limited collector error handler.
     * @param MetricStore|null $store Optional custom store; defaults to a fixed Swoole\Table store.
     */
    public function __construct(
        /** Number of configured worker rows. */
        private readonly int $workerCount,
        iterable $metrics = [],
        /** Interval in milliseconds; zero disables the timer. */
        private readonly int $intervalMilliseconds = 3000,
        /** Optional server stats source. */
        private readonly ?Server $server = null,
        /** Whether built-in process runtime sampling is enabled. */
        private readonly bool $collectRuntime = true,
        bool $includeDefaultMetrics = true,
        /** The single worker designated to sample server-wide metrics. */
        private readonly int $serverMetricWorkerId = 0,
        ?callable $onError = null,
        ?MetricStore $store = null,
    ) {
        if (PHP_INT_SIZE !== 8) {
            throw new RuntimeException('A 64-bit PHP build is required.');
        }
        if ($workerCount < 1 || $workerCount > 65535) {
            throw new InvalidArgumentException('workerCount must be between 1 and 65535.');
        }
        if ($intervalMilliseconds < 0 || $intervalMilliseconds > 2147483647) {
            throw new InvalidArgumentException('Invalid sampling interval.');
        }
        $this->ownerPid = getmypid() ?: throw new RuntimeException('Unable to identify the owner process.');
        $this->validateWorkerId($serverMetricWorkerId);
        $this->onError = $onError === null ? null : Closure::fromCallable($onError);

        if ($includeDefaultMetrics) {
            foreach (Metric::cases() as $metric) {
                $this->register($metric->definition());
            }
        }
        foreach ($metrics as $metric) {
            $this->register($metric instanceof MetricDefinition ? $metric : new MetricDefinition($metric));
        }
        if ($this->definitions === []) {
            throw new InvalidArgumentException('Register at least one metric.');
        }
        foreach ($this->definitions as $name => $definition) {
            if ($definition->scope === MetricScope::SERVER) {
                $this->serverDefinitions[$name] = $definition;
            } else {
                $this->workerDefinitions[$name] = $definition;
            }
        }

        $this->store = $store ?? new TableMetricStore(max(64, ($workerCount + 1) * 2));
        try {
            foreach ($this->definitions as $definition) {
                if (!$this->store->column($definition->name, $definition->floatingPoint)) {
                    throw new RuntimeException("Unable to create metric column: {$definition->name}");
                }
            }
            foreach ([self::SAMPLED_AT, self::FAILURES] as $column) {
                if (!$this->store->column($column, false)) {
                    throw new RuntimeException("Unable to create internal column: {$column}");
                }
            }
            if (!$this->store->create()) {
                throw new RuntimeException('Unable to allocate the shared metrics table.');
            }
            $this->resetData = array_fill_keys(array_keys($this->definitions), 0);
            $this->resetData[self::SAMPLED_AT] = 0;
            $this->resetData[self::FAILURES] = 0;
            for ($id = 0; $id < $workerCount; $id++) {
                $this->writeRow((string) $id, $this->resetData);
            }
            $this->writeRow(self::SERVER_ROW, $this->resetData);
        } catch (Throwable $error) {
            $this->releaseStore();
            throw $error;
        }
    }

    /** Register a unique definition during construction only. */
    private function register(MetricDefinition $definition): void
    {
        if (isset($this->definitions[$definition->name])) {
            throw new InvalidArgumentException("Duplicate metric: {$definition->name}");
        }
        $this->definitions[$definition->name] = $definition;
    }

    /**
     * Initialize a worker after it starts. Repeated calls in the same process are idempotent.
     * A replacement process resets its own row, not other workers or server counters.
     */
    public function initialize(int $workerId): void
    {
        $this->store();
        $this->validateWorkerId($workerId);
        $pid = getmypid();
        if ($pid === false) {
            throw new RuntimeException('Unable to identify the worker process.');
        }
        if ($this->workerPid !== $pid) {
            $this->workerPid = $pid;
            $this->workerId = $workerId;
            $this->timerId = null;
            $this->collecting = false;
            $this->nextErrorAt = 0;
            $this->generation++;
            $this->writeRow((string) $workerId, $this->resetData);
        } elseif ($this->workerId !== $workerId) {
            throw new LogicException('A manager can initialize only one worker ID per process.');
        }
        if ($this->timerId !== null || $this->intervalMilliseconds === 0 || $this->collecting) {
            return;
        }
        // Static callback + weak reference avoids retaining an otherwise unused manager.
        $reference = WeakReference::create($this);
        $generation = $this->generation;
        $id = Timer::tick($this->intervalMilliseconds, static function (int $timerId) use ($reference, $generation): void {
            $manager = $reference->get();
            if ($manager === null || $manager->generation !== $generation) {
                Timer::clear($timerId);
                return;
            }
            $manager->sampleSafely();
        });
        if ($id === false) {
            throw new RuntimeException('Unable to start the metrics timer.');
        }
        $this->timerId = $id;
        $this->sampleSafely();
    }

    /** Stop the local timer without destroying shared memory or resetting counters. */
    public function stop(): void
    {
        if ($this->workerPid !== getmypid()) {
            return;
        }
        $this->generation++;
        if ($this->timerId !== null) {
            Timer::clear($this->timerId);
            $this->timerId = null;
        }
    }

    /**
     * Release shared memory explicitly, only in the creating process after ALL users
     * of the table have exited. Never call this from WorkerStop or while workers run.
     * This manager cannot be reused afterwards.
     */
    public function destroy(): void
    {
        if ($this->ownerPid !== getmypid()) {
            throw new LogicException('Only the creating process may destroy shared memory.');
        }
        if ($this->store === null) {
            return;
        }
        if ($this->collecting) {
            throw new LogicException('Cannot destroy shared memory during collection.');
        }
        $this->stop();
        $store = $this->store;
        $this->store = null;
        if ($store !== null && !$store->destroy()) {
            throw new RuntimeException('Unable to destroy the metrics table.');
        }
    }

    /** Destroy the backing store during constructor cleanup without masking the original error. */
    private function releaseStore(): void
    {
        $store = $this->store;
        $this->store = null;
        if ($store !== null) {
            try {
                $store->destroy();
            } catch (Throwable) {
                // Cleanup must not hide the original construction error.
            }
        }
    }

    /** Access the backing store, rejecting operations after explicit destruction. */
    private function store(): MetricStore
    {
        return $this->store ?? throw new LogicException('The metrics table has been destroyed.');
    }

    /** Release the local timer if the manager is no longer referenced. */
    public function __destruct()
    {
        $this->stop();
    }

    /** Prevent accidental cloning of a manager and its process-local timer state. */
    private function __clone()
    {
    }

    /** Return the initialized local worker ID, if any. */
    public function getWorkerId(): ?int
    {
        return $this->workerPid === getmypid() ? $this->workerId : null;
    }

    /** Return the number of configured worker rows. */
    public function getWorkerCount(): int
    {
        return $this->workerCount;
    }

    /** Return the local timer ID for diagnostics, or null when stopped. */
    public function getTimerId(): ?int
    {
        return $this->getWorkerId() === null ? null : $this->timerId;
    }

    /** Return the allocated Swoole shared-memory size in bytes. */
    public function getMemorySize(): int
    {
        return $this->store()->getMemorySize();
    }

    /** Return the fixed schema keyed by metric name. @return array<string, MetricDefinition> */
    public function getDefinitions(): array
    {
        return $this->definitions;
    }

    /**
     * Increment a metric atomically. A server metric uses its single shared row.
     * Integer metrics accept integer deltas only; floats accept either numeric type.
     */
    public function increment(string|BackedEnum $metric, ?int $workerId = null, int|float $amount = 1): void
    {
        $this->change($this->definition($metric), $workerId, $amount, false);
    }

    /** Decrement a metric atomically, without a read-modify-write sequence in PHP. */
    public function decrement(string|BackedEnum $metric, ?int $workerId = null, int|float $amount = 1): void
    {
        $this->change($this->definition($metric), $workerId, $amount, true);
    }

    /** Apply an atomic non-negative delta to a single registered column. */
    private function change(MetricDefinition $definition, ?int $workerId, int|float $amount, bool $subtract): void
    {
        if ($amount < 0) {
            throw new InvalidArgumentException('Delta must be non-negative.');
        }
        $this->validateValue($definition, $amount);
        $row = $this->resolveRow($definition, $workerId);
        $result = $subtract
            ? $this->store()->decr($row, $definition->name, $amount)
            : $this->store()->incr($row, $definition->name, $amount);
        if ($result === false) {
            throw new RuntimeException("Unable to update metric: {$definition->name}");
        }
    }

    /** Set a metric without replacing unrelated columns in its row. */
    public function set(string|BackedEnum $metric, int|float $number, ?int $workerId = null): void
    {
        $definition = $this->definition($metric);
        $this->validateValue($definition, $number);
        $this->writeRow($this->resolveRow($definition, $workerId), [$definition->name => $number]);
    }

    /** Retrieve a worker-local or server-wide value. Unknown metrics throw an exception. */
    public function get(string|BackedEnum $metric, ?int $workerId = null): int|float
    {
        $definition = $this->definition($metric);
        $value = $this->store()->getValue($this->resolveRow($definition, $workerId), $definition->name);
        if ($value === false) {
            throw new RuntimeException("Unable to read metric: {$definition->name}");
        }
        return $value;
    }

    /**
     * Return an immutable snapshot of aggregated and optional per-worker metrics.
     * Reports are eventually consistent, not a transaction spanning all workers.
     */
    public function snapshot(?bool $includeWorkers = null): MetricsSnapshot
    {
        $includeWorkers ??= $this->showWorkersMetrics;
        $totals = [];
        foreach ($this->workerDefinitions as $name => $definition) {
            $totals[$name] = $definition->aggregation === Aggregation::MAX
                ? null
                : ($definition->floatingPoint ? 0.0 : 0);
        }

        $workers = [];
        for ($id = 0; $id < $this->workerCount; $id++) {
            $row = $this->readRow((string) $id);
            $workerRow = [];
            foreach ($this->workerDefinitions as $name => $definition) {
                $value = $row[$name];
                $workerRow[$name] = $value;
                $aggregation = $definition->aggregation;
                if ($aggregation === Aggregation::SUM) {
                    $totals[$name] += $value;
                } elseif ($aggregation === Aggregation::MAX) {
                    $totals[$name] = $totals[$name] === null ? $value : max($totals[$name], $value);
                } else {
                    $totals[$name] = $value;
                }
            }
            if ($includeWorkers) {
                $workers[$id] = $workerRow;
            }
        }
        foreach ($this->workerDefinitions as $name => $definition) {
            if ($totals[$name] === null) {
                $totals[$name] = $definition->floatingPoint ? 0.0 : 0;
            }
        }

        $global = $this->readRow(self::SERVER_ROW);
        foreach ($this->serverDefinitions as $name => $definition) {
            $totals[$name] = $global[$name];
        }

        return new MetricsSnapshot(
            $totals,
            $workers,
            $this->definitions,
            $this->workerCount,
            $this->getWorkerId(),
            $includeWorkers,
        );
    }

    /**
     * Aggregate all worker rows exactly once, then read the single server row.
     * Reports are eventually consistent, not a transaction spanning all workers.
     *
     * @return array<string, mixed>
     */
    public function getAllMetrics(?bool $includeWorkers = null): array
    {
        $includeWorkers ??= $this->showWorkersMetrics;
        return $this->snapshot($includeWorkers)->toArray($includeWorkers);
    }

    /** Format the current metrics snapshot using the given formatter. */
    public function format(AbstractFormatter $formatter, ?bool $includeWorkers = null): string
    {
        return $formatter->format($this->snapshot($includeWorkers));
    }

    /** Return only worker-scoped metrics for a single worker. @return array<string, int|float> */
    public function getWorkerMetrics(?int $workerId = null): array
    {
        $row = $this->readRow((string) $this->requireWorker($workerId));
        $result = [];
        foreach ($this->workerDefinitions as $name => $definition) {
            $result[$name] = $row[$name];
        }
        return $result;
    }

    /** Return the last sample timestamp (Unix seconds; zero means never) and failed sample count. */
    public function getSamplingStatus(?int $workerId = null): array
    {
        $row = $this->readRow((string) $this->requireWorker($workerId));
        return ['sampled_at' => $row[self::SAMPLED_AT], 'failures' => $row[self::FAILURES]];
    }

    /** Return the last successful server-wide sample timestamp in Unix seconds. */
    public function getServerSampledAt(): int
    {
        return $this->readRow(self::SERVER_ROW)[self::SAMPLED_AT];
    }

    /**
     * Collect one sample immediately in the initialized worker. Errors propagate to the caller.
     * Returns false when another invocation is already collecting or the sample was cancelled.
     */
    public function updateMetrics(): bool
    {
        $this->store();
        $workerId = $this->getWorkerId() ?? throw new LogicException('Initialize the worker before collecting.');
        if ($this->collecting) {
            return false;
        }
        $this->collecting = true;
        $generation = $this->generation;
        try {
            $worker = [];
            $global = [];
            $sampledAt = time();
            foreach ($this->collectMetrics() as $name => $value) {
                $definition = $this->definition($name);
                $this->validateValue($definition, $value);
                if ($definition->scope === MetricScope::SERVER) {
                    if ($workerId === $this->serverMetricWorkerId) {
                        $global[$name] = $value;
                    }
                } else {
                    $worker[$name] = $value;
                }
            }
            if ($generation !== $this->generation) {
                return false;
            }
            $worker[self::SAMPLED_AT] = $sampledAt;
            $this->writeRow((string) $workerId, $worker);
            if ($global !== []) {
                $global[self::SAMPLED_AT] = $sampledAt;
                $this->writeRow(self::SERVER_ROW, $global);
            }
            return true;
        } finally {
            $this->collecting = false;
        }
    }

    /**
     * Extension hook: return a bounded array of absolute metric values for this worker.
     * Override and merge parent::collectMetrics() to add custom gauges or snapshots.
     * Never collect per-request history or use yielding/network operations here.
     * Omitted metric names retain their previous value.
     *
     * @return array<string, int|float>
     */
    protected function collectMetrics(): array
    {
        $metrics = [];
        if ($this->collectRuntime) {
            $metrics[Metric::RAM_USAGE->value] = memory_get_usage(true);
            $coroutines = Coroutine::stats();
            if (isset($coroutines['coroutine_num'])) {
                $metrics[Metric::COROUTINE_NUM->value] = $coroutines['coroutine_num'];
            }
            if ($this->isServerMetricWorker() && function_exists('sys_getloadavg')) {
                $load = sys_getloadavg();
                if ($load !== false) {
                    $metrics[Metric::CPU_USAGE->value] = (float) $load[0];
                }
            }
        }
        if ($this->server !== null) {
            $stats = $this->server->stats();
            if (is_array($stats)) {
                // Worker-local stats come from the current worker process.
                $mapping = [
                    'worker_request_count' => Metric::WORKER_REQUEST_COUNT->value,
                    'worker_response_count' => Metric::WORKER_RESPONSE_COUNT->value,
                    'worker_dispatch_count' => Metric::WORKER_DISPATCH_COUNT->value,
                    'worker_concurrency' => Metric::WORKER_CONCURRENCY->value,
                    'coroutine_num' => Metric::COROUTINE_NUM->value,
                    'coroutine_peek_num' => Metric::COROUTINE_PEEK_NUM->value,
                ];
                if ($this->isServerMetricWorker()) {
                    // Server-wide stats already aggregate all workers in Swoole.
                    $mapping += [
                        'start_time' => Metric::START_TIME->value,
                        'connection_num' => Metric::CONNECTION_COUNT->value,
                        'concurrency' => Metric::CONCURRENCY->value,
                        'abort_count' => Metric::ABORT_CLIENT_COUNT->value,
                        'accept_count' => Metric::ACCEPT_CLIENT_COUNT->value,
                        'close_count' => Metric::CLOSE_CLIENT_COUNT->value,
                        'request_count' => Metric::REQUEST_COUNT->value,
                        'response_count' => Metric::RESPONSE_COUNT->value,
                        'dispatch_count' => Metric::DISPATCH_COUNT->value,
                        'total_recv_bytes' => Metric::TOTAL_RECV_BYTES->value,
                        'total_send_bytes' => Metric::TOTAL_SEND_BYTES->value,
                        'pipe_packet_msg_id' => Metric::PIPE_PACKET_MSG_ID->value,
                        'session_round' => Metric::SESSION_ROUND->value,
                        'min_fd' => Metric::MIN_FD->value,
                        'max_fd' => Metric::MAX_FD->value,
                        'worker_num' => Metric::WORKER_NUM->value,
                        'task_worker_num' => Metric::TASK_WORKER_NUM->value,
                        'user_worker_num' => Metric::USER_WORKER_NUM->value,
                        'idle_worker_num' => Metric::IDLE_WORKER_NUM->value,
                        'task_idle_worker_num' => Metric::TASK_IDLE_WORKER_NUM->value,
                        'tasking_num' => Metric::TASKING_NUM->value,
                        'task_count' => Metric::TASK_COUNT->value,
                        'task_queue_num' => Metric::TASK_QUEUE_NUM->value,
                        'task_queue_bytes' => Metric::TASK_QUEUE_BYTES->value,
                    ];
                }
                foreach ($mapping as $source => $target) {
                    // Missing keys are normal across Swoole versions; retain the last value.
                    if (array_key_exists($source, $stats) && (is_int($stats[$source]) || is_float($stats[$source]))) {
                        $metrics[$target] = $stats[$source];
                    }
                }
            }
        }
        return array_intersect_key($metrics, $this->definitions);
    }

    /** Whether the current worker is designated to publish server-wide samples. */
    protected function isServerMetricWorker(): bool
    {
        return $this->getWorkerId() === $this->serverMetricWorkerId;
    }

    /** Catch collector errors without retaining exceptions or repeatedly flooding the logger. */
    private function sampleSafely(): void
    {
        try {
            $this->updateMetrics();
        } catch (Throwable $error) {
            $workerId = $this->getWorkerId();
            if ($workerId === null) {
                return;
            }
            try {
                $this->store()->incr((string) $workerId, self::FAILURES, 1);
            } catch (Throwable) {
                // A broken store must not hide the original collector error.
            }
            $now = hrtime(true);
            if ($now >= $this->nextErrorAt) {
                $this->nextErrorAt = $now + 60_000_000_000;
                if ($this->onError !== null) {
                    try {
                        ($this->onError)($error, $workerId);
                    } catch (Throwable) {
                        // A broken logging integration must not stop future samples.
                    }
                }
            }
        }
    }

    /** Resolve a registered metric or reject an unknown name. */
    private function definition(string|BackedEnum $metric): MetricDefinition
    {
        $name = MetricDefinition::nameOf($metric);
        return $this->definitions[$name] ?? throw new InvalidArgumentException("Unknown metric: {$name}");
    }

    /** Reject invalid worker IDs before accessing shared memory. */
    private function validateWorkerId(int $workerId): void
    {
        if ($workerId < 0 || $workerId >= $this->workerCount) {
            throw new InvalidArgumentException("Worker ID out of range: {$workerId}");
        }
    }

    /** Resolve an explicit worker ID or the current process's initialized worker ID. */
    private function requireWorker(?int $workerId): int
    {
        $workerId ??= $this->getWorkerId() ?? throw new LogicException('Initialize the worker or specify a worker ID.');
        $this->validateWorkerId($workerId);
        return $workerId;
    }

    /** Resolve the fixed row key; server-scoped metrics do not accept a worker ID. */
    private function resolveRow(MetricDefinition $definition, ?int $workerId): string
    {
        if ($definition->scope === MetricScope::SERVER) {
            if ($workerId !== null) {
                throw new InvalidArgumentException('Server-scoped metrics do not accept a worker ID.');
            }
            return self::SERVER_ROW;
        }
        return (string) $this->requireWorker($workerId);
    }

    /** Validate the numeric type and reject NaN and infinity before native storage. */
    private function validateValue(MetricDefinition $definition, int|float $value): void
    {
        if ((!$definition->floatingPoint && !is_int($value)) || (is_float($value) && !is_finite($value))) {
            throw new InvalidArgumentException("Invalid numeric value for {$definition->name}");
        }
    }

    /** Write selected columns to a known shared row, checking the native return value. */
    private function writeRow(string $row, array $values): void
    {
        if (!$this->store()->set($row, $values)) {
            throw new RuntimeException("Unable to write metrics row: {$row}");
        }
    }

    /** Read one complete row in a single native call. */
    private function readRow(string $row): array
    {
        $values = $this->store()->get($row);
        if ($values === false) {
            throw new RuntimeException("Unable to read metrics row: {$row}");
        }
        return $values;
    }
}
