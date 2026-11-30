<?php

declare(strict_types=1);

namespace Ordering\Domain;

use Ordering\Domain\Exception\OrderNotFound;

interface OrderRepository
{
    public function add(Order $order): void;

    public function save(Order $order): void;

    /**
     * @throws OrderNotFound
     */
    public function get(OrderId $id): Order;
}
