<?php

declare(strict_types=1);

namespace Switon\Llm\Event;

use JsonSerializable;
use Switon\Core\SenderAwareInterface;
use Switon\Eventing\Attribute\EventLevel;
use Switon\Eventing\Severity;
use Switon\Llm\Http\ClientInterface;
use Switon\Llm\Http\Request;
use Switon\Llm\Http\Response;

/**
 * Emitted after a successful LLM HTTP response.
 *
 * Log category: `switon.llm.http.requested`
 *
 * @see \Switon\Llm\Http\Client::post()
 * @see \Switon\Llm\Http\Client::stream()
 * @see \Switon\Llm\Event\HttpRequesting
 */
#[EventLevel(Severity::DEBUG)]
class HttpRequested implements JsonSerializable, SenderAwareInterface
{
    public function __construct(
        public ClientInterface $sender,
        public Request         $request,
        public Response        $response,
        public float               $elapsed,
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
            'status_code' => $this->response->statusCode,
            'stream' => $this->request->stream,
            'elapsed' => $this->elapsed,
        ];
    }
}
