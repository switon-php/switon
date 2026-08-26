<?php

declare(strict_types=1);

namespace Switon\Llm\Http;

use Psr\EventDispatcher\EventDispatcherInterface;
use Switon\Core\Attribute\Autowired;
use Switon\Core\ClockInterface;
use Switon\Llm\Event\HttpFailed;
use Switon\Llm\Event\HttpRequested;
use Switon\Llm\Event\HttpRequesting;
use Switon\Llm\Event\HttpStreaming;
use Switon\Llm\Exception\HttpStatusException;
use Switon\Llm\Exception\HttpTransportException;
use Switon\Sync\CancellableCall;
use Throwable;

use function error_clear_last;
use function error_get_last;
use function explode;
use function fclose;
use function fopen;
use function fread;
use function implode;
use function is_array;
use function is_resource;
use function is_string;
use function json_decode;
use function parse_url;
use function preg_match;
use function rtrim;
use function str_contains;
use function stream_context_create;
use function stream_get_meta_data;
use function stream_set_timeout;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;
use function trim;

/**
 * HTTP client for LLM requests. Posts and streams open with fopen.
 *
 * A stream that can be cancelled opens through {@see CancellableCall::invoke()}. The caller
 * returns when fopen returns or cancel is set. The callback closes the socket
 * before it returns when cancel wins. After the headers, the body stream stays
 * blocking, and a quiet read returns after {@see self::STREAM_WATCH_MS} milliseconds
 * so cancel and the idle cap can be checked. The socket is closed when that read
 * has returned.
 *
 * @see \Switon\Llm\Http\ClientInterface
 */
class Client implements ClientInterface
{
    /** Quiet body reads return at this interval so cancel and the idle cap can be checked. */
    protected const int STREAM_WATCH_MS = 10;

    /** Cap on one socket read. Streaming delivers lines as they arrive, so the cap stays small. */
    protected const int STREAM_READ_BYTES = 128;

    #[Autowired] protected EventDispatcherInterface $eventDispatcher;
    #[Autowired] protected ClockInterface $clock;

    /**
     * @param array<string, string> $headers
     */
    public function post(string $url, array $headers, string $body, int $timeout = 60): Response
    {
        $started = $this->clock->microtime();
        $request = new Request($url, $headers, $body, $timeout, stream: false);
        $this->eventDispatcher->dispatch(new HttpRequesting($this, $request));
        $responseHeaders = [];

        $socket = null;
        $statusCode = 0;
        $responseBody = '';

        try {
            $deadline = (float) max(1, $request->timeout);
            [$socket, $statusCode, $responseHeaders] = $this->openHttpStream($request, $deadline);
            $responseBody = $this->readEntireBody($socket, $this->clock->microtime() + $deadline);
        } catch (Throwable $e) {
            $this->eventDispatcher->dispatch(new HttpFailed(
                $this,
                $request,
                $e,
                $this->clock->elapsed($started),
            ));

            throw $e;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }

        $elapsed = $this->clock->elapsed($started);
        $response = new Response($statusCode, $responseBody, $responseHeaders);

        if ($statusCode < 200 || $statusCode >= 300) {
            $error = HttpStatusException::of(
                'LLM HTTP request failed ({status_code}).',
                ['status_code' => $statusCode, 'body' => $response->body,],
            );
            $this->eventDispatcher->dispatch(new HttpFailed(
                $this,
                $request,
                $error,
                $elapsed,
                $response,
            ));

            throw $error;
        }

        $this->eventDispatcher->dispatch(new HttpRequested(
            $this,
            $request,
            $response,
            $elapsed,
        ));

        return $response;
    }

