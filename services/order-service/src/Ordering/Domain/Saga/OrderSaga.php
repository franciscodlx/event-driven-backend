<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga;

use DateTimeImmutable;
use InvalidArgumentException;
use Ordering\Domain\Order;
use Ordering\Domain\OrderId;
use Ordering\Domain\Saga\Command\ProcessPayment;
use Ordering\Domain\Saga\Command\RefundPayment;
use Ordering\Domain\Saga\Command\ReleaseStock;
use Ordering\Domain\Saga\Command\ReserveStock;
use Ordering\Domain\Saga\Command\SagaCommand;

/**
 * Orchestrated saga (process manager) for placing an order.
 *
 *   AWAITING_STOCK ──StockReserved──▶ AWAITING_PAYMENT ──PaymentCompleted──▶ COMPLETED
 *        │ StockReservationFailed            │ PaymentFailed / TimedOut
 *        ▼                                   ▼
 *     REJECTED                         COMPENSATING ──StockReleased──▶ CANCELLED
 *                                    (ReleaseStock is re-sent on every timeout until acknowledged)
 *
 * A PaymentCompleted that arrives after compensation started triggers a RefundPayment.
 * The saga is pure: it mutates itself and the Order, and records the commands to send.
 */
final class OrderSaga
{
    /** @var list<SagaCommand> */
    private array $commands = [];

    /**
     * @param  list<array{at: string, event: string, from: string|null, to: string}>  $history
     */
    private function __construct(
        public readonly OrderId $orderId,
        private SagaState $state,
        private readonly int $stepTimeoutSeconds,
        private ?DateTimeImmutable $deadline,
        private ?string $failureReason,
        private array $history,
    ) {
        if ($stepTimeoutSeconds < 1) {
            throw new InvalidArgumentException('Saga step timeout must be at least one second');
        }
    }

    public static function start(Order $order, DateTimeImmutable $now, int $stepTimeoutSeconds): self
    {
        $saga = new self($order->id, SagaState::AwaitingStock, $stepTimeoutSeconds, null, null, []);
        $saga->deadline = $saga->deadlineFrom($now);
        $saga->record('Started', null, $now);
        $saga->commands[] = new ReserveStock($order->id, $order->items());

        return $saga;
    }

    /**
     * @param  list<array{at: string, event: string, from: string|null, to: string}>  $history
     */
    public static function reconstitute(
        OrderId $orderId,
        SagaState $state,
        int $stepTimeoutSeconds,
        ?DateTimeImmutable $deadline,
        ?string $failureReason,
        array $history,
    ): self {
        return new self($orderId, $state, $stepTimeoutSeconds, $deadline, $failureReason, $history);
    }

    /**
     * @return bool false when the signal is irrelevant in the current state (late, duplicated or
     *              out-of-order reply) and was therefore ignored
     */
    public function handle(SagaSignal $signal, Order $order, DateTimeImmutable $now): bool
    {
        if (! $order->id->equals($this->orderId)) {
            throw new InvalidArgumentException('Signal delivered to the saga of another order');
        }
        if ($signal->event === SagaEvent::TimedOut && ! $this->isOverdue($now)) {
            return false; // the saga progressed after the timeout was detected
        }

        $from = $this->state;
        $handled = match ($this->state) {
            SagaState::AwaitingStock => $this->whileAwaitingStock($signal, $order, $now),
            SagaState::AwaitingPayment => $this->whileAwaitingPayment($signal, $order, $now),
            SagaState::Compensating => $this->whileCompensating($signal, $order, $now),
            SagaState::Rejected, SagaState::Cancelled => $this->refundIfLatePayment($signal),
            SagaState::Completed => false,
        };

        if ($handled) {
            $this->record($signal->event->value, $from, $now);
        }

        return $handled;
    }

    public function isOverdue(DateTimeImmutable $now): bool
    {
        return $this->deadline !== null && $this->deadline <= $now;
    }

    /**
     * @return list<SagaCommand>
     */
    public function pullCommands(): array
    {
        $commands = $this->commands;
        $this->commands = [];

        return $commands;
    }

    public function state(): SagaState
    {
        return $this->state;
    }

    public function deadline(): ?DateTimeImmutable
    {
        return $this->deadline;
    }

    public function failureReason(): ?string
    {
        return $this->failureReason;
    }

    public function stepTimeoutSeconds(): int
    {
        return $this->stepTimeoutSeconds;
    }

    /**
     * @return list<array{at: string, event: string, from: string|null, to: string}>
     */
    public function history(): array
    {
        return $this->history;
    }

    private function whileAwaitingStock(SagaSignal $signal, Order $order, DateTimeImmutable $now): bool
    {
        switch ($signal->event) {
            case SagaEvent::StockReserved:
                $this->commands[] = new ProcessPayment($order->id, $order->customerId, $order->total);
                $this->moveTo(SagaState::AwaitingPayment, $now);

                return true;
            case SagaEvent::StockReservationFailed:
                $order->reject($signal->reason ?? 'stock reservation failed');
                $this->moveTo(SagaState::Rejected, $now);

                return true;
            case SagaEvent::TimedOut:
                // We do not know whether the reservation happened: compensate defensively.
                $this->compensate('stock reservation timed out', $now);

                return true;
            default:
                return false;
        }
    }

    private function whileAwaitingPayment(SagaSignal $signal, Order $order, DateTimeImmutable $now): bool
    {
        switch ($signal->event) {
            case SagaEvent::PaymentCompleted:
                $order->confirm();
                $this->moveTo(SagaState::Completed, $now);

                return true;
            case SagaEvent::PaymentFailed:
                $this->compensate($signal->reason ?? 'payment failed', $now);

                return true;
            case SagaEvent::TimedOut:
                $this->compensate('payment timed out', $now);

                return true;
            default:
                return false;
        }
    }

    private function whileCompensating(SagaSignal $signal, Order $order, DateTimeImmutable $now): bool
    {
        switch ($signal->event) {
            case SagaEvent::StockReleased:
                $order->cancel($this->failureReason ?? 'compensated');
                $this->moveTo(SagaState::Cancelled, $now);

                return true;
            case SagaEvent::TimedOut:
                // Compensations must eventually succeed: keep asking (the participant is idempotent).
                $this->commands[] = new ReleaseStock($this->orderId, $this->failureReason ?? 'compensation retry');
                $this->deadline = $this->deadlineFrom($now);

                return true;
            default:
                return $this->refundIfLatePayment($signal);
        }
    }

    private function refundIfLatePayment(SagaSignal $signal): bool
    {
        if ($signal->event !== SagaEvent::PaymentCompleted) {
            return false;
        }
        $this->commands[] = new RefundPayment($this->orderId, 'payment arrived after the order was '.strtolower($this->state->value));

        return true;
    }

    private function compensate(string $reason, DateTimeImmutable $now): void
    {
        $this->failureReason = $reason;
        $this->commands[] = new ReleaseStock($this->orderId, $reason);
        $this->moveTo(SagaState::Compensating, $now);
    }

    private function moveTo(SagaState $state, DateTimeImmutable $now): void
    {
        $this->state = $state;
        $this->deadline = $state->isTerminal() ? null : $this->deadlineFrom($now);
    }

    private function deadlineFrom(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify(sprintf('+%d seconds', $this->stepTimeoutSeconds));
    }

    private function record(string $event, ?SagaState $from, DateTimeImmutable $now): void
    {
        $this->history[] = [
            'at' => $now->format(DATE_RFC3339_EXTENDED),
            'event' => $event,
            'from' => $from?->value,
            'to' => $this->state->value,
        ];
    }
}
