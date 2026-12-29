<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Store;

use LogicException;

/**
 * Process-local MetricStore intended for tests and single-process usage only.
 * It does not share data between forked workers.
 */
final class InMemoryMetricStore implements MetricStore
{
    /** @var array<string, bool> Column name mapped to floating-point flag. */
    private array $columns = [];

    /** @var array<string, array<string, int|float>> Fixed rows. */
    private array $rows = [];

    /** Whether create() has been called and destroy() has not. */
    private bool $created = false;

    /**
     * @param int $size Maximum number of rows accepted.
     */
    public function __construct(private readonly int $size = 1024)
    {
    }

    /** @inheritDoc */
    public function column(string $name, bool $floatingPoint): bool
    {
        if ($this->created) {
            return false;
        }
        $this->columns[$name] = $floatingPoint;
        return true;
    }

    /** @inheritDoc */
    public function create(): bool
    {
        if ($this->created) {
            return false;
        }
        $this->created = true;
        return true;
    }

    /** @inheritDoc */
    public function set(string $row, array $values): bool
    {
        $this->assertCreated();
        if (!isset($this->rows[$row]) && count($this->rows) >= $this->size) {
            return false;
        }
        $current = $this->rows[$row] ?? [];
        foreach ($values as $name => $number) {
            if (!array_key_exists($name, $this->columns)) {
                return false;
            }
            $current[$name] = $this->columns[$name] ? (float) $number : (int) $number;
        }
        $this->rows[$row] = $current;
        return true;
    }

    /** @inheritDoc */
    public function get(string $row): array|false
    {
        $this->assertCreated();
        return $this->rows[$row] ?? false;
    }

    /** @inheritDoc */
    public function getValue(string $row, string $column): int|float|false
    {
        $this->assertCreated();
        if (!array_key_exists($row, $this->rows) || !array_key_exists($column, $this->rows[$row])) {
            return false;
        }
        return $this->rows[$row][$column];
    }

    /** @inheritDoc */
    public function incr(string $row, string $column, int|float $amount): int|float|false
    {
        $current = $this->getValue($row, $column);
        if ($current === false) {
            return false;
        }
        $value = $this->columns[$column] ? (float) ($current + $amount) : (int) ($current + $amount);
        $this->rows[$row][$column] = $value;
        return $value;
    }

    /** @inheritDoc */
    public function decr(string $row, string $column, int|float $amount): int|float|false
    {
        return $this->incr($row, $column, -$amount);
    }

    /** @inheritDoc */
    public function getMemorySize(): int
    {
        $this->assertCreated();
        return $this->size * count($this->columns) * 8;
    }

    /** @inheritDoc */
    public function destroy(): bool
    {
        $this->rows = [];
        $this->created = false;
        return true;
    }

    /** Reject operations before create() and after destroy(). */
    private function assertCreated(): void
    {
        if (!$this->created) {
            throw new LogicException('The in-memory metrics store is not created.');
        }
    }
}
