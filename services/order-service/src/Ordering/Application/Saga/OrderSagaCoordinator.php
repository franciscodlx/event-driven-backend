<?php

declare(strict_types=1);

namespace Ordering\Application\Saga;

use Messaging\Message;
use Messaging\Support\Clock;
use Ordering\Application\SagaOutbox;
use Ordering\Domain\OrderId;
use Ordering\Domain\OrderRepository;
use Ordering\Domain\Saga\OrderSagaRepository;
use Ordering\Domain\Saga\SagaSignal;
use Psr\Log\LoggerInterface;

/**
 * Applies one signal to a saga and persists the consequences. Must run inside a transaction
 * (the message consumer or the timeout job opens it).
 */
final readonly class OrderSagaCoordinator
{
    public function __construct(
        private OrderRepository $orders,
        private OrderSagaRepository $sagas,
        private SagaOutbox $outbox,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    public function react(OrderId $orderId, SagaSignal $signal, ?Message $causedBy = null): bool
    {
        $saga = $this->sagas->getForUpdate($orderId);
        $order = $this->orders->get($orderId);
        $from = $saga->state();

        if (! $saga->handle($signal, $order, $this->clock->now())) {
            $this->logger->info('Saga ignored signal in its current state', [
                'orderId' => $orderId->value,
                'signal' => $signal->event->value,
                'state' => $from->value,
            ]);

            return false;
        }

        $this->sagas->save($saga);
        $this->orders->save($order);
        $this->outbox->store($saga->pullCommands(), $order->pullEvents(), $causedBy);

        $this->logger->info('Saga advanced', [
            'orderId' => $orderId->value,
            'signal' => $signal->event->value,
            'from' => $from->value,
            'to' => $saga->state()->value,
        ]);

        return true;
    }
}
