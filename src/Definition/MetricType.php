<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Definition;

/** Semantic metric type, mainly used to decide aggregation and exporter hints. */
enum MetricType: string
{
    /** Monotonically increasing counter (increment/decrement operations). */
    case COUNTER = 'counter';

    /** Point-in-time value that may go up or down. */
    case GAUGE = 'gauge';
}
