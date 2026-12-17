<?php declare(strict_types=1);

namespace Bref\Test\Runtime;

use PHPUnit\Framework\TestCase;

/**
 * Tests that a runtime exits when Lambda announces the shutdown of the execution environment.
 *
 * The runtime is a process of its own, as on Lambda, talking to an API that behaves like Lambda's:
 * it hands out one invocation, then keeps the runtime and its extension waiting.
 *
 * @requires extension pcntl
 */
class ShutdownTest extends TestCase
{
    private const API = '127.0.0.1:8127';

    private string $log;
    /** @var resource|null */
    private $api = null;
    /** @var resource|null */
    private $runtime = null;
    /** @var resource|null */
    private $runtimeOutput = null;
    /** @var resource|null */
    private $runtimeErrors = null;

    protected function setUp(): void
    {
        $this->log = tempnam(sys_get_temp_dir(), 'bref_shutdown_');
    }

    protected function tearDown(): void
    {
        foreach ([$this->runtime, $this->api] as $process) {
            if ($process !== null && proc_get_status($process)['running']) {
                proc_terminate($process, SIGKILL);
                proc_close($process);
            }
        }
        $this->runtime = $this->api = null;
        @unlink($this->log);
    }

    public function test a runtime exits when Lambda announces the shutdown()
    {
        $this->startApi();
        $this->startRuntime();
        $this->waitFor('the runtime to wait for its second invocation', fn () => $this->requestsTo('/2018-06-01/runtime/invocation/next') === 2);

        // What Lambda sends the runtime before it ends the execution environment
        proc_terminate($this->runtime, SIGTERM);
        $status = $this->waitForExit();

        // Lambda gives 500 ms; the runtime needs one step of its wait
        $this->assertLessThan(0.4, $status['seconds']);
        $this->assertSame(0, $status['exitcode']);
        // The exit went through PHP's shutdown: that is where an application closes what it holds open
        $this->assertSame("handled an invocation\nshutdown function ran\n", stream_get_contents($this->runtimeOutput));
    }

    public function test the bootstrap waits for a replacement worker before exiting()
    {
        // Run the packaged script with a stand-in for /opt/bref/bootstrap.php. The first worker
        // exits normally. The second signals its parent and checks it is still alive during cleanup.
        $script = <<<'SH'
            unset BREF_RUNTIME_RESTARTED
            php() {
                if [ -z "$BREF_RUNTIME_RESTARTED" ]; then
                    echo first
                    return 0
                fi
                sh -c 'kill -TERM "$1"; sleep 0.05; kill -0 "$1" && echo "finished $BREF_RUNTIME_RESTARTED"' worker "$$"
            }
            . "$1"
            SH;
        $this->runtime = proc_open(
            ['/bin/sh', '-c', $script, 'test', __DIR__ . '/../../src/FunctionRuntime/bootstrap'],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );

        $this->assertSame(0, $this->waitForExit()['exitcode']);
        $this->assertSame("first\nfinished 1\n", stream_get_contents($pipes[1]));
    }

    public function test a runtime registers an extension to be told about the shutdown()
    {
        $this->startApi();
        $this->startRuntime();
        $this->waitFor('the runtime to wait for its second invocation', fn () => $this->requestsTo('/2018-06-01/runtime/invocation/next') === 2);

        $requests = $this->requests();
        // Lambda only announces a shutdown to a runtime that has an extension
        $this->assertSame([
            'method' => 'POST',
            'path' => '/2020-01-01/extension/register',
            'extensionName' => 'bref',
            'extensionId' => null,
            'body' => '{"events":[]}',
        ], $requests[0]);
        // The extension asks for its next event: Lambda's initialization waits for that
        $nextEvents = array_values(array_filter($requests, fn (array $request) => $request['path'] === '/2020-01-01/extension/event/next'));
        $this->assertCount(1, $nextEvents);
        $this->assertSame('the-extension-id', $nextEvents[0]['extensionId']);
        // The invocation itself went as ever
        $responses = array_values(array_filter($requests, fn (array $request) => $request['path'] === '/2018-06-01/runtime/invocation/1/response'));
        $this->assertSame(['{"handled":{"hello":"world"}}'], array_column($responses, 'body'));
    }

