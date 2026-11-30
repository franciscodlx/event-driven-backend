<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Persistence;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Messaging\Infrastructure\Database\DbTime;
use Messaging\Support\Clock;
use Ordering\Application\PlaceOrder\ConcurrentRequestWithSameKey;
use Ordering\Application\PlaceOrder\IdempotencyKeys;
use Ordering\Application\PlaceOrder\IdempotentRequest;

final readonly class DatabaseIdempotencyKeys implements IdempotencyKeys
{
    public const string TABLE = 'idempotency_keys';

    public function __construct(
        private ConnectionInterface $db,
        private Clock $clock,
    ) {}

    public function find(string $key): ?IdempotentRequest
    {
        $row = $this->db->table(self::TABLE)->where('key', $key)->first();

        return $row === null ? null : new IdempotentRequest((string) $row->fingerprint, (string) $row->order_id);
    }

    public function save(string $key, IdempotentRequest $request): void
    {
        try {
            $this->db->table(self::TABLE)->insert([
                'key' => $key,
                'fingerprint' => $request->fingerprint,
                'order_id' => $request->orderId,
                'created_at' => DbTime::format($this->clock->now()),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            throw new ConcurrentRequestWithSameKey($e->getMessage(), previous: $e);
        }
    }
}
