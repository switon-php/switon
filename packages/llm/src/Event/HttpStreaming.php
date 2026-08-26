<?php

declare(strict_types=1);

namespace Switon\Llm\Event;

use JsonSerializable;
use Switon\Core\SenderAwareInterface;
use Switon\Eventing\Attribute\EventLevel;
use Switon\Eventing\Severity;
use Switon\Llm\Http\ClientInterface;
use Switon\Llm\Http\Request;

/**
 * Emitted for each complete SSE line during streaming HTTP.
 *
 * Log category: `switon.llm.http.streaming`
 *
 * @see \Switon\Llm\Http\Client::stream()
 */
#[EventLevel(Severity::DEBUG)]
class HttpStreaming implements JsonSerializable, SenderAwareInterface
{
    public function __construct(
        public ClientInterface $sender,
        public Request         $request,
        public string              $line,
    ) {
    }

    public function getSender(): ClientInterface
    {
        return $this->sender;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'url' => $this->request->url,
            'line_length' => strlen($this->line),
        ];
    }
}
