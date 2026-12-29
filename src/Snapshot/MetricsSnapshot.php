<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Snapshot;

use Craftix\Swoole\Metrics\Metric;
use Craftix\Swoole\Metrics\Definition\MetricDefinition;

/** Immutable snapshot of aggregated metrics at one read point. */
final readonly class MetricsSnapshot
{
    /**
     * @param array<string, int|float> $metrics Aggregated values keyed by metric name.
     * @param array<int, array<string, int|float>> $workers Per-worker values when collected.
     * @param array<string, MetricDefinition> $definitions Registered metric definitions.
     * @param int $workerCount Number of configured worker rows.
     * @param int|null $currentWorker Local initialized worker ID, if any.
     * @param bool $includesWorkers Whether detailed worker rows were collected.
     */
    public function __construct(
        public array $metrics,
        public array $workers,
        public array $definitions,
        public int $workerCount,
        public ?int $currentWorker,
        public bool $includesWorkers = false,
    ) {
    }

    /** Convert the snapshot to the legacy flat/optional-workers array shape. */
    public function toArray(?bool $includeWorkers = null): array
    {
        $includeWorkers ??= $this->includesWorkers;
        $result = $this->metrics;
        $result['worker_count'] = $this->workerCount;
        $result['current_worker'] = $this->currentWorker;
        if (array_key_exists(Metric::RAM_USAGE->value, $this->metrics)) {
            $result['ram_usage_mb'] = $this->metrics[Metric::RAM_USAGE->value] / 1048576;
        }
        if ($includeWorkers) {
            $result['workers'] = $this->workers;
        }
        return $result;
    }

    /** Return the reduced RAM usage in MiB when the RAM metric is present. */
    public function getRamUsageMb(): ?float
    {
        if (!array_key_exists(Metric::RAM_USAGE->value, $this->metrics)) {
            return null;
        }
        return $this->metrics[Metric::RAM_USAGE->value] / 1048576;
    }
}
