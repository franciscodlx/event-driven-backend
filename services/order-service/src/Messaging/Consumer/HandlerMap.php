<?php

declare(strict_types=1);

namespace Messaging\Consumer;

use InvalidArgumentException;

final class HandlerMap
{
    /** @var array<string, MessageHandler> */
    private array $handlers = [];

    public function register(string $messageType, MessageHandler $handler): self
    {
        if (isset($this->handlers[$messageType])) {
            throw new InvalidArgumentException(sprintf('A handler for "%s" is already registered', $messageType));
        }
        $this->handlers[$messageType] = $handler;

        return $this;
    }

    public function find(string $messageType): ?MessageHandler
    {
        return $this->handlers[$messageType] ?? null;
    }

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return array_keys($this->handlers);
    }
}
