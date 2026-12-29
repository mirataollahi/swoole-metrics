<?php

declare(strict_types=1);

namespace Swoole;

// A deliberately process-local test double. NEVER load in production or use for concurrency tests.
if (extension_loaded('swoole')) {
    throw new \RuntimeException('Do not load the test double with native Swoole.');
}
\define('METRICS_TEST_DOUBLE', true);

final class Table
{
    public const TYPE_FLOAT = 6;
    public const TYPE_INT = 1;
    private array $columns = [];
    private array $rows = [];
    public function __construct(private int $size) {}
    public function column(string $name, int $type, int $size = 0): bool { $this->columns[$name] = $type; return true; }
    public function create(): bool { return true; }
    public function destroy(): bool { $this->rows = []; return true; }
    public function set(string $key, array $value): bool
    {
        if (!isset($this->rows[$key]) && count($this->rows) >= $this->size) { return false; }
        foreach ($value as $name => $number) {
            $this->rows[$key][$name] = $this->columns[$name] === self::TYPE_FLOAT ? (float) $number : (int) $number;
        }
        return true;
    }
    public function get(string $key, ?string $name = null): array|int|float|false
    {
        return $name === null ? ($this->rows[$key] ?? false) : ($this->rows[$key][$name] ?? false);
    }
    public function incr(string $key, string $name, int|float $amount = 1): int|float
    { $this->set($key, [$name => $this->get($key, $name) + $amount]); return $this->get($key, $name); }
    public function decr(string $key, string $name, int|float $amount = 1): int|float { return $this->incr($key, $name, -$amount); }
    public function getMemorySize(): int { return $this->size * count($this->columns) * 8; }
}
final class Timer
{
    private static array $callbacks = [];
    private static int $next = 0;
    public static function tick(int $interval, callable $callback): int { self::$callbacks[++self::$next] = $callback; return self::$next; }
    public static function clear(int $id): bool { $exists = self::exists($id); unset(self::$callbacks[$id]); return $exists; }
    public static function exists(int $id): bool { return isset(self::$callbacks[$id]); }
}
final class Coroutine
{
    public static function stats(): array { return ['coroutine_num' => 0]; }
}
