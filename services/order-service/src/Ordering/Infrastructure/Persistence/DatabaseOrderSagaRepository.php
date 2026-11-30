<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Persistence;

use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Messaging\Infrastructure\Database\DbTime;
use Messaging\Support\Clock;
use Ordering\Domain\Exception\SagaNotFound;
use Ordering\Domain\OrderId;
use Ordering\Domain\Saga\OrderSaga;
use Ordering\Domain\Saga\OrderSagaRepository;
use Ordering\Domain\Saga\SagaState;

final readonly class DatabaseOrderSagaRepository implements OrderSagaRepository
{
    public const string TABLE = 'order_sagas';

    public function __construct(
        private ConnectionInterface $db,
        private Clock $clock,
    ) {}

    public function add(OrderSaga $saga): void
    {
        $this->db->table(self::TABLE)->insert(['order_id' => $saga->orderId->value] + $this->columns($saga));
    }

    public function save(OrderSaga $saga): void
    {
        $this->db->table(self::TABLE)->where('order_id', $saga->orderId->value)->update($this->columns($saga));
    }

    public function getForUpdate(OrderId $orderId): OrderSaga
    {
        $row = $this->db->table(self::TABLE)
            ->where('order_id', $orderId->value)
            ->lockForUpdate()
            ->first() ?? throw SagaNotFound::forOrder($orderId);

        return OrderSaga::reconstitute(
            orderId: $orderId,
            state: SagaState::from((string) $row->state),
            stepTimeoutSeconds: (int) $row->step_timeout_seconds,
            deadline: DbTime::parseNullable($row->deadline_at),
            failureReason: $row->failure_reason,
            history: json_decode((string) $row->history, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function overdue(DateTimeImmutable $now, int $limit): array
    {
        return array_values($this->db->table(self::TABLE)
            ->whereNotNull('deadline_at')
            ->where('deadline_at', '<=', DbTime::format($now))
            ->orderBy('deadline_at')
            ->limit($limit)
            ->pluck('order_id')
            ->map(static fn (string $id) => OrderId::fromString($id))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function columns(OrderSaga $saga): array
    {
        $deadline = $saga->deadline();

        return [
            'state' => $saga->state()->value,
            'step_timeout_seconds' => $saga->stepTimeoutSeconds(),
            'deadline_at' => $deadline === null ? null : DbTime::format($deadline),
            'failure_reason' => $saga->failureReason(),
            'history' => json_encode($saga->history(), JSON_THROW_ON_ERROR),
            'updated_at' => DbTime::format($this->clock->now()),
        ];
    }
}
