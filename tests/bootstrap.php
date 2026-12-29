<?php

declare(strict_types=1);

// Test bootstrap: autoload the package and its dev dependencies.
require_once __DIR__ . '/../vendor/autoload.php';

// Source classes are also required explicitly so the suite runs even when the
// composer autoloader is not available (e.g. a plain `php tests/...` run).
require_once __DIR__ . '/../src/Definition/Aggregation.php';
require_once __DIR__ . '/../src/Definition/MetricScope.php';
require_once __DIR__ . '/../src/Definition/MetricType.php';
require_once __DIR__ . '/../src/Definition/MetricDefinition.php';
require_once __DIR__ . '/../src/Metric.php';
require_once __DIR__ . '/../src/Store/MetricStore.php';
require_once __DIR__ . '/../src/Store/TableMetricStore.php';
require_once __DIR__ . '/../src/Store/InMemoryMetricStore.php';
require_once __DIR__ . '/../src/Snapshot/MetricsSnapshot.php';
require_once __DIR__ . '/../src/Formatter/AbstractFormatter.php';
require_once __DIR__ . '/../src/Formatter/PrometheusFormatter.php';
require_once __DIR__ . '/../src/Formatter/JsonFormatter.php';
require_once __DIR__ . '/../src/MetricManager.php';

// Optional process-local test double for environments without native Swoole.
// Never loaded together with the native swoole extension.
if (!extension_loaded('swoole') && !defined('METRICS_TEST_DOUBLE')) {
    require_once __DIR__ . '/support/double.php';
}
