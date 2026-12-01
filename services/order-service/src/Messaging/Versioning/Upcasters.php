<?php

declare(strict_types=1);

namespace Messaging\Versioning;

use Closure;
use Messaging\Exception\UnsupportedMessageVersion;
use Messaging\Message;

/**
 * Chain of payload upgrades per message type (ADR-0008); same model as `@edb/messaging` `Upcasters`.
 * Consumers keep accepting old versions (in flight, retried or replayed from a DLQ) while handlers
 * only know the latest one. Each step upgrades version n → n + 1 and must be pure.
 */
final class Upcasters
{
    /** @var array<string, array<int, Closure(array<string, mixed>, Message): array<string, mixed>>> */
    private array $chains = [];

    /**
     * @param  Closure(array<string, mixed>, Message): array<string, mixed>  $upcast
     */
    public function register(string $type, int $fromVersion, Closure $upcast): self
    {
        $this->chains[$type][$fromVersion] = $upcast;

        return $this;
    }

    /** Latest version reachable for $type (1 when it never had a breaking change). */
    public function latest(string $type): int
    {
        $versions = array_keys($this->chains[$type] ?? []);

        return $versions === [] ? 1 : max($versions) + 1;
    }

    /**
     * @throws UnsupportedMessageVersion
     */
    public function upcast(Message $message): Message
    {
        $latest = $this->latest($message->type);
        if ($message->version > $latest) {
            throw UnsupportedMessageVersion::newerThan($message->type, $message->version, $latest);
        }

        while ($message->version < $latest) {
            $step = $this->chains[$message->type][$message->version]
                ?? throw UnsupportedMessageVersion::noUpcaster($message->type, $message->version);
            $message = new Message(
                id: $message->id,
                type: $message->type,
                aggregateId: $message->aggregateId,
                payload: $step($message->payload, $message),
                source: $message->source,
                occurredAt: $message->occurredAt,
                correlationId: $message->correlationId,
                causationId: $message->causationId,
                version: $message->version + 1,
            );
        }

        return $message;
    }
}
