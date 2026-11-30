<?php

declare(strict_types=1);

namespace Messaging;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Messaging\Exception\MalformedMessage;
use Throwable;

/**
 * Immutable message envelope shared by every service (see contracts/README.md).
 *
 * The envelope is transport-agnostic: Kafka only sees its JSON form as the record value,
 * while `aggregateId` becomes the record key so all messages of one aggregate land in the
 * same partition and keep their relative order.
 */
final readonly class Message
{
    private const string DATE_FORMAT = 'Y-m-d\TH:i:s.v\Z';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const array REQUIRED_FIELDS = ['id', 'type', 'version', 'source', 'occurredAt', 'aggregateId', 'correlationId', 'payload'];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $aggregateId,
        public array $payload,
        public string $source,
        public DateTimeImmutable $occurredAt,
        public string $correlationId,
        public ?string $causationId = null,
        public int $version = 1,
    ) {}

    /**
     * @throws MalformedMessage
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw MalformedMessage::because('invalid JSON: '.$e->getMessage());
        }

        if (! is_array($data)) {
            throw MalformedMessage::because('envelope must be a JSON object');
        }

        $missing = array_diff(self::REQUIRED_FIELDS, array_keys($data));
        if ($missing !== []) {
            throw MalformedMessage::because('missing fields: '.implode(', ', $missing));
        }

        if (preg_match(self::UUID_PATTERN, (string) $data['id']) !== 1) {
            throw MalformedMessage::because('id must be a UUID (it is the deduplication key)');
        }

        if (! is_array($data['payload'])) {
            throw MalformedMessage::because('payload must be an object');
        }

        try {
            $occurredAt = new DateTimeImmutable((string) $data['occurredAt']);
        } catch (Throwable) {
            throw MalformedMessage::because('occurredAt is not a valid date');
        }

        return new self(
            id: (string) $data['id'],
            type: (string) $data['type'],
            aggregateId: (string) $data['aggregateId'],
            payload: $data['payload'],
            source: (string) $data['source'],
            occurredAt: $occurredAt,
            correlationId: (string) $data['correlationId'],
            causationId: isset($data['causationId']) ? (string) $data['causationId'] : null,
            version: (int) $data['version'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'version' => $this->version,
            'source' => $this->source,
            'occurredAt' => $this->occurredAt->setTimezone(new DateTimeZone('UTC'))->format(self::DATE_FORMAT),
            'aggregateId' => $this->aggregateId,
            'correlationId' => $this->correlationId,
            'causationId' => $this->causationId,
            'payload' => $this->payload === [] ? new \stdClass : $this->payload,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Context to attach to every log line about this message.
     *
     * @return array<string, string|null>
     */
    public function logContext(): array
    {
        return [
            'messageId' => $this->id,
            'messageType' => $this->type,
            'correlationId' => $this->correlationId,
            'causationId' => $this->causationId,
        ];
    }
}
