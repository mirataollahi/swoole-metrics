<?php

declare(strict_types=1);

namespace Craftix\Swoole\Metrics;

use Craftix\Swoole\Metrics\Definition\Aggregation;
use Craftix\Swoole\Metrics\Definition\MetricDefinition;
use Craftix\Swoole\Metrics\Definition\MetricScope;
use Craftix\Swoole\Metrics\Definition\MetricType;

/** General-purpose runtime and Swoole server statistics metrics. */
enum Metric: string
{
    // Worker-local runtime/coroutine metrics.
    case COROUTINE_NUM = 'coroutine_num';
    case COROUTINE_PEEK_NUM = 'coroutine_peek_num';
    case RAM_USAGE = 'ram_usage';

    // Worker-local Swoole server stats.
    case WORKER_REQUEST_COUNT = 'worker_request_count';
    case WORKER_RESPONSE_COUNT = 'worker_response_count';
    case WORKER_DISPATCH_COUNT = 'worker_dispatch_count';
    case WORKER_CONCURRENCY = 'worker_concurrency';

    // Server-wide runtime/system metrics.
    case CPU_USAGE = 'cpu_usage';

    // Server-wide Swoole server stats.
    case START_TIME = 'start_time';
    case CONNECTION_COUNT = 'connection_count';
    case CONCURRENCY = 'concurrency';
    case ABORT_CLIENT_COUNT = 'abort_client_count';
    case ACCEPT_CLIENT_COUNT = 'accept_client_count';
    case CLOSE_CLIENT_COUNT = 'close_client_count';
    case REQUEST_COUNT = 'request_count';
    case RESPONSE_COUNT = 'response_count';
    case DISPATCH_COUNT = 'dispatch_count';
    case TOTAL_RECV_BYTES = 'total_recv_bytes';
    case TOTAL_SEND_BYTES = 'total_send_bytes';
    case PIPE_PACKET_MSG_ID = 'pipe_packet_msg_id';
    case SESSION_ROUND = 'session_round';
    case MIN_FD = 'min_fd';
    case MAX_FD = 'max_fd';
    case WORKER_NUM = 'worker_num';
    case TASK_WORKER_NUM = 'task_worker_num';
    case USER_WORKER_NUM = 'user_worker_num';
    case IDLE_WORKER_NUM = 'idle_worker_num';
    case TASK_IDLE_WORKER_NUM = 'task_idle_worker_num';
    case TASKING_NUM = 'tasking_num';
    case TASK_COUNT = 'task_count';
    case TASK_QUEUE_NUM = 'task_queue_num';
    case TASK_QUEUE_BYTES = 'task_queue_bytes';

    /**
     * Helper method to get all metric names as a simple array of strings.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $metric): string => $metric->value, self::cases());
    }

    /** Return the storage, type and aggregation definition for this metric. */
    public function definition(): MetricDefinition
    {
        $scope = match ($this) {
            self::CPU_USAGE,
            self::START_TIME,
            self::CONNECTION_COUNT,
            self::CONCURRENCY,
            self::ABORT_CLIENT_COUNT,
            self::ACCEPT_CLIENT_COUNT,
            self::CLOSE_CLIENT_COUNT,
            self::REQUEST_COUNT,
            self::RESPONSE_COUNT,
            self::DISPATCH_COUNT,
            self::TOTAL_RECV_BYTES,
            self::TOTAL_SEND_BYTES,
            self::PIPE_PACKET_MSG_ID,
            self::SESSION_ROUND,
            self::MIN_FD,
            self::MAX_FD,
            self::WORKER_NUM,
            self::TASK_WORKER_NUM,
            self::USER_WORKER_NUM,
            self::IDLE_WORKER_NUM,
            self::TASK_IDLE_WORKER_NUM,
            self::TASKING_NUM,
            self::TASK_COUNT,
            self::TASK_QUEUE_NUM,
            self::TASK_QUEUE_BYTES => MetricScope::SERVER,
            default => MetricScope::WORKER,
        };

        $type = match ($this) {
            self::ABORT_CLIENT_COUNT,
            self::ACCEPT_CLIENT_COUNT,
            self::CLOSE_CLIENT_COUNT,
            self::REQUEST_COUNT,
            self::RESPONSE_COUNT,
            self::DISPATCH_COUNT,
            self::TOTAL_RECV_BYTES,
            self::TOTAL_SEND_BYTES,
            self::WORKER_REQUEST_COUNT,
            self::WORKER_RESPONSE_COUNT,
            self::WORKER_DISPATCH_COUNT => MetricType::COUNTER,
            default => MetricType::GAUGE,
        };

        $aggregation = $scope === MetricScope::SERVER && $type === MetricType::GAUGE
            ? Aggregation::LAST
            : Aggregation::SUM;

        return new MetricDefinition(
            $this->value,
            $scope,
            $this === self::CPU_USAGE,
            $type,
            $aggregation,
        );
    }
}
