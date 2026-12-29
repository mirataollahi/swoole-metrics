<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Formatter;

use Craftix\Swoole\Metrics\Definition\MetricScope;
use Craftix\Swoole\Metrics\Definition\MetricType;
use Craftix\Swoole\Metrics\Snapshot\MetricsSnapshot;

/** Formats a MetricsSnapshot as Prometheus text exposition format (version 0.0.4). */
final class PrometheusFormatter extends AbstractFormatter
{
    /**
     * @param bool $perWorker When true and worker rows are present, emit one
     *                        labeled sample per worker instead of the aggregate.
     */
    public function __construct(private readonly bool $perWorker = false)
    {
    }

    /** @inheritDoc */
    public function format(MetricsSnapshot $snapshot): string
    {
        $lines = [];
        foreach ($snapshot->definitions as $name => $definition) {
            if (!array_key_exists($name, $snapshot->metrics)) {
                continue;
            }
            if ($definition->help !== null) {
                $lines[] = '# HELP ' . $name . ' ' . $this->escapeHelp($definition->help);
            }
            $type = $definition->type === MetricType::COUNTER ? 'counter' : 'gauge';
            $lines[] = '# TYPE ' . $name . ' ' . $type;

            if (
                $this->perWorker
                && $definition->scope === MetricScope::WORKER
                && $snapshot->includesWorkers
            ) {
                foreach ($snapshot->workers as $workerId => $row) {
                    if (!array_key_exists($name, $row)) {
                        continue;
                    }
                    $lines[] = $name . '{worker="' . $workerId . '"} ' . $this->formatValue($row[$name]);
                }
                continue;
            }

            $lines[] = $name . ' ' . $this->formatValue($snapshot->metrics[$name]);
        }

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /** Format a finite int or float as a Prometheus sample value. */
    private function formatValue(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /** Escape HELP text according to the Prometheus text format rules. */
    private function escapeHelp(string $help): string
    {
        return str_replace(["\\", "\n"], ["\\\\", "\\n"], $help);
    }
}
