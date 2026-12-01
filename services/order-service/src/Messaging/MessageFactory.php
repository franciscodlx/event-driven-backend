<?php

declare(strict_types=1);

namespace Messaging;

use Messaging\Support\Clock;
use Messaging\Support\IdGenerator;

/**
 * Builds envelopes with ids, timestamps and causal metadata filled in consistently.
 */
final readonly class MessageFactory
{
    public function __construct(
        private string $source,
        private IdGenerator $ids,
        private Clock $clock,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  Message|null  $causedBy  message that triggered this one; its correlation id is inherited
     */
    public function create(
        string $type,
        string $aggregateId,
        array $payload,
        ?Message $causedBy = null,
        ?string $correlationId = null,
        int $version = 1,
    ): Message {
        return new Message(
            id: $this->ids->generate(),
            type: $type,
            aggregateId: $aggregateId,
            payload: $payload,
            source: $this->source,
            occurredAt: $this->clock->now(),
            correlationId: $causedBy !== null ? $causedBy->correlationId : ($correlationId ?? $aggregateId),
            causationId: $causedBy?->id,
            version: $version,
        );
    }
}
