<?php

declare(strict_types=1);

namespace Messaging\Outbox;

use Messaging\Transport\OutboundMessage;

final readonly class OutboxRecord
{
    /**
     * @param  array<string, string>  $traceContext  W3C trace context captured when the row was written
     */
    public function __construct(
        public int $sequence,
        public string $id,
        public string $topic,
        public string $key,
        public string $type,
        public string $payload,
        public int $attempts,
        public array $traceContext = [],
    ) {}

    /**
     * @param  array<string, string>  $extraHeaders  e.g. the trace context of the publishing span
     */
    public function toOutbound(array $extraHeaders = []): OutboundMessage
    {
        return new OutboundMessage(
            id: $this->id,
            topic: $this->topic,
            key: $this->key,
            value: $this->payload,
            headers: ['message-id' => $this->id, 'message-type' => $this->type] + $extraHeaders,
        );
    }
}
