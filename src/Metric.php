<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics;

/** General-purpose runtime and server metrics. */
enum Metric: string
{
    case COROUTINE_NUM = 'coroutine_num';
    case CONNECTION_COUNT = 'connection_count';
    case REQUEST_COUNT = 'request_count';
    case RESPONSE_COUNT = 'response_count';
    case RAM_USAGE = 'ram_usage';
    case CPU_USAGE = 'cpu_usage';
    case ACCEPT_CLIENT_COUNT = 'accept_client_count';
    case ABORT_CLIENT_COUNT = 'abort_client_count';
    case CLOSE_CLIENT_COUNT = 'close_client_count';

    /**
     * Helper method to get all metric names as a simple array of strings.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $metric): string => $metric->value, self::cases());
    }

    /** Return the storage, type and aggregation definition for this metric. */
    public function definition(): MetricDefinition
    {
        $scope = match ($this) {
            self::CONNECTION_COUNT, self::CPU_USAGE, self::ACCEPT_CLIENT_COUNT,
            self::ABORT_CLIENT_COUNT, self::CLOSE_CLIENT_COUNT => MetricScope::SERVER,
            default => MetricScope::WORKER,
        };

        $type = match ($this) {
            self::REQUEST_COUNT, self::RESPONSE_COUNT,
            self::ACCEPT_CLIENT_COUNT, self::ABORT_CLIENT_COUNT,
            self::CLOSE_CLIENT_COUNT => MetricType::COUNTER,
            default => MetricType::GAUGE,
        };

        $aggregation = match ($this) {
            self::CPU_USAGE, self::CONNECTION_COUNT => Aggregation::LAST,
            default => Aggregation::SUM,
        };

        return new MetricDefinition(
            $this->value,
            $scope,
            $this === self::CPU_USAGE,
            $type,
            $aggregation,
        );
    }
}
