<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga;

use DateTimeImmutable;
use Ordering\Domain\Exception\SagaNotFound;
use Ordering\Domain\OrderId;

interface OrderSagaRepository
{
    public function add(OrderSaga $saga): void;

    public function save(OrderSaga $saga): void;

    /**
     * Loads the saga holding a row lock until the surrounding transaction ends, so the consumer
     * and the timeout job never apply two signals to the same saga concurrently.
     *
     * @throws SagaNotFound
     */
    public function getForUpdate(OrderId $orderId): OrderSaga;

    /**
     * @return list<OrderId>
     */
    public function overdue(DateTimeImmutable $now, int $limit): array;
}
