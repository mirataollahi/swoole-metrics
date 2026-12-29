<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Definition;

/** Strategy used to combine worker-scoped values into a server-wide aggregate. */
enum Aggregation: string
{
    /** Sum all worker values. Required for counters. */
    case SUM = 'sum';

    /** Use the largest worker value. Useful for peak gauges. */
    case MAX = 'max';

    /** Use the value of the highest worker ID. Useful for gauges where the last sample wins. */
    case LAST = 'last';
}
