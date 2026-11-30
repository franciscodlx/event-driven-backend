<?php

declare(strict_types=1);

namespace Ordering\Application\Saga;

use Messaging\Support\Clock;
use Messaging\Support\TransactionManager;
use Ordering\Domain\Saga\OrderSagaRepository;
use Ordering\Domain\Saga\SagaEvent;
use Ordering\Domain\Saga\SagaSignal;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Detects sagas whose current step exceeded its deadline and feeds them a TimedOut signal,
 * each one in its own transaction so a single failure does not block the rest.
 */
final readonly class ExpireOverdueSagas
{
    public function __construct(
        private OrderSagaRepository $sagas,
        private OrderSagaCoordinator $coordinator,
        private TransactionManager $transactions,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(int $limit = 100): int
    {
        $expired = 0;
        foreach ($this->sagas->overdue($this->clock->now(), $limit) as $orderId) {
            try {
                $handled = $this->transactions->run(
                    fn () => $this->coordinator->react($orderId, SagaSignal::of(SagaEvent::TimedOut)),
                );
                $expired += $handled ? 1 : 0;
            } catch (Throwable $e) {
                $this->logger->error('Could not expire saga', ['orderId' => $orderId->value, 'error' => $e->getMessage()]);
            }
        }

        return $expired;
    }
}
