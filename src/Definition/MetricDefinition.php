<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Definition;

use BackedEnum;
use InvalidArgumentException;

/** Immutable schema definition for a metric registered before the server starts. */
final readonly class MetricDefinition
{
    /** The public metric name and its Swoole Table column name. */
    public string $name;

    /** Semantic metric type. */
    public MetricType $type;

    /** Aggregation strategy used for worker-scoped metrics. */
    public Aggregation $aggregation;

    /**
     * Define a worker or server metric, using a signed 64-bit integer by default.
     *
     * @param string|BackedEnum $name Metric name or string-backed enum case.
     * @param MetricScope $scope Storage and aggregation scope.
     * @param bool $floatingPoint Whether the value is stored as a double.
     * @param MetricType|null $type Metric type; defaults to COUNTER.
     * @param Aggregation|null $aggregation Worker aggregation; defaults to SUM.
     * @param string|null $help Optional human-readable description used by formatters.
     */
    public function __construct(
        string|BackedEnum $name,
        /** Storage and aggregation scope. */
        public MetricScope $scope = MetricScope::WORKER,
        /** Whether the native column stores double-precision values. */
        public bool $floatingPoint = false,
        ?MetricType $type = null,
        ?Aggregation $aggregation = null,
        /** Optional human-readable description used by formatters. */
        public ?string $help = null,
    ) {
        $this->name = self::nameOf($name);
        if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,62}\z/', $this->name)) {
            throw new InvalidArgumentException('Metric names must contain 1-63 ASCII identifier characters.');
        }
        if (in_array($this->name, ['worker_count', 'current_worker', 'ram_usage_mb', 'workers'], true)) {
            throw new InvalidArgumentException("Reserved metric name: {$this->name}");
        }

        $this->type = $type ?? MetricType::COUNTER;
        $this->aggregation = $aggregation ?? Aggregation::SUM;

        if ($this->type === MetricType::COUNTER && $this->aggregation !== Aggregation::SUM) {
            throw new InvalidArgumentException(
                "Counter metric {$this->name} only supports the SUM aggregation.",
            );
        }
        if ($this->help !== null && $this->help === '') {
            throw new InvalidArgumentException("Metric help text cannot be empty: {$this->name}");
        }
    }

    /** Resolve a metric name without requiring application enums to implement an interface. */
    public static function nameOf(string|BackedEnum $metric): string
    {
        $name = $metric instanceof BackedEnum ? $metric->value : $metric;
        if (!is_string($name)) {
            throw new InvalidArgumentException('Only string-backed metric enums are supported.');
        }
        return $name;
    }
}
