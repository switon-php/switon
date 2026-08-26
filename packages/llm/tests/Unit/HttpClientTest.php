<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switon\Eventing\ListenerProviderInterface;
use Switon\Llm\Event\HttpFailed;
use Switon\Llm\Event\HttpRequested;
use Switon\Llm\Event\HttpRequesting;
use Switon\Llm\Event\HttpStreaming;
use Switon\Llm\Exception\HttpStatusException;
use Switon\Llm\Exception\HttpTransportException;
use Switon\Llm\Http\Client;
use Switon\Llm\Tests\TestCase;
use Switon\Testing\EventDispatcher as TestEventDispatcher;
use Swoole\Coroutine;
use Swoole\Runtime;

#[CoversClass(Client::class)]
class HttpClientTest extends TestCase
{
    /** @var list<resource> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        $this->servers = [];

        parent::tearDown();
    }
    public function testPostDispatchesHttpLifecycleEvents(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Request-Id: req-123\r\nConnection: close\r\n\r\n{\"ok\":true}",
        );
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        $response = $httpClient->post($url, ['Authorization' => 'Bearer x'], '{}');

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('{"ok":true}', $response->body);
        $this->assertSame('application/json', $response->headers['content-type']);
        $this->assertSame('req-123', $response->headers['x-request-id']);

        $requesting = $dispatcher->getEventsByClass(HttpRequesting::class);
        $this->assertCount(1, $requesting);
        $this->assertSame($url, $requesting[0]->request->url);
        $this->assertFalse($requesting[0]->request->stream);

        $requested = $dispatcher->getEventsByClass(HttpRequested::class);
        $this->assertCount(1, $requested);
        $this->assertSame(200, $requested[0]->response->statusCode);
        $this->assertSame('{"ok":true}', $requested[0]->response->body);
        $this->assertSame('req-123', $requested[0]->response->headers['x-request-id']);
    }

    public function testPostHttpRequestingMutationIsObserved(): void
    {
        $url = $this->httpUrl("HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nok");
        $dispatcher = $this->eventDispatcher();
        $httpClient = $this->make(Client::class);

        $this->container->get(ListenerProviderInterface::class)->on(
            null,
            static function (HttpRequesting $event) use ($url): void {
                $event->request->url = $url;
                $event->request->headers['Authorization'] = 'Bearer mutated';
            },
        );

        $httpClient->post('http://127.0.0.1:1/', ['Authorization' => 'Bearer original'], '{}');

        $requested = $dispatcher->getEventsByClass(HttpRequested::class);
        $this->assertSame($url, $requested[0]->request->url);
        $this->assertSame('Bearer mutated', $requested[0]->request->headers['Authorization']);
    }

    public function testPostDispatchesHttpFailedOnErrorStatus(): void
    {
        $url = $this->httpUrl("HTTP/1.1 502 Bad Gateway\r\nConnection: close\r\n\r\nbad gateway");
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->post($url, [], '{}');
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(502, $e->getStatusCode());
            $this->assertSame('bad gateway', $e->getResponseBody());
        }

        $failed = $dispatcher->getEventsByClass(HttpFailed::class);
        $this->assertCount(1, $failed);
        $this->assertSame(502, $failed[0]->response?->statusCode);
        $this->assertSame('bad gateway', $failed[0]->response?->body);
        $this->assertCount(0, $dispatcher->getEventsByClass(HttpRequested::class));
    }

    public function testPostDispatchesHttpFailedOnNon2xxRedirect(): void
    {
        $url = $this->httpUrl("HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1/next\r\nConnection: close\r\n\r\n");
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->post($url, [], '{}');
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(302, $e->getStatusCode());
        }

        $this->assertCount(1, $dispatcher->getEventsByClass(HttpFailed::class));
        $this->assertCount(0, $dispatcher->getEventsByClass(HttpRequested::class));
    }

    public function testPostDispatchesHttpFailedWhenTheConnectionFails(): void
    {
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->post('http://127.0.0.1:1/', [], '{}', 1);
            $this->fail('Expected HttpTransportException.');
        } catch (HttpTransportException $e) {
            $this->assertSame('LLM HTTP stream failed to open.', $e->getMessage());
        }

        $failed = $dispatcher->getEventsByClass(HttpFailed::class);
        $this->assertCount(1, $failed);
        $this->assertNull($failed[0]->response);
        $this->assertSame('LLM HTTP stream failed to open.', $failed[0]->error->getMessage());
    }

    public function testPostDispatchesHttpFailedWhenTheHostRefuses(): void
    {
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->post('http://127.0.0.1:1/', [], '{}', 1);
            $this->fail('Expected HttpTransportException.');
        } catch (HttpTransportException $e) {
            $this->assertSame('LLM HTTP stream failed to open.', $e->getMessage());
        }

        $failed = $dispatcher->getEventsByClass(HttpFailed::class);
        $this->assertCount(1, $failed);
        $this->assertNull($failed[0]->response);
        $this->assertSame('LLM HTTP stream failed to open.', $failed[0]->error->getMessage());
    }

    public function testStreamDispatchesHttpStreamingAndRequested(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nX-Request-Id: stream-1\r\nConnection: close\r\n\r\ndata: hello\ndata: [DONE]\n",
        );
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();
        $lines = [];

        $httpClient->stream($url, [], '{}', 60, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(['data: hello', 'data: [DONE]'], $lines);

        $streaming = $dispatcher->getEventsByClass(HttpStreaming::class);
        $this->assertCount(2, $streaming);
        $this->assertSame('data: hello', $streaming[0]->line);

        $requested = $dispatcher->getEventsByClass(HttpRequested::class);
        $this->assertCount(1, $requested);
        $this->assertTrue($requested[0]->request->stream);
        $this->assertSame(200, $requested[0]->response->statusCode);
        $this->assertSame('', $requested[0]->response->body);
        $this->assertSame('text/event-stream', $requested[0]->response->headers['content-type']);
        $this->assertSame('stream-1', $requested[0]->response->headers['x-request-id']);
    }

    public function testStreamIdleTimeoutAbortsWhenNoBytesArrive(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: one\n",
            3,
        );
        $httpClient = $this->make(Client::class);
        $lines = [];

        try {
            $httpClient->stream($url, [], '{}', 1, static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
            $this->fail('Expected HttpTransportException on idle stall.');
        } catch (HttpTransportException) {
        }

        $this->assertSame(['data: one'], $lines);
        $this->assertCount(1, $this->eventDispatcher()->getEventsByClass(HttpFailed::class));
    }

    public function testStreamKeepsBytesThatArriveOnATimedOutRead(): void
    {
        $url = $this->dripUrl(["data: one\n", "data: two\n", "data: three\n"]);
        $httpClient = $this->make(Client::class);
        $lines = [];
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags(SWOOLE_HOOK_ALL);

        try {
            Coroutine\run(static function () use ($httpClient, $url, &$lines): void {
                $httpClient->stream($url, ['Content-Type' => 'application/json'], '{}', 5, static function (string $line) use (&$lines): void {
                    $lines[] = $line;
                });
            });
        } finally {
            Runtime::setHookFlags($flags);
        }

        $this->assertSame(['data: one', 'data: two', 'data: three'], $lines);
    }

    public function testStreamKeepsGoingWhenBytesArriveSlowlyWithinIdleWindow(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: one\ndata: two\ndata: [DONE]\n",
        );
        $httpClient = $this->make(Client::class);
        $lines = [];

        $httpClient->stream($url, [], '{}', 60, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(['data: one', 'data: two', 'data: [DONE]'], $lines);
    }

    public function testStreamDispatchesHttpFailedWhenTheHostRefuses(): void
    {
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->stream('http://127.0.0.1:1/', [], '{}', 1, static function (string $line): void {
            });
            $this->fail('Expected HttpTransportException.');
        } catch (HttpTransportException $e) {
            $this->assertSame('LLM HTTP stream failed to open.', $e->getMessage());
        }

        $failed = $dispatcher->getEventsByClass(HttpFailed::class);
        $this->assertCount(1, $failed);
        $this->assertNull($failed[0]->response);
        $this->assertSame('LLM HTTP stream failed to open.', $failed[0]->error->getMessage());
    }

    public function testStreamAbortWhileWaitingForHeaders(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: late\n",
            delay: 2,
        );
        $httpClient = $this->make(Client::class);
        $lines = [];
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags(SWOOLE_HOOK_ALL);
        $elapsed = 0.0;

        try {
            Coroutine\run(static function () use ($httpClient, $url, &$lines, &$elapsed): void {
                $abort = false;
                Coroutine::create(static function () use (&$abort): void {
                    usleep(50000);
                    $abort = true;
                });
                $started = microtime(true);
                $httpClient->stream(
                    $url,
                    ['Content-Type' => 'application/json'],
                    '{}',
                    30,
                    static function (string $line) use (&$lines): void {
                        $lines[] = $line;
                    },
                    shouldAbort: static function () use (&$abort): bool {
                        return $abort;
                    },
                );
                $elapsed = microtime(true) - $started;
            });
        } finally {
            Runtime::setHookFlags($flags);
        }

        $this->assertLessThan(0.5, $elapsed);
        $this->assertSame([], $lines);
    }

    public function testStreamAbortWhileBodyIsQuiet(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n",
            hang: 2,
        );
        $httpClient = $this->make(Client::class);
        $lines = [];
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags(SWOOLE_HOOK_ALL);
        $started = microtime(true);

        try {
            Coroutine\run(static function () use ($httpClient, $url, &$lines): void {
                $httpClient->stream(
                    $url,
                    ['Content-Type' => 'application/json'],
                    '{}',
                    30,
                    static function (string $line) use (&$lines): void {
                        $lines[] = $line;
                    },
                    shouldAbort: static fn (): bool => true,
                );
            });
        } finally {
            Runtime::setHookFlags($flags);
        }

        $this->assertLessThan(0.5, microtime(true) - $started);
        $this->assertSame([], $lines);
    }

    public function testStreamShouldAbortStopsEarly(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: one\ndata: two\ndata: three\n",
            3,
        );
        $httpClient = $this->make(Client::class);
        $lines = [];
        $stop = false;

        $httpClient->stream($url, [], '{}', 60, static function (string $line) use (&$lines, &$stop): void {
            $lines[] = $line;
            $stop = true;
        }, shouldAbort: static function () use (&$stop): bool {
            return $stop;
        });

        $this->assertSame(['data: one'], $lines);

        $dispatcher = $this->eventDispatcher();
        $requested = $dispatcher->getEventsByClass(HttpRequested::class);
        $this->assertCount(1, $requested);
        $this->assertSame(200, $requested[0]->response->statusCode);
        $this->assertSame('', $requested[0]->response->body);
    }

    public function testStreamFinishReasonStopsEarly(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: one\ndata: two\ndata: three\n",
        );
        $httpClient = $this->make(Client::class);
        $lines = [];
        $finishReason = null;

        $httpClient->stream($url, [], '{}', 60, static function (string $line) use (&$lines, &$finishReason): void {
            $lines[] = $line;
            if ($line === 'data: one') {
                $finishReason = 'stop';
            }
        }, $finishReason);

        $this->assertSame(['data: one'], $lines);
    }

    public function testStreamHttpFailedIncludesProviderErrorDetail(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
            . '{"type":"error","error":{"type":"invalid_request_error","message":"tool call result does not follow tool call (2013)"}}' . "\n",
        );
        $httpClient = $this->make(Client::class);

        try {
            $httpClient->stream($url, [], '{}', 60, static function (string $line): void {
            });
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertStringContainsString('tool call result does not follow tool call', $e->getResponseBody());
        }
    }

    public function testStreamHttpFailedIncludesSseFramedProviderErrorDetail(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 400 Bad Request\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n"
            . 'data: {"type":"error","error":{"type":"invalid_request_error","message":"sse framed provider error"}}' . "\n",
        );
        $httpClient = $this->make(Client::class);

        try {
            $httpClient->stream($url, [], '{}', 60, static function (string $line): void {
            });
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertStringContainsString('sse framed provider error', $e->getResponseBody());
        }
    }

    public function testStreamHttpFailedIncludesOpenAiStyleErrorWithoutTypeField(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 404 Not Found\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
            . '{"error":{"message":"model \'qwen2.5-coder:7b\' not found","type":"not_found_error","param":null,"code":null}}' . "\n",
        );
        $httpClient = $this->make(Client::class);

        try {
            $httpClient->stream($url, [], '{}', 60, static function (string $line): void {
            });
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(404, $e->getStatusCode());
            $this->assertStringContainsString("model 'qwen2.5-coder:7b' not found", $e->getResponseBody());
            $this->assertStringContainsString("model 'qwen2.5-coder:7b' not found", $e->interruptMessage());
        }
    }

    private function httpUrl(string $raw, int $hang = 0, int $delay = 0): string
    {
        $dir = sys_get_temp_dir() . '/swit-llm-http-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $bodyFile = $dir . '/body';
        file_put_contents($bodyFile, $raw);
        $script = $dir . '/serve.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1], stream_socket_get_name($listen, false));
$conn = stream_socket_accept($listen, 5);
$buf = '';
while ($conn && !str_contains($buf, "\r\n\r\n")) {
    $piece = fread($conn, 8192);
    if ($piece === false || $piece === '') {
        break;
    }
    $buf .= $piece;
}
if ((int) ($argv[4] ?? 0) > 0) {
    sleep((int) $argv[4]);
}
fwrite($conn, (string) file_get_contents($argv[2]));
if ((int) $argv[3] > 0) {
    sleep((int) $argv[3]);
}
fclose($conn);
PHP);
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, $script, $addrFile, $bodyFile, (string) $hang, (string) $delay],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($server === false) {
            $this->fail('HTTP test server did not start.');
        }
        $this->servers[] = $server;
        $deadline = microtime(true) + 2;
        while (!is_file($addrFile) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return 'http://' . trim((string) file_get_contents($addrFile)) . '/v1/chat/completions';
    }

    /**
     * @param list<string> $lines
     */
    private function dripUrl(array $lines): string
    {
        $dir = sys_get_temp_dir() . '/swit-llm-http-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $bodyFile = $dir . '/body';
        file_put_contents($bodyFile, implode('', $lines));
        $script = $dir . '/serve.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1], stream_socket_get_name($listen, false));
$conn = stream_socket_accept($listen, 5);
$buf = '';
while ($conn && !str_contains($buf, "\r\n\r\n")) {
    $piece = fread($conn, 8192);
    if ($piece === false || $piece === '') {
        break;
    }
    $buf .= $piece;
}
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
foreach (explode("\n", (string) file_get_contents($argv[2])) as $line) {
    if ($line === '') {
        continue;
    }
    $piece = $line . "\n";
    fwrite($conn, dechex(strlen($piece)) . "\r\n" . $piece . "\r\n");
    usleep(250000);
}
fwrite($conn, "0\r\n\r\n");
fclose($conn);
PHP);
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, $script, $addrFile, $bodyFile],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($server === false) {
            $this->fail('HTTP test server did not start.');
        }
        $this->servers[] = $server;
        $deadline = microtime(true) + 2;
        while (!is_file($addrFile) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return 'http://' . trim((string) file_get_contents($addrFile)) . '/v1/messages';
    }

    protected function eventDispatcher(): TestEventDispatcher
    {
        $dispatcher = $this->container->get(EventDispatcherInterface::class);
        $this->assertInstanceOf(TestEventDispatcher::class, $dispatcher);

        return $dispatcher;
    }
}