    public function test a failed wait for the next invocation is still an error()
    {
        $this->startApi();
        $this->startRuntime();
        $this->waitFor('the runtime to wait for its second invocation', fn () => $this->requestsTo('/2018-06-01/runtime/invocation/next') === 2);

        proc_terminate($this->api, SIGKILL);
        $status = $this->waitForExit();

        $this->assertSame(3, $status['exitcode']);
        $this->assertStringContainsString('Failed to fetch next Lambda invocation: ', stream_get_contents($this->runtimeOutput));
    }

    public function test a process that replaces the registered one exits on shutdown too()
    {
        // BREF_LOOP_MAX: the process that registered the extension is gone, this one takes over
        $this->startApi('initialized');
        $this->startRuntime(restarted: true);
        $this->waitFor('the runtime to wait for its second invocation', fn () => $this->requestsTo('/2018-06-01/runtime/invocation/next') === 2);
        $this->assertSame(0, $this->requestsTo('/2020-01-01/extension/register'));
        $this->assertSame(0, $this->requestsTo('/2020-01-01/extension/event/next'));

        proc_terminate($this->runtime, SIGTERM);
        $status = $this->waitForExit();

        $this->assertSame(0, $status['exitcode']);
        $this->assertSame("handled an invocation\nshutdown function ran\n", stream_get_contents($this->runtimeOutput));
    }

    public function test an older bootstrap can restart PHP without a warning()
    {
        $this->startApi('initialized');
        $this->startRuntime();
        $this->waitFor('the next invocation', fn () => $this->requestsTo('/2018-06-01/runtime/invocation/next') === 2);
        $this->assertSame(1, $this->requestsTo('/2020-01-01/extension/register'));
        $this->assertSame(0, $this->requestsTo('/2020-01-01/extension/event/next'));

        proc_terminate($this->runtime, SIGTERM);
        $this->assertSame(0, $this->waitForExit()['exitcode']);
        $this->assertSame('', stream_get_contents($this->runtimeErrors));
        $this->assertSame("handled an invocation\nshutdown function ran\n", stream_get_contents($this->runtimeOutput));
    }

    public function test a registration failure is logged and the invocation still runs()
    {
        $this->startApi('unavailable');
        $this->startRuntime();
        $this->waitFor('the next invocation', fn () => $this->requestsTo('/2018-06-01/runtime/invocation/next') === 2);
        $this->assertSame(0, $this->requestsTo('/2020-01-01/extension/event/next'));

        proc_terminate($this->runtime, SIGTERM);
        $this->assertSame(0, $this->waitForExit()['exitcode']);
        $this->assertStringContainsString('failed to register the shutdown extension (HTTP 400)', stream_get_contents($this->runtimeErrors));
        $this->assertSame("handled an invocation\nshutdown function ran\n", stream_get_contents($this->runtimeOutput));
    }

    private function startApi(string $registration = ''): void
    {
        $this->api = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/shutdown/api.php', '8127', $this->log, $registration],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->waitFor('the API to listen', function () {
            $socket = @fsockopen('127.0.0.1', 8127, timeout: 0.1);

            return $socket !== false && fclose($socket);
        });
    }

    private function startRuntime(bool $restarted = false): void
    {
        $this->runtime = proc_open(
            [PHP_BINARY, '-d', 'error_log=', __DIR__ . '/Fixtures/shutdown/runtime.php', self::API],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            null,
            ['BREF_RUNTIME_RESTARTED' => $restarted ? '1' : '0', 'BREF_PING_DISABLE' => '1'] + getenv(),
        );
        $this->runtimeOutput = $pipes[1];
        $this->runtimeErrors = $pipes[2];
    }

    /**
     * @return array{exitcode: int, seconds: float}
     */
    private function waitForExit(): array
    {
        $start = microtime(true);
        // Before PHP 8.3, only the first status read after exit gives the real exit code.
        $exitCode = -1;
        $this->waitFor('the runtime to exit', function () use (&$exitCode): bool {
            $status = proc_get_status($this->runtime);
            $exitCode = $status['exitcode'];

            return ! $status['running'];
        });

        return ['exitcode' => $exitCode, 'seconds' => microtime(true) - $start];
    }

    private function waitFor(string $what, callable $happened): void
    {
        $deadline = microtime(true) + 10;
        while (! $happened()) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for $what");
            }
            usleep(5000);
        }
    }

    /**
     * @return list<array{method: string, path: string, extensionName: ?string, extensionId: ?string, body: string}>
     */
    private function requests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->log)));

        return array_map(fn (string $line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), array_values($lines));
    }

    private function requestsTo(string $path): int
    {
        return count(array_filter($this->requests(), fn (array $request) => $request['path'] === $path));
    }
}
