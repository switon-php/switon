<?php

declare(strict_types=1);

namespace Switon\Llm\Http;

/**
 * One LLM HTTP call. Listeners may change url, headers, and body before transport.
 */
class Request
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $url,
        public array  $headers,
        public string $body,
        public int    $timeout = 60,
        public bool   $stream = false,
    ) {
    }
}
