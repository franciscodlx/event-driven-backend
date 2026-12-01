<?php

declare(strict_types=1);

namespace Tests\Contract;

use Illuminate\Support\Facades\DB;
use Messaging\Consumer\MessageConsumer;
use Messaging\Consumer\ProcessingOutcome;
use Messaging\Message;
use Ordering\Application\Saga\ExpireOverdueSagas;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\FeatureTestCase;
use Tests\Support\Contracts;
use Tests\Support\Messages;

/**
 * order-service against contracts/ (ADR-0008): it accepts the canonical replies of the participants
 * and everything it writes to the outbox matches the published schemas.
 */
final class OrderServiceContractTest extends FeatureTestCase
{
    #[Test]
    public function it_consumes_every_participant_reply_and_produces_conforming_messages(): void
    {
        $confirmed = $this->placeOrder('key-contract-1');
        $this->assertConsumes('StockReserved', $confirmed);
        $this->assertConsumes('PaymentCompleted', $confirmed);

        $rejected = $this->placeOrder('key-contract-2');
        $this->assertConsumes('StockReservationFailed', $rejected);

        $cancelled = $this->placeOrder('key-contract-3');
        $this->assertConsumes('StockReserved', $cancelled);
        $this->assertConsumes('PaymentFailed', $cancelled);
        $this->assertConsumes('StockReleased', $cancelled);

        $refunded = $this->placeOrder('key-contract-4');
        $this->assertConsumes('StockReserved', $refunded);
        $this->clock->advance('+1 hour');
        ($this->app->make(ExpireOverdueSagas::class))();
        $this->assertConsumes('StockReleased', $refunded);
        $this->assertConsumes('PaymentCompleted', $refunded); // late → RefundPayment

        $produced = $this->outboxMessages();
        self::assertEqualsCanonicalizing(
            ['ReserveStock', 'OrderPlaced', 'ProcessPayment', 'OrderConfirmed', 'OrderRejected', 'ReleaseStock', 'OrderCancelled', 'RefundPayment'],
            array_values(array_unique(array_map(static fn (Message $m) => $m->type, $produced))),
        );
        foreach ($produced as $message) {
            self::assertSame([], Contracts::violations($message), "$message->type v$message->version");
        }
    }

    #[Test]
    public function a_message_breaking_its_contract_is_detected(): void
    {
        $broken = Messages::make('ProcessPayment', 'o-1', ['orderId' => 'not-a-uuid', 'amountCents' => 1]);

        self::assertNotSame([], Contracts::violations($broken));
    }

    private function assertConsumes(string $type, string $orderId): void
    {
        $outcome = $this->app->make(MessageConsumer::class)->process(Messages::consumed(Contracts::example($type, 1, $orderId)));

        self::assertSame(ProcessingOutcome::Processed, $outcome, "$type was not accepted");
    }

    /**
     * @return list<Message>
     */
    private function outboxMessages(): array
    {
        return DB::table('outbox_messages')->orderBy('sequence')->pluck('payload')
            ->map(static fn ($json) => Message::fromJson((string) $json))->values()->all();
    }
}
