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
use Throwable;

/**
 * Emitted when LLM HTTP transport fails or returns a non-success status.
 *
 * Log category: `switon.llm.http.failed`
 *
 * Guidance: `$response` is set for non-success HTTP replies; transport/init failures leave it null.
 *
 * @see \Switon\Llm\Http\Client::post()
 * @see \Switon\Llm\Http\Client::stream()
 */
#[EventLevel(Severity::WARNING)]
class HttpFailed implements JsonSerializable, SenderAwareInterface
{
    public function __construct(
        public ClientInterface $sender,
        public Request         $request,
        public Throwable           $error,
        public float               $elapsed,
        public ?Response       $response = null,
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
            'stream' => $this->request->stream,
            'status_code' => $this->response?->statusCode,
            'error' => $this->error->getMessage(),
            'elapsed' => $this->elapsed,
        ];
    }
}
