<?php

declare(strict_types=1);

namespace Messaging\Transport;

/**
 * A record ready to be handed to the broker.
 */
final readonly class OutboundMessage
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $id,
        public string $topic,
        public ?string $key,
        public string $value,
        public array $headers = [],
    ) {}
}
