<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga;

final readonly class SagaSignal
{
    public function __construct(
        public SagaEvent $event,
        public ?string $reason = null,
    ) {}

    public static function of(SagaEvent $event, ?string $reason = null): self
    {
        return new self($event, $reason);
    }
}
