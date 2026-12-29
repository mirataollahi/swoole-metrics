<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics\Store;

/**
 * Low-level row/column metric storage used by MetricManager.
 *
 * Implementations must provide bounded native atomic increments and fixed rows.
 */
interface MetricStore
{
    /** Define one typed column before create() is called. */
    public function column(string $name, bool $floatingPoint): bool;

    /** Allocate the backing storage. */
    public function create(): bool;

    /** Write selected columns to one row. Existing columns not listed remain unchanged. */
    public function set(string $row, array $values): bool;

    /** Read a complete row, or false when the row does not exist. */
    public function get(string $row): array|false;

    /** Read one column from a row, or false when the row/column does not exist. */
    public function getValue(string $row, string $column): int|float|false;

    /** Atomically add a non-negative amount to one column. */
    public function incr(string $row, string $column, int|float $amount): int|float|false;

    /** Atomically subtract a non-negative amount from one column. */
    public function decr(string $row, string $column, int|float $amount): int|float|false;

    /** Return the allocated shared-memory size in bytes. */
    public function getMemorySize(): int;

    /** Release the backing storage. */
    public function destroy(): bool;
}
