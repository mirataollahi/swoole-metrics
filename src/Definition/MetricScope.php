<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Definition;

/** Defines where a metric is stored and how it is aggregated. */
enum MetricScope: string
{
    /** One value per worker, summed in server-wide reports. */
    case WORKER = 'worker';

    /** One shared value for the entire server, never summed across workers. */
    case SERVER = 'server';
}
