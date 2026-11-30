<?php

declare(strict_types=1);

namespace Messaging\Consumer;

/**
 * Raw record as received from the broker, before decoding.
 */
final readonly class ConsumedMessage
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $topic,
        public int $partition,
        public int $offset,
        public ?string $key,
        public string $body,
        public array $headers = [],
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function logContext(): array
    {
        return ['topic' => $this->topic, 'partition' => $this->partition, 'offset' => $this->offset, 'key' => $this->key];
    }
}
