<?php

declare(strict_types=1);

namespace Messaging\Outbox;

use Messaging\Transport\OutboundMessage;

final readonly class OutboxRecord
{
    public function __construct(
        public int $sequence,
        public string $id,
        public string $topic,
        public string $key,
        public string $type,
        public string $payload,
        public int $attempts,
    ) {}

    public function toOutbound(): OutboundMessage
    {
        return new OutboundMessage(
            id: $this->id,
            topic: $this->topic,
            key: $this->key,
            value: $this->payload,
            headers: ['message-id' => $this->id, 'message-type' => $this->type],
        );
    }
}