    /**
     * @param array<string, string> $headers
     */
    public function stream(
        string $url,
        array $headers,
        string $body,
        int $timeout,
        callable $onLine,
        ?string &$finishReason = null,
        ?callable $shouldAbort = null,
    ): void {
        $started = $this->clock->microtime();
        $request = new Request($url, $headers, $body, $timeout, stream: true);
        $this->eventDispatcher->dispatch(new HttpRequesting($this, $request));

        $buffer = '';
        $responseHeaders = [];
        /** @var list<string> $streamLines */
        $streamLines = [];
        $socket = null;
        $statusCode = 0;
        $stopped = false;

        try {
            $idleSeconds = (float) max(1, $request->timeout);
            [$socket, $statusCode, $responseHeaders, $stopped] = $this->openHttpStream(
                $request,
                $idleSeconds,
                $shouldAbort,
            );
            if (!$stopped) {
                $lastByteAt = $this->clock->microtime();
                while (true) {
                    $read = fread($socket, self::STREAM_READ_BYTES);
                    $timedOut = (stream_get_meta_data($socket)['timed_out'] ?? false) === true;
                    // A hooked read can return bytes and still report timed_out. Those bytes are the event.
                    if (!is_string($read) || $read === '') {
                        if ($timedOut) {
                            if ($this->shouldStopStream($finishReason, $shouldAbort)) {
                                $stopped = true;
                                break;
                            }
                            if ($this->clock->microtime() - $lastByteAt > $idleSeconds) {
                                HttpTransportException::raise('LLM HTTP stream idle timeout.');
                            }
                            continue;
                        }
                        break;
                    }
                    $lastByteAt = $this->clock->microtime();
                    $buffer .= $read;
                    while (($position = strpos($buffer, "\n")) !== false) {
                        $line = rtrim(substr($buffer, 0, $position), "\r");
                        $buffer = substr($buffer, $position + 1);
                        $streamLines[] = $line;
                        $this->eventDispatcher->dispatch(new HttpStreaming($this, $request, $line));
                        $onLine($line);
                        if ($this->shouldStopStream($finishReason, $shouldAbort)) {
                            $stopped = true;
                            break 2;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $this->eventDispatcher->dispatch(new HttpFailed(
                $this,
                $request,
                $e,
                $this->clock->elapsed($started),
            ));

            throw $e;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }

        if ($stopped) {
            $elapsed = $this->clock->elapsed($started);
            $response = new Response(200, '', $responseHeaders);
            $this->eventDispatcher->dispatch(new HttpRequested(
                $this,
                $request,
                $response,
                $elapsed,
            ));

            return;
        }

        if ($buffer !== '') {
            $line = rtrim($buffer, "\r");
            $streamLines[] = $line;
            $this->eventDispatcher->dispatch(new HttpStreaming($this, $request, $line));
            $onLine($line);
        }

        $elapsed = $this->clock->elapsed($started);
        $errorBody = $this->extractStreamErrorDetail($streamLines);
        if ($errorBody === '' && $buffer !== '') {
            $errorBody = trim($buffer);
        }
        $response = new Response($statusCode, $errorBody, $responseHeaders);

        if ($statusCode < 200 || $statusCode >= 300) {
            $error = HttpStatusException::of('LLM HTTP streaming request failed.', [
                'status_code' => $statusCode,
                'body' => $errorBody,
            ]);
            $this->eventDispatcher->dispatch(new HttpFailed(
                $this,
                $request,
                $error,
                $elapsed,
                $response,
            ));

            throw $error;
        }

        $this->eventDispatcher->dispatch(new HttpRequested(
            $this,
            $request,
            $response,
            $elapsed,
        ));
    }

    /**
     * @phpstan-impure Finish reason / abort state can change between calls (by-ref + callback).
     */
    protected function shouldStopStream(?string $finishReason, ?callable $shouldAbort): bool
    {
        // Empty string is "not finished" (some OpenAI-compat relays); only real reasons abort.
        if ($finishReason !== null && $finishReason !== '') {
            return true;
        }

        return $shouldAbort !== null && $shouldAbort();
    }

    /**
     * @param null|callable(): bool $shouldAbort
     *
     * @return array{0: ?resource, 1: int, 2: array<string, string>, 3: bool}
     */
    protected function openHttpStream(Request $request, float $deadlineSeconds, ?callable $shouldAbort = null): array
    {
        $parts = parse_url($request->url);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            HttpTransportException::raise('LLM HTTP stream failed to open.', ['error' => 'invalid url']);
        }

        $seen = [];
        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
            $seen[strtolower((string) $name)] = true;
        }
        if (!isset($seen['connection'])) {
            $headerLines[] = 'Connection: close';
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => $headerLines,
                'content' => $request->body,
                'protocol_version' => 1.1,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => $deadlineSeconds,
            ],
        ]);
        $socket = CancellableCall::invoke(function (CancellableCall $call) use ($request, $context) {
            error_clear_last();
            $opened = @fopen($request->url, 'rb', false, $context);
            if ($call->cancelled) {
                if (is_resource($opened)) {
                    fclose($opened);
                }

                return null;
            }
            if ($opened === false) {
                $error = error_get_last()['message'] ?? '';
                HttpTransportException::raise('LLM HTTP stream failed to open.', ['error' => $error]);
            }

            return $opened;
        }, $shouldAbort);
        if ($socket === null) {
            return [null, 0, [], true];
        }

        $wrapper = stream_get_meta_data($socket)['wrapper_data'] ?? null;
        if (!is_array($wrapper)) {
            fclose($socket);
            HttpTransportException::raise('LLM HTTP stream failed to open.');
        }
        [$statusCode, $responseHeaders] = $this->parseStatusHead(implode("\r\n", $wrapper));
        $watch = self::STREAM_WATCH_MS / 1000;
        stream_set_timeout($socket, (int) $watch, (int) round(($watch - (int) $watch) * 1000000));
        $stopped = $shouldAbort !== null && $shouldAbort();

        return [$socket, $statusCode, $responseHeaders, $stopped];
    }

