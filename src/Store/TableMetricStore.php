<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Store;

use LogicException;
use Swoole\Table;

/** Default MetricStore backed by a fixed-schema Swoole\Table shared between forked workers. */
final class TableMetricStore implements MetricStore
{
    /** Native shared table, or null after destroy(). */
    private ?Table $table;

    /**
     * @param int $size Number of fixed rows allocated in the table.
     */
    public function __construct(int $size = 64)
    {
        $this->table = new Table(max(64, $size));
    }

    /** @inheritDoc */
    public function column(string $name, bool $floatingPoint): bool
    {
        return $this->table()->column(
            $name,
            $floatingPoint ? Table::TYPE_FLOAT : Table::TYPE_INT,
            $floatingPoint ? 0 : 8,
        );
    }

    /** @inheritDoc */
    public function create(): bool
    {
        return $this->table()->create();
    }

    /** @inheritDoc */
    public function set(string $row, array $values): bool
    {
        return $this->table()->set($row, $values);
    }

    /** @inheritDoc */
    public function get(string $row): array|false
    {
        return $this->table()->get($row);
    }

    /** @inheritDoc */
    public function getValue(string $row, string $column): int|float|false
    {
        return $this->table()->get($row, $column);
    }

    /** @inheritDoc */
    public function incr(string $row, string $column, int|float $amount): int|float|false
    {
        return $this->table()->incr($row, $column, $amount);
    }

    /** @inheritDoc */
    public function decr(string $row, string $column, int|float $amount): int|float|false
    {
        return $this->table()->decr($row, $column, $amount);
    }

    /** @inheritDoc */
    public function getMemorySize(): int
    {
        return $this->table()->getMemorySize();
    }

    /** @inheritDoc */
    public function destroy(): bool
    {
        if ($this->table === null) {
            return true;
        }
        $destroyed = $this->table->destroy();
        $this->table = null;
        return $destroyed;
    }

    /** Return the live table or reject operations after destruction. */
    private function table(): Table
    {
        return $this->table ?? throw new LogicException('The metrics table has been destroyed.');
    }
}
