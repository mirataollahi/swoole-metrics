<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Formatter;

use Craftix\Swoole\Metrics\Snapshot\MetricsSnapshot;
use JsonException;

/** Formats a MetricsSnapshot as a JSON object matching the legacy array output. */
final class JsonFormatter extends AbstractFormatter
{
    /**
     * @param bool $includeWorkers Include the nested workers object by default.
     * @param bool $pretty Print human-readable indented JSON.
     */
    public function __construct(
        private readonly bool $includeWorkers = true,
        private readonly bool $pretty = false,
    ) {
    }

    /**
     * @inheritDoc
     * @throws JsonException When a value cannot be encoded.
     */
    public function format(MetricsSnapshot $snapshot): string
    {
        $flags = JSON_THROW_ON_ERROR | ($this->pretty ? JSON_PRETTY_PRINT : 0);
        return json_encode($snapshot->toArray($this->includeWorkers), $flags);
    }
}
