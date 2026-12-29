<?php

declare(strict_types=1);

use Craftix\Swoole\Metrics\Definition\MetricDefinition;
use Craftix\Swoole\Metrics\MetricManager;
use Craftix\Swoole\Metrics\Definition\MetricScope;
use PHPUnit\Framework\TestCase;

final class StressTest extends TestCase
{
    public function testSharedMemoryConcurrencyAndBoundedHeap(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('ext-pcntl is required for the stress test.');
        }

        $workers = 4;
        $iterations = (int) (getenv('METRICS_STRESS_ITERATIONS') ?: 250000);
        self::assertGreaterThan(0, $iterations);

        $manager = new MetricManager(
            $workers,
            ['requests', new MetricDefinition('global_requests', MetricScope::SERVER)],
            intervalMilliseconds: 0,
        );
        $bytes = $manager->getMemorySize();
        $pids = [];

        for ($worker = 0; $worker < $workers; $worker++) {
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid, 'Fork failed.');

            if ($pid === 0) {
                // Child process: restore the default error handler so Swoole's
                // shutdown handler does not invoke PHPUnit's error handler at
                // process exit (which would turn shutdown notices into fatals).
                restore_error_handler();
                try {
                    $manager->initialize($worker);
                    for ($i = 0; $i < 1000; $i++) {
                        $manager->updateMetrics();
                        $manager->getAllMetrics(true);
                    }
                    $baseline = memory_get_usage(false);
                    for ($i = 0; $i < $iterations; $i++) {
                        $manager->increment('requests');
                        $manager->increment('global_requests');
                        if ($i % 100 === 0) {
                            $manager->updateMetrics();
                            $manager->getAllMetrics(true);
                        }
                    }
                    $growth = memory_get_usage(false) - $baseline;
                    self::assertTrue($growth < 1024 * 1024, 'Unexpected retained PHP heap growth.');
                    self::assertSame($bytes, $manager->getMemorySize());
                    fwrite(STDOUT, "Worker $worker: retained PHP heap change $growth bytes\n");
                    exit(0);
                } catch (\Throwable $error) {
                    fwrite(STDERR, $error . "\n");
                    exit(1);
                }
            }

            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            self::assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'Child failure.');
        }

        $all = $manager->getAllMetrics(true);
        self::assertSame($iterations * $workers, $all['requests']);
        self::assertSame($iterations * $workers, $all['global_requests']);
        foreach ($all['workers'] as $row) {
            self::assertSame($iterations, $row['requests']);
        }

        // A new process taking worker 0's slot must reset only that slot.
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid, 'Replacement fork failed.');
        if ($pid === 0) {
            restore_error_handler();
            $manager->initialize(0);
            exit(0);
        }
        pcntl_waitpid($pid, $status);
        self::assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
        self::assertSame(0, $manager->get('requests', 0));
        self::assertSame($iterations, $manager->get('requests', 1));
        self::assertSame($iterations * $workers, $manager->get('global_requests'));

        $manager->destroy();
    }
}
