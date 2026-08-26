<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit\Fixtures;

use Switon\Llm\Exception\HttpStatusException;
use Switon\Llm\Http\ClientInterface;
use Switon\Llm\Http\Response;

/** @internal Test double for {@see ClientInterface}. */
class StubHttpClient implements ClientInterface
{
    /** @var list<array{url: string, headers: array<string, string>, body: string, timeout: int}> */
    public array $posts = [];

    /** @var list<array{url: string, headers: array<string, string>, body: string, timeout: int}> */
    public array $streams = [];

    public string $responseBody = '';

    public int $responseStatusCode = 200;

    /** @var array<string, string> */
    public array $responseHeaders = [];

    /** @var list<string> */
    public array $streamLines = [];

    public function post(string $url, array $headers, string $body, int $timeout = 60): Response
    {
        $this->posts[] = compact('url', 'headers', 'body', 'timeout');
        if ($this->responseStatusCode < 200 || $this->responseStatusCode >= 300) {
            throw HttpStatusException::of('LLM HTTP request failed ({status_code}).', [
                'status_code' => $this->responseStatusCode,
                'body' => $this->responseBody,
            ]);
        }

        return new Response($this->responseStatusCode, $this->responseBody, $this->responseHeaders);
    }

    public function stream(
        string $url,
        array $headers,
        string $body,
        int $timeout,
        callable $onLine,
        ?string &$finishReason = null,
        ?callable $shouldAbort = null,
    ): void {
        $this->streams[] = compact('url', 'headers', 'body', 'timeout');

        foreach ($this->streamLines as $line) {
            if ($finishReason !== null && $finishReason !== '') {
                return;
            }

            if ($shouldAbort !== null && $shouldAbort()) {
                return;
            }

            $onLine($line);

            if ($finishReason !== null && $finishReason !== '') {
                return;
            }
        }
    }
}
