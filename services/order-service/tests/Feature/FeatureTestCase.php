<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Messaging\Consumer\DeadLetterQueue;
use Messaging\Consumer\MessageConsumer;
use Messaging\Consumer\ProcessingOutcome;
use Messaging\Message;
use Messaging\Support\Clock;
use Messaging\Support\Sleeper;
use Messaging\Transport\Producer;
use Ordering\Application\Contract\MessageTypes;
use Tests\Support\FrozenClock;
use Tests\Support\InMemoryProducer;
use Tests\Support\Messages;
use Tests\Support\RecordingDeadLetterQueue;
use Tests\Support\RecordingSleeper;
use Tests\TestCase;

abstract class FeatureTestCase extends TestCase
{
    use RefreshDatabase;

    protected FrozenClock $clock;

    protected InMemoryProducer $producer;

    protected RecordingDeadLetterQueue $dlq;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FrozenClock;
        $this->producer = new InMemoryProducer;
        $this->dlq = new RecordingDeadLetterQueue;

        $this->app->instance(Clock::class, $this->clock);
        $this->app->instance(Producer::class, $this->producer);
        $this->app->instance(DeadLetterQueue::class, $this->dlq);
        $this->app->instance(Sleeper::class, new RecordingSleeper);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function placeOrder(string $key = 'key-00000001', array $overrides = []): string
    {
        $response = $this->postJson('/api/orders', $overrides + [
            'customerId' => 'cust-1',
            'currency' => 'MXN',
            'items' => [['sku' => 'SKU-001', 'quantity' => 2, 'unitPriceCents' => 1500]],
        ], ['Idempotency-Key' => $key]);

        $response->assertAccepted();

        return (string) $response->json('data.id');
    }

    /**
     * Delivers a participant reply through the real consumer pipeline.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function deliver(string $type, string $orderId, array $payload = [], ?string $messageId = null): ProcessingOutcome
    {
        $message = Messages::make($type, $orderId, ['orderId' => $orderId] + $payload, $messageId);

        return $this->app->make(MessageConsumer::class)->process(Messages::consumed($message));
    }

    /**
     * @return list<string>
     */
    protected function outboxTypes(?string $topic = null): array
    {
        return DB::table('outbox_messages')
            ->when($topic !== null, fn ($q) => $q->where('topic', $topic))
            ->orderBy('sequence')
            ->pluck('type')
            ->all();
    }

    protected function lastOutboxMessage(string $type): Message
    {
        $payload = DB::table('outbox_messages')->where('type', $type)->orderByDesc('sequence')->value('payload');

        return Message::fromJson((string) $payload);
    }

    protected function orderStatus(string $orderId): string
    {
        return (string) DB::table('orders')->where('id', $orderId)->value('status');
    }

    protected function sagaState(string $orderId): string
    {
        return (string) DB::table('order_sagas')->where('order_id', $orderId)->value('state');
    }

    protected function completeHappyPath(string $orderId): void
    {
        $this->deliver(MessageTypes::STOCK_RESERVED, $orderId, ['reservationId' => 'r-1']);
        $this->deliver(MessageTypes::PAYMENT_COMPLETED, $orderId, ['paymentId' => 'p-1']);
    }
}