    /**
     * @param resource $socket
     */
    protected function readEntireBody($socket, float $deadlineAt): string
    {
        $body = '';
        while (true) {
            $read = fread($socket, self::STREAM_READ_BYTES);
            $timedOut = (stream_get_meta_data($socket)['timed_out'] ?? false) === true;
            if (is_string($read) && $read !== '') {
                $body .= $read;
                continue;
            }
            if ($timedOut) {
                if ($this->clock->microtime() >= $deadlineAt) {
                    HttpTransportException::raise('LLM HTTP request failed to read.');
                }
                continue;
            }

            return $body;
        }
    }

    /**
     * @return array{0: int, 1: array<string, string>}
     */
    protected function parseStatusHead(string $head): array
    {
        $status = 0;
        $headers = [];
        foreach (preg_split("/\r\n/", $head) ?: [] as $line) {
            if (!is_string($line) || $line === '') {
                continue;
            }
            if (preg_match('#^HTTP/\d+(?:\.\d+)?\s+(\d+)#', $line, $matches) === 1) {
                $status = (int) $matches[1];
                $headers = [];
                continue;
            }
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            if ($name === '') {
                continue;
            }
            $headers[$name] = trim($value);
        }

        return [$status, $headers];
    }

    /**
     * @param list<string> $streamLines
     */
    protected function extractStreamErrorDetail(array $streamLines): string
    {
        $detail = '';
        foreach ($streamLines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, 'data:')) {
                $line = trim(substr($line, 5));
            }

            if ($line === '' || $line === '[DONE]' || !str_starts_with($line, '{')) {
                continue;
            }

            $payload = json_decode($line, true);
            if (!is_array($payload)) {
                continue;
            }

            // Anthropic: {"type":"error","error":{...}} · OpenAI/Ollama: {"error":{"message":"..."}}
            $error = $payload['error'] ?? null;
            $message = '';
            if (is_string($error)) {
                $message = trim($error);
            } elseif (is_array($error)) {
                $message = is_string($error['message'] ?? null) ? trim($error['message']) : '';
            }

            if ($message !== '') {
                $detail = $message;
            }
        }

        return $detail;
    }
}
