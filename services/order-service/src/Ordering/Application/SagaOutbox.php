<?php

declare(strict_types=1);

namespace Ordering\Application;

use Messaging\Message;
use Messaging\MessageFactory;
use Messaging\Outbox\Outbox;
use Ordering\Application\Contract\MessageTypes;
use Ordering\Application\Contract\Topics;
use Ordering\Domain\Event\OrderCancelled;
use Ordering\Domain\Event\OrderConfirmed;
use Ordering\Domain\Event\OrderEvent;
use Ordering\Domain\Event\OrderPlaced;
use Ordering\Domain\Event\OrderRejected;
use Ordering\Domain\OrderItem;
use Ordering\Domain\Saga\Command\ProcessPayment;
use Ordering\Domain\Saga\Command\RefundPayment;
use Ordering\Domain\Saga\Command\ReleaseStock;
use Ordering\Domain\Saga\Command\ReserveStock;
use Ordering\Domain\Saga\Command\SagaCommand;

/**
 * Anti-corruption layer between the domain and the wire contract: translates saga commands and
 * domain events into envelopes and stores them in the transactional outbox.
 */
final readonly class SagaOutbox
{
    public function __construct(
        private Outbox $outbox,
        private MessageFactory $messages,
    ) {}

    /**
     * @param  list<SagaCommand>  $commands
     * @param  list<OrderEvent>  $events
     */
    public function store(array $commands, array $events, ?Message $causedBy = null): void
    {
        foreach ($commands as $command) {
            [$topic, $type, $payload, $version] = $this->translateCommand($command);
            $this->outbox->add($topic, $this->messages->create($type, $command->orderId()->value, $payload, $causedBy, version: $version));
        }

        foreach ($events as $event) {
            [$type, $payload] = $this->translateEvent($event);
            $this->outbox->add(Topics::ORDER_EVENTS, $this->messages->create($type, $event->orderId()->value, $payload, $causedBy));
        }
    }

    /**
     * @return array{string, string, array<string, mixed>, int} topic, type, payload, contract version
     */
    private function translateCommand(SagaCommand $command): array
    {
        $orderId = $command->orderId()->value;

        return match (true) {
            $command instanceof ReserveStock => [Topics::INVENTORY_COMMANDS, MessageTypes::RESERVE_STOCK, [
                'orderId' => $orderId,
                'items' => array_map(static fn (OrderItem $i) => ['sku' => $i->sku, 'quantity' => $i->quantity], $command->items),
            ], 1],
            $command instanceof ReleaseStock => [Topics::INVENTORY_COMMANDS, MessageTypes::RELEASE_STOCK, [
                'orderId' => $orderId,
                'reason' => $command->reason,
            ], 1],
            // v2 (ADR-0008): money travels as one value object. payment-service still accepts v1 (upcaster).
            $command instanceof ProcessPayment => [Topics::PAYMENT_COMMANDS, MessageTypes::PROCESS_PAYMENT, [
                'orderId' => $orderId,
                'customerId' => $command->customerId,
                'amount' => ['cents' => $command->amount->cents, 'currency' => $command->amount->currency],
            ], 2],
            $command instanceof RefundPayment => [Topics::PAYMENT_COMMANDS, MessageTypes::REFUND_PAYMENT, [
                'orderId' => $orderId,
                'reason' => $command->reason,
            ], 1],
            default => throw new \LogicException('Unmapped saga command '.$command::class),
        };
    }

    /**
     * @return array{string, array<string, mixed>}
     */
    private function translateEvent(OrderEvent $event): array
    {
        $orderId = $event->orderId()->value;

        return match (true) {
            $event instanceof OrderPlaced => [MessageTypes::ORDER_PLACED, [
                'orderId' => $orderId,
                'customerId' => $event->customerId,
                'totalCents' => $event->total->cents,
                'currency' => $event->total->currency,
                'items' => array_map(static fn (OrderItem $i) => [
                    'sku' => $i->sku,
                    'quantity' => $i->quantity,
                    'unitPriceCents' => $i->unitPrice->cents,
                ], $event->items),
            ]],
            $event instanceof OrderConfirmed => [MessageTypes::ORDER_CONFIRMED, ['orderId' => $orderId]],
            $event instanceof OrderRejected => [MessageTypes::ORDER_REJECTED, ['orderId' => $orderId, 'reason' => $event->reason]],
            $event instanceof OrderCancelled => [MessageTypes::ORDER_CANCELLED, ['orderId' => $orderId, 'reason' => $event->reason]],
            default => throw new \LogicException('Unmapped order event '.$event::class),
        };
    }
}
