<?php

declare(strict_types=1);

namespace Ordering\Application\Contract;

/**
 * Kafka topics owned or consumed by this service (source of truth: contracts/asyncapi.yaml).
 */
final class Topics
{
    public const string INVENTORY_COMMANDS = 'inventory.commands';

    public const string INVENTORY_EVENTS = 'inventory.events';

    public const string PAYMENT_COMMANDS = 'payment.commands';

    public const string PAYMENT_EVENTS = 'payment.events';

    public const string ORDER_EVENTS = 'order.events';
}
