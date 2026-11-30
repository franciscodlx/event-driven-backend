<?php

declare(strict_types=1);

namespace Ordering\Application\PlaceOrder;

use Messaging\Support\Clock;
use Messaging\Support\IdGenerator;
use Messaging\Support\TransactionManager;
use Ordering\Application\SagaOutbox;
use Ordering\Domain\Money;
use Ordering\Domain\Order;
use Ordering\Domain\OrderId;
use Ordering\Domain\OrderItem;
use Ordering\Domain\OrderRepository;
use Ordering\Domain\Saga\OrderSaga;
use Ordering\Domain\Saga\OrderSagaRepository;

/**
 * Places an order and starts its saga in ONE local transaction:
 *   idempotency key + order + saga + outbox(ReserveStock, OrderPlaced)
 * Either everything is committed or nothing is — no dual write between database and broker.
 */
final readonly class PlaceOrderHandler
{
    public function __construct(
        private OrderRepository $orders,
        private OrderSagaRepository $sagas,
        private IdempotencyKeys $idempotencyKeys,
        private SagaOutbox $outbox,
        private TransactionManager $transactions,
        private IdGenerator $ids,
        private Clock $clock,
        private int $sagaStepTimeoutSeconds,
    ) {}

    public function handle(PlaceOrder $command): PlaceOrderResult
    {
        $fingerprint = $command->fingerprint();

        try {
            return $this->transactions->run(function () use ($command, $fingerprint): PlaceOrderResult {
                $previous = $this->idempotencyKeys->find($command->idempotencyKey);
                if ($previous !== null) {
                    return $this->replay($command->idempotencyKey, $previous, $fingerprint);
                }

                $now = $this->clock->now();
                $order = Order::place(
                    OrderId::fromString($this->ids->generate()),
                    $command->customerId,
                    array_map(static fn (array $line) => new OrderItem(
                        $line['sku'],
                        $line['quantity'],
                        new Money($line['unitPriceCents'], $command->currency),
                    ), $command->items),
                    $now,
                );
                $saga = OrderSaga::start($order, $now, $this->sagaStepTimeoutSeconds);

                $this->idempotencyKeys->save($command->idempotencyKey, new IdempotentRequest($fingerprint, $order->id->value));
                $this->orders->add($order);
                $this->sagas->add($saga);
                $this->outbox->store($saga->pullCommands(), $order->pullEvents());

                return new PlaceOrderResult($order->id->value, replayed: false);
            });
        } catch (ConcurrentRequestWithSameKey $e) {
            // Lost a race against an identical request: answer with the winner's result.
            $previous = $this->idempotencyKeys->find($command->idempotencyKey) ?? throw $e;

            return $this->replay($command->idempotencyKey, $previous, $fingerprint);
        }
    }

    private function replay(string $key, IdempotentRequest $previous, string $fingerprint): PlaceOrderResult
    {
        if (! hash_equals($previous->fingerprint, $fingerprint)) {
            throw IdempotencyKeyReused::forKey($key);
        }

        return new PlaceOrderResult($previous->orderId, replayed: true);
    }
}
