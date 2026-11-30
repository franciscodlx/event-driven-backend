<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use Messaging\Consumer\ConsumedMessage;
use Messaging\Message;
use Ramsey\Uuid\Uuid;

final class Messages
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function make(string $type, string $aggregateId, array $payload = [], ?string $id = null): Message
    {
        return new Message(
            id: $id ?? Uuid::uuid7()->toString(),
            type: $type,
            aggregateId: $aggregateId,
            payload: $payload,
            source: 'test',
            occurredAt: new DateTimeImmutable('2026-01-01T12:00:00Z'),
            correlationId: $aggregateId,
        );
    }

    public static function consumed(Message $message, string $topic = 'test.events', int $offset = 0): ConsumedMessage
    {
        return new ConsumedMessage($topic, 0, $offset, $message->aggregateId, $message->toJson(), ['message-id' => $message->id]);
    }
}
