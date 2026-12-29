<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Formatter;

use Craftix\Swoole\Metrics\MetricManager;
use Craftix\Swoole\Metrics\Snapshot\MetricsSnapshot;

/** Base class for snapshot output formatters. */
abstract class AbstractFormatter
{
    /** Render a metrics snapshot into a text payload. */
    abstract public function format(MetricsSnapshot $snapshot): string;

    /** Convenience helper that snapshots a manager, then formats it. */
    final public function formatManager(MetricManager $manager, ?bool $includeWorkers = null): string
    {
        return $this->format($manager->snapshot($includeWorkers));
    }
}
