<?php

declare(strict_types=1);

namespace Ordering\Application\Saga;

use InvalidArgumentException;
use Messaging\Consumer\MessageHandler;
use Messaging\Exception\InvalidPayload;
use Messaging\Message;
use Ordering\Application\Contract\MessageTypes;
use Ordering\Domain\Exception\OrderNotFound;
use Ordering\Domain\Exception\SagaNotFound;
use Ordering\Domain\OrderId;
use Ordering\Domain\Saga\SagaEvent;
use Ordering\Domain\Saga\SagaSignal;

/**
 * Translates participant replies into saga signals.
 */
final readonly class SagaReplyHandler implements MessageHandler
{
    private const array SIGNALS = [
        MessageTypes::STOCK_RESERVED => SagaEvent::StockReserved,
        MessageTypes::STOCK_RESERVATION_FAILED => SagaEvent::StockReservationFailed,
        MessageTypes::STOCK_RELEASED => SagaEvent::StockReleased,
        MessageTypes::PAYMENT_COMPLETED => SagaEvent::PaymentCompleted,
        MessageTypes::PAYMENT_FAILED => SagaEvent::PaymentFailed,
    ];

    public function __construct(private OrderSagaCoordinator $coordinator) {}

    /**
     * @return list<string>
     */
    public static function handledTypes(): array
    {
        return array_keys(self::SIGNALS);
    }

    public function handle(Message $message): void
    {
        $event = self::SIGNALS[$message->type] ?? throw InvalidPayload::because($message->type, 'not a saga reply');
        $reason = isset($message->payload['reason']) ? (string) $message->payload['reason'] : null;

        try {
            $orderId = OrderId::fromString((string) ($message->payload['orderId'] ?? ''));
        } catch (InvalidArgumentException) {
            throw InvalidPayload::missing($message->type, 'orderId');
        }

        try {
            $this->coordinator->react($orderId, SagaSignal::of($event, $reason), $message);
        } catch (OrderNotFound|SagaNotFound $e) {
            throw InvalidPayload::because($message->type, $e->getMessage());
        }
    }
}
