<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Ordering\Application\Admission\AdmissionPolicy;
use Ordering\Application\Admission\InFlightOrders;
use Ordering\Infrastructure\Persistence\DatabaseInFlightOrders;
use PHPUnit\Framework\Attributes\Test;

final class AdmissionControlTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Uncached count and a limit of 1 order in flight.
        $this->app->instance(InFlightOrders::class, new DatabaseInFlightOrders(DB::connection()));
        $this->app->instance(AdmissionPolicy::class, new AdmissionPolicy(maxInFlight: 1, drainPerSecond: 1));
    }

    #[Test]
    public function new_orders_are_shed_while_too_many_are_in_flight_and_nothing_is_created(): void
    {
        $this->placeOrder('key-admitted');

        $response = $this->postJson('/api/orders', [
            'customerId' => 'cust-1',
            'currency' => 'MXN',
            'items' => [['sku' => 'SKU-001', 'quantity' => 1, 'unitPriceCents' => 1500]],
        ], ['Idempotency-Key' => 'key-shed-0001']);

        $response->assertStatus(429)->assertHeader('Retry-After', '2')->assertJsonPath('status', 429);
        self::assertSame(1, DB::table('orders')->count(), 'a shed request creates nothing');
        self::assertSame(0, DB::table('idempotency_keys')->where('key', 'key-shed-0001')->count(), 'the key stays free for the retry');
    }

    #[Test]
    public function once_the_saga_settles_the_retry_with_the_same_key_is_accepted(): void
    {
        $first = $this->placeOrder('key-admitted');
        $this->completeHappyPath($first);

        $this->placeOrder('key-shed-0001');
        self::assertSame(2, DB::table('orders')->count());
    }
}
