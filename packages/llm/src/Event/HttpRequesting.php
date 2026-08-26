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
 * Before an LLM HTTP request.
 *
 * Log category: `switon.llm.http.requesting`
 *
 * Guidance: Listeners may mutate {@see Request} url/headers/body before transport.
 *
 * @see \Switon\Llm\Http\Client::post()
 * @see \Switon\Llm\Http\Client::stream()
 * @see HttpRequested
 */
#[EventLevel(Severity::DEBUG)]
class HttpRequesting implements JsonSerializable, SenderAwareInterface
{
    public function __construct(
        public ClientInterface $sender,
        public Request         $request,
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
            'timeout' => $this->request->timeout,
        ];
    }
}
