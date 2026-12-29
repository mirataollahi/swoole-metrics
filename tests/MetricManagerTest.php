<?php

declare(strict_types=1);

use Craftix\Swoole\Metrics\Definition\Aggregation;
use Craftix\Swoole\Metrics\Store\InMemoryMetricStore;
use Craftix\Swoole\Metrics\Formatter\JsonFormatter;
use Craftix\Swoole\Metrics\Metric;
use Craftix\Swoole\Metrics\Definition\MetricDefinition;
use Craftix\Swoole\Metrics\MetricManager;
use Craftix\Swoole\Metrics\Definition\MetricScope;
use Craftix\Swoole\Metrics\Definition\MetricType;
use Craftix\Swoole\Metrics\Formatter\PrometheusFormatter;
use PHPUnit\Framework\TestCase;

enum SuiteMetric: string
{
    case JOBS = 'jobs';
}

final class MetricManagerTest extends TestCase
{
    private MetricManager $metrics;

    protected function setUp(): void
    {
        $this->metrics = new MetricManager(
            3,
            [
                SuiteMetric::JOBS,
                new MetricDefinition('latency', floatingPoint: true),
                new MetricDefinition('global_jobs', MetricScope::SERVER),
            ],
            intervalMilliseconds: 0,
            collectRuntime: false,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->metrics)) {
            try {
                $this->metrics->destroy();
            } catch (\Throwable) {
                // Table may already be destroyed; a stopped manager leaves no timer.
            }
        }
    }

    public function testWorkerIdIsNullBeforeInitialization(): void
    {
        self::assertNull($this->metrics->getWorkerId());
        self::assertNull($this->metrics->getTimerId());
    }

    public function testGetBeforeInitializationThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->metrics->get(SuiteMetric::JOBS);
    }

    public function testIncrementDecrementSetAndGet(): void
    {
        $this->metrics->initialize(1);
        $this->metrics->set(SuiteMetric::JOBS, 10, 0);
        $this->metrics->increment(SuiteMetric::JOBS, 0, 3);
        $this->metrics->decrement(SuiteMetric::JOBS, 0, 2);
        self::assertSame(11, $this->metrics->get(SuiteMetric::JOBS, 0));

        $this->metrics->set(SuiteMetric::JOBS, 20); // current worker 1
        $this->metrics->set(SuiteMetric::JOBS, 30, 2);
        self::assertSame(20, $this->metrics->get(SuiteMetric::JOBS));
        self::assertSame(30, $this->metrics->get(SuiteMetric::JOBS, 2));
    }

    public function testReinitializationIsIdempotentForSameWorker(): void
    {
        $this->metrics->initialize(1);
        $this->metrics->set(SuiteMetric::JOBS, 20);
        $this->metrics->initialize(1);
        self::assertSame(20, $this->metrics->get(SuiteMetric::JOBS));
    }

    public function testReinitializationWithDifferentWorkerIdThrows(): void
    {
        $this->metrics->initialize(1);
        $this->expectException(\LogicException::class);
        $this->metrics->initialize(0);
    }

    public function testServerScopedMetricRejectsWorkerId(): void
    {
        $this->metrics->initialize(1);
        $this->expectException(\InvalidArgumentException::class);
        $this->metrics->get(Metric::CONNECTION_COUNT, 0);
    }

    public function testGetAllMetricsAggregatesWorkersAndServerRow(): void
    {
        $metrics = $this->metrics;
        $metrics->initialize(1);
        $metrics->set(SuiteMetric::JOBS, 10, 0);
        $metrics->set(SuiteMetric::JOBS, 20);   // worker 1
        $metrics->set(SuiteMetric::JOBS, 30, 2);
        $metrics->set(Metric::RAM_USAGE, 1048576, 0);
        $metrics->set(Metric::RAM_USAGE, 2097152, 1);
        $metrics->set(Metric::CONNECTION_COUNT, 40000);
        $metrics->set(Metric::CPU_USAGE, 1.25);
        $metrics->increment('global_jobs', amount: 4);

        $all = $metrics->getAllMetrics(true);

        self::assertSame(60, $all['jobs']); // 10 + 20 + 30
        self::assertSame(40000, $all['connection_count']);
        self::assertSame(1.25, $all['cpu_usage']);
        self::assertSame(3, $all['ram_usage_mb']); // (1048576 + 2097152) / 1048576
        self::assertSame(4, $all['global_jobs']);
        self::assertSame(10, $all['workers'][0]['jobs']);
        self::assertArrayNotHasKey('connection_count', $all['workers'][0]);
        self::assertSame(3, $all['worker_count']);
        self::assertSame(1, $all['current_worker']);
    }

    public function testWorkersAreExcludedByDefault(): void
    {
        $this->metrics->initialize(1);
        self::assertArrayNotHasKey('workers', $this->metrics->getAllMetrics());
    }

    public function testWorkersAreIncludedWhenFlagEnabled(): void
    {
        $this->metrics->showWorkersMetrics = true;
        $this->metrics->initialize(1);
        self::assertArrayHasKey('workers', $this->metrics->getAllMetrics());
    }

    public function testLargeIntegerIsStoredExactly(): void
    {
        $this->metrics->initialize(1);
        $big = 9007199254740993;
        $this->metrics->set(SuiteMetric::JOBS, $big, 0);
        self::assertSame($big, $this->metrics->get(SuiteMetric::JOBS, 0));
    }

    public function testLatencyFloatMetric(): void
    {
        $this->metrics->initialize(1);
        $this->metrics->increment('latency', amount: 0.25);
        $this->metrics->decrement('latency', amount: 0.125);
        self::assertSame(0.125, $this->metrics->get('latency'));
    }

    public function testUnknownMetricIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->metrics->get('unknown');
    }

    public function testInvalidWorkerIdsAreRejected(): void
    {
        $this->metrics->initialize(1);
        $this->expectException(\InvalidArgumentException::class);
        $this->metrics->get(SuiteMetric::JOBS, -1);
    }

    public function testOutOfRangeWorkerIdIsRejected(): void
    {
        $this->metrics->initialize(1);
        $this->expectException(\InvalidArgumentException::class);
        $this->metrics->get(SuiteMetric::JOBS, 3);
    }

    public function testFloatRejectedOnIntegerMetric(): void
    {
        $this->metrics->initialize(1);
        $this->expectException(\InvalidArgumentException::class);
        $this->metrics->set(SuiteMetric::JOBS, 1.5);
    }

    public function testInfinityRejectedOnFloatMetric(): void
    {
        $this->metrics->initialize(1);
        $this->expectException(\InvalidArgumentException::class);
        $this->metrics->set('latency', \INF);
    }

    public function testNegativeDeltaIsRejected(): void
    {
        $this->metrics->initialize(1);
        $this->expectException(\InvalidArgumentException::class);
        $this->metrics->increment(SuiteMetric::JOBS, amount: -1);
    }

    public function testDuplicateMetricIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MetricManager(1, ['same', 'same'], intervalMilliseconds: 0, collectRuntime: false);
    }

    public function testReservedMetricNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MetricDefinition('worker_count');
    }

    public function testSubclassCollectorMergesCustomGauges(): void
    {
        $custom = new class (1, ['manual', 'gauge', new MetricDefinition('global', MetricScope::SERVER)],
            intervalMilliseconds: 0, collectRuntime: false, includeDefaultMetrics: false) extends MetricManager {
            protected function collectMetrics(): array
            {
                return ['gauge' => 7, 'global' => 12];
            }
        };
        $custom->initialize(0);
        $custom->increment('manual');
        self::assertTrue($custom->updateMetrics());
        self::assertSame(1, $custom->get('manual'));
        self::assertSame(7, $custom->get('gauge'));
        self::assertSame(12, $custom->get('global'));
        self::assertIsInt($custom->getSamplingStatus()['sampled_at']);
        self::assertGreaterThan(0, $custom->getSamplingStatus()['sampled_at']);
        self::assertIsInt($custom->getServerSampledAt());
        self::assertGreaterThan(0, $custom->getServerSampledAt());
        self::assertArrayNotHasKey('ram_usage', $custom->getAllMetrics());
        $custom->destroy();
    }

    public function testUpdateMetricsPropagatesCollectorException(): void
    {
        $broken = new class (1, ['jobs'], intervalMilliseconds: 0, collectRuntime: false,
            includeDefaultMetrics: false) extends MetricManager {
            protected function collectMetrics(): array
            {
                throw new \RuntimeException('Sample failed');
            }
        };
        $broken->initialize(0);
        $this->expectException(\RuntimeException::class);
        $broken->updateMetrics();
        $broken->destroy();
    }

    public function testManagerWithNoIntervalHasNoTimer(): void
    {
        $metrics = new MetricManager(1, ['jobs'], intervalMilliseconds: 0, collectRuntime: false);
        $metrics->initialize(0);
        self::assertNull($metrics->getTimerId());
        $metrics->destroy();
    }

    public function testTimerIsCreatedAndCleared(): void
    {
        $timer = new MetricManager(1, intervalMilliseconds: 10000, collectRuntime: false);
        $timer->initialize(0);
        $id = $timer->getTimerId();
        self::assertIsInt($id);
        self::assertTrue(\Swoole\Timer::exists($id));

        $timer->initialize(0);
        self::assertSame($id, $timer->getTimerId());

        $timer->stop();
        self::assertNull($timer->getTimerId());
        self::assertFalse(\Swoole\Timer::exists($id));
        $timer->destroy();
    }

    public function testTimerIsClearedWhenManagerIsUnset(): void
    {
        $timer = new MetricManager(1, intervalMilliseconds: 10000, collectRuntime: false);
        $timer->initialize(0);
        $id = $timer->getTimerId();
        $reference = \WeakReference::create($timer);
        unset($timer);
        self::assertNull($reference->get());
        self::assertFalse(\Swoole\Timer::exists($id));
    }

    public function testErrorHandlerIsCalledOncePerMinute(): void
    {
        $errors = 0;
        $broken = new class (1, intervalMilliseconds: 10000,
            onError: static function () use (&$errors): void { $errors++; }) extends MetricManager {
            protected function collectMetrics(): array
            {
                throw new \RuntimeException('Sample failed');
            }
        };
        $broken->initialize(0);
        self::assertSame(1, $errors);
        self::assertSame(1, $broken->getSamplingStatus()['failures']);

        // Re-initializing the same worker bumps the generation and restarts sampling.
        $broken->stop();
        $broken->initialize(0);
        self::assertSame(1, $errors); // rate-limited: not called again within a minute
        self::assertSame(2, $broken->getSamplingStatus()['failures']);
        $broken->stop();
        $broken->destroy();
    }

    public function testGaugeAggregationStrategies(): void
    {
        $metrics = new MetricManager(
            3,
            [
                new MetricDefinition('queue_sum', floatingPoint: false, type: MetricType::GAUGE),
                new MetricDefinition('queue_max', floatingPoint: false, type: MetricType::GAUGE, aggregation: Aggregation::MAX),
                new MetricDefinition('queue_last', floatingPoint: true, type: MetricType::GAUGE, aggregation: Aggregation::LAST),
            ],
            intervalMilliseconds: 0,
            collectRuntime: false,
            includeDefaultMetrics: false,
            store: new InMemoryMetricStore(),
        );
        $metrics->set('queue_sum', 1, 0);
        $metrics->set('queue_sum', 2, 1);
        $metrics->set('queue_sum', 3, 2);

        $metrics->set('queue_max', -5, 0);
        $metrics->set('queue_max', 10, 1);
        $metrics->set('queue_max', 4, 2);

        $metrics->set('queue_last', 1.5, 0);
        $metrics->set('queue_last', 2.5, 1);
        $metrics->set('queue_last', 3.5, 2);

        $all = $metrics->getAllMetrics();
        self::assertSame(6, $all['queue_sum']);
        self::assertSame(10, $all['queue_max']);
        self::assertSame(3.5, $all['queue_last']);
        $metrics->destroy();
    }

    public function testCounterRejectsNonSumAggregation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MetricDefinition('bad_counter', type: MetricType::COUNTER, aggregation: Aggregation::MAX);
    }

    public function testEmptyHelpTextIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MetricDefinition('bad_help', help: '');
    }

    public function testCustomMetricNamesAndInMemoryStore(): void
    {
        $metrics = new MetricManager(
            2,
            ['custom_metric_2', 'custom_total'],
            intervalMilliseconds: 0,
            collectRuntime: false,
            includeDefaultMetrics: false,
            store: new InMemoryMetricStore(),
        );
        $metrics->initialize(1);
        $metrics->increment('custom_metric_2', amount: 5);
        $metrics->increment('custom_total', amount: 3, workerId: 0);
        self::assertSame(5, $metrics->get('custom_metric_2'));
        self::assertSame(8, $metrics->getAllMetrics()['custom_metric_2'] + $metrics->getAllMetrics()['custom_total']);
        self::assertGreaterThan(0, $metrics->getMemorySize());
        $metrics->destroy();
    }

    public function testPrometheusFormatter(): void
    {
        $metrics = new MetricManager(
            2,
            [
                new MetricDefinition('app_jobs', help: 'Jobs processed'),
                new MetricDefinition('queue_depth', type: MetricType::GAUGE),
                new MetricDefinition('global_jobs', MetricScope::SERVER),
            ],
            intervalMilliseconds: 0,
            collectRuntime: false,
            includeDefaultMetrics: false,
            store: new InMemoryMetricStore(),
        );
        $metrics->set('app_jobs', 4, 0);
        $metrics->set('app_jobs', 6, 1);
        $metrics->set('queue_depth', 9, 0);
        $metrics->increment('global_jobs', amount: 2);

        $prometheus = (new PrometheusFormatter())->format($metrics->snapshot());
        self::assertStringContainsString("# HELP app_jobs Jobs processed\n", $prometheus);
        self::assertStringContainsString("# TYPE app_jobs counter\napp_jobs 10\n", $prometheus);
        self::assertStringContainsString("# TYPE queue_depth gauge\nqueue_depth 9\n", $prometheus);
        self::assertStringContainsString("# TYPE global_jobs counter\nglobal_jobs 2\n", $prometheus);

        $perWorker = (new PrometheusFormatter(true))->format($metrics->snapshot(true));
        self::assertStringContainsString("app_jobs{worker=\"0\"} 4\n", $perWorker);
        self::assertStringContainsString("app_jobs{worker=\"1\"} 6\n", $perWorker);
        self::assertStringNotContainsString('app_jobs 10', $perWorker);

        $formattedViaManager = $metrics->format(new PrometheusFormatter(), false);
        self::assertSame($prometheus, $formattedViaManager);
        $metrics->destroy();
    }

    public function testBuiltInMetricNamesAreUniqueAndScopesAreCorrect(): void
    {
        $names = Metric::values();
        self::assertSame($names, array_values(array_unique($names)));

        $definitions = [];
        foreach (Metric::cases() as $case) {
            $definitions[$case->value] = $case->definition();
        }
        $defaults = new MetricManager(1, intervalMilliseconds: 0, collectRuntime: false);
        self::assertEquals($definitions, $defaults->getDefinitions());
        $defaults->destroy();

        self::assertSame(MetricScope::SERVER, $definitions['request_count']->scope);
        self::assertSame(MetricType::COUNTER, $definitions['request_count']->type);
        self::assertSame(MetricScope::WORKER, $definitions['worker_request_count']->scope);
        self::assertSame(MetricType::COUNTER, $definitions['worker_request_count']->type);
        self::assertSame(MetricScope::WORKER, $definitions['coroutine_num']->scope);
        self::assertSame(Aggregation::SUM, $definitions['coroutine_num']->aggregation);
        self::assertSame(MetricScope::WORKER, $definitions['worker_concurrency']->scope);
        self::assertSame(MetricScope::SERVER, $definitions['connection_count']->scope);
        self::assertSame(Aggregation::LAST, $definitions['connection_count']->aggregation);
        self::assertSame(MetricType::GAUGE, $definitions['connection_count']->type);
        self::assertSame(MetricScope::SERVER, $definitions['task_queue_num']->scope);
    }

    public function testJsonFormatterAndSnapshot(): void
    {
        $metrics = new MetricManager(
            1,
            ['jobs'],
            intervalMilliseconds: 0,
            collectRuntime: false,
            includeDefaultMetrics: false,
            store: new InMemoryMetricStore(),
        );
        $metrics->initialize(0);
        $metrics->set('jobs', 3);
        $snapshot = $metrics->snapshot();
        self::assertSame(3, $snapshot->metrics['jobs']);
        self::assertFalse($snapshot->includesWorkers);
        self::assertNull($snapshot->getRamUsageMb());

        $decoded = json_decode((new JsonFormatter())->format($metrics->snapshot(true)), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(3, $decoded['jobs']);
        self::assertSame(3, $decoded['workers'][0]['jobs']);
        $metrics->destroy();
    }
}
