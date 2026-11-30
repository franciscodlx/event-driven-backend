<?php

declare(strict_types=1);

namespace Ordering\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use Ordering\Domain\Event\OrderCancelled;
use Ordering\Domain\Event\OrderConfirmed;
use Ordering\Domain\Event\OrderEvent;
use Ordering\Domain\Event\OrderPlaced;
use Ordering\Domain\Event\OrderRejected;
use Ordering\Domain\Exception\InvalidOrderTransition;

/**
 * Aggregate root. Its lifecycle is driven by the OrderSaga; the aggregate only guards invariants
 * and records what happened as domain events.
 */
final class Order
{
    /** @var list<OrderEvent> */
    private array $events = [];

    /**
     * @param  list<OrderItem>  $items
     */
    private function __construct(
        public readonly OrderId $id,
        public readonly string $customerId,
        private readonly array $items,
        public readonly Money $total,
        private OrderStatus $status,
        private ?string $statusReason,
        public readonly DateTimeImmutable $placedAt,
    ) {}

    /**
     * @param  list<OrderItem>  $items
     */
    public static function place(OrderId $id, string $customerId, array $items, DateTimeImmutable $now): self
    {
        if (trim($customerId) === '') {
            throw new InvalidArgumentException('Customer id is required');
        }
        if ($items === []) {
            throw new InvalidArgumentException('An order needs at least one item');
        }

        $total = array_reduce(
            $items,
            static fn (Money $sum, OrderItem $item) => $sum->add($item->total()),
            Money::zero($items[0]->unitPrice->currency),
        );

        $order = new self($id, $customerId, $items, $total, OrderStatus::Pending, null, $now);
        $order->events[] = new OrderPlaced($id, $customerId, $items, $total);

        return $order;
    }

    /**
     * @param  list<OrderItem>  $items
     */
    public static function reconstitute(
        OrderId $id,
        string $customerId,
        array $items,
        Money $total,
        OrderStatus $status,
        ?string $statusReason,
        DateTimeImmutable $placedAt,
    ): self {
        return new self($id, $customerId, $items, $total, $status, $statusReason, $placedAt);
    }

    public function confirm(): void
    {
        $this->transitionTo(OrderStatus::Confirmed, null);
        $this->events[] = new OrderConfirmed($this->id);
    }

    public function reject(string $reason): void
    {
        $this->transitionTo(OrderStatus::Rejected, $reason);
        $this->events[] = new OrderRejected($this->id, $reason);
    }

    public function cancel(string $reason): void
    {
        $this->transitionTo(OrderStatus::Cancelled, $reason);
        $this->events[] = new OrderCancelled($this->id, $reason);
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function statusReason(): ?string
    {
        return $this->statusReason;
    }

    /**
     * @return list<OrderItem>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * @return list<OrderEvent>
     */
    public function pullEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    private function transitionTo(OrderStatus $next, ?string $reason): void
    {
        if (! $this->status->canTransitionTo($next)) {
            throw InvalidOrderTransition::between($this->id, $this->status, $next);
        }
        $this->status = $next;
        $this->statusReason = $reason;
    }
}
