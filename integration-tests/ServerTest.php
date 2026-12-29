<?php

declare(strict_types=1);

use Craftix\Swoole\Metrics\MetricManager;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ServerTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testRealSwooleHttpServerIntegration(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('ext-pcntl and ext-posix are required for the server test.');
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($socket, $error ?? 'Unable to allocate a test port.');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr(strrchr($address, ':'), 1);

        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid, 'Unable to fork test server.');

        if ($pid === 0) {
            // Child process: restore the default error handler so Swoole's
            // shutdown handler does not invoke PHPUnit's error handler at
            // process exit (which would turn shutdown notices into fatals),
            // and drop any output buffers inherited from PHPUnit so the
            // Swoole event loop is not starved.
            restore_error_handler();
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            // Child process: run a real two-worker Swoole HTTP server.
            $server = new \Swoole\Http\Server('127.0.0.1', $port, \SWOOLE_PROCESS);
            $server->set([
                'worker_num' => 2,
                'reactor_num' => 1,
                'max_request' => 0,
                'log_file' => '/dev/null',
            ]);
            $manager = new MetricManager(2, ['hits'], intervalMilliseconds: 100, server: $server);
            $server->on('WorkerStart', static function (\Swoole\Http\Server $server, int $id) use ($manager): void {
                $manager->initialize($id);
            });
            $server->on('WorkerStop', static function () use ($manager): void {
                $manager->stop();
            });
            $server->on('Request', static function (\Swoole\Http\Request $request, \Swoole\Http\Response $response) use ($manager): void {
                $manager->increment('hits');
                $manager->updateMetrics();
                $response->header('Content-Type', 'application/json');
                $response->end(json_encode($manager->getAllMetrics(true), JSON_THROW_ON_ERROR));
            });
            $server->start();
            $manager->destroy();
            exit(0);
        }

        try {
            $url = "http://127.0.0.1:$port/";
            $context = stream_context_create(['http' => ['timeout' => 1, 'header' => "Connection: close\r\n"]]);

            // Wait for the server to start accepting requests.
            $last = false;
            for ($i = 0; $i < 100; $i++) {
                $last = @file_get_contents($url, false, $context);
                if ($last !== false) {
                    break;
                }
                usleep(100000);
            }
            self::assertNotFalse($last, 'HTTP server did not start.');

            // Issue 20 more requests (21 total including the warm-up above).
            for ($i = 0; $i < 20; $i++) {
                if ($i === 19) {
                    // Allow the server-wide publisher timer (100ms) to take a global stats sample.
                    usleep(200000);
                }
                $last = file_get_contents($url, false, $context);
            }

            $data = json_decode($last, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(2, $data['worker_count']);
            self::assertSame(2, count($data['workers']));
            self::assertSame(21, $data['hits']);
            self::assertTrue($data['ram_usage'] > 0);
            self::assertTrue($data['request_count'] > 0);
            self::assertTrue($data['accept_client_count'] > 0);
            self::assertTrue($data['total_recv_bytes'] > 0);
            self::assertArrayHasKey('worker_request_count', $data);
            self::assertArrayHasKey('worker_concurrency', $data);
            self::assertArrayHasKey('coroutine_peek_num', $data);
            self::assertArrayHasKey('task_queue_num', $data);
        } finally {
            posix_kill($pid, SIGTERM);
            $stopped = false;
            for ($i = 0; $i < 100; $i++) {
                if (pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
                    $stopped = true;
                    break;
                }
                usleep(100000);
            }
            if (!$stopped) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }
}
