<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Ordering\Application\Contract\MessageTypes;
use Ordering\Application\Contract\Topics;
use PHPUnit\Framework\Attributes\Test;

final class PlaceOrderTest extends FeatureTestCase
{
    #[Test]
    public function placing_an_order_starts_the_saga_through_the_outbox(): void
    {
        $response = $this->postJson('/api/orders', [
            'customerId' => 'cust-1',
            'currency' => 'MXN',
            'items' => [['sku' => 'SKU-001', 'quantity' => 2, 'unitPriceCents' => 1500]],
        ], ['Idempotency-Key' => 'key-00000001']);

        $response->assertAccepted()
            ->assertHeader('Idempotent-Replayed', 'false')
            ->assertHeader('X-Request-Id')
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.total.cents', 3000)
            ->assertJsonPath('data.saga.state', 'AWAITING_STOCK');

        $orderId = (string) $response->json('data.id');
        self::assertSame([MessageTypes::RESERVE_STOCK], $this->outboxTypes(Topics::INVENTORY_COMMANDS));
        self::assertSame([MessageTypes::ORDER_PLACED], $this->outboxTypes(Topics::ORDER_EVENTS));

        $command = $this->lastOutboxMessage(MessageTypes::RESERVE_STOCK);
        self::assertSame($orderId, $command->aggregateId);
        self::assertSame($orderId, $command->correlationId);
        self::assertSame([['sku' => 'SKU-001', 'quantity' => 2]], $command->payload['items']);
    }

    #[Test]
    public function retrying_with_the_same_key_returns_the_same_order_without_side_effects(): void
    {
        $first = $this->placeOrder('key-00000001');

        $replay = $this->postJson('/api/orders', [
            'customerId' => 'cust-1',
            'currency' => 'MXN',
            'items' => [['sku' => 'SKU-001', 'quantity' => 2, 'unitPriceCents' => 1500]],
        ], ['Idempotency-Key' => 'key-00000001']);

        $replay->assertAccepted()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first);
        self::assertSame(1, DB::table('orders')->count());
        self::assertCount(2, $this->outboxTypes());
    }

    #[Test]
    public function reusing_a_key_with_a_different_body_is_rejected(): void
    {
        $this->placeOrder('key-00000001');

        $this->postJson('/api/orders', [
            'customerId' => 'someone-else',
            'currency' => 'MXN',
            'items' => [['sku' => 'SKU-001', 'quantity' => 2, 'unitPriceCents' => 1500]],
        ], ['Idempotency-Key' => 'key-00000001'])->assertUnprocessable();

        self::assertSame(1, DB::table('orders')->count());
    }

    #[Test]
    public function the_idempotency_key_header_is_mandatory(): void
    {
        $this->postJson('/api/orders', [
            'customerId' => 'cust-1',
            'currency' => 'MXN',
            'items' => [['sku' => 'SKU-001', 'quantity' => 1, 'unitPriceCents' => 100]],
        ])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    }

    #[Test]
    public function invalid_payloads_are_rejected(): void
    {
        $this->postJson('/api/orders', ['customerId' => '', 'currency' => 'mx', 'items' => []], ['Idempotency-Key' => 'key-00000002'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customerId', 'currency', 'items']);
    }

    #[Test]
    public function unknown_orders_return_404(): void
    {
        $this->getJson('/api/orders/0190c5a4-7b7e-7000-8000-00000000dead')->assertNotFound();
    }
}
