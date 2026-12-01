<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use Messaging\Consumer\ConsumedMessage;
use Messaging\Consumer\HandlerMap;
use Messaging\Consumer\MessageConsumer;
use Messaging\Consumer\MessageHandler;
use Messaging\Consumer\ProcessingOutcome;
use Messaging\Exception\UnsupportedMessageVersion;
use Messaging\Message;
use Messaging\RetryPolicy;
use Messaging\Versioning\Upcasters;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\InMemoryInbox;
use Tests\Support\Messages;
use Tests\Support\RecordingDeadLetterQueue;
use Tests\Support\RecordingSleeper;

/**
 * Same behaviour as the `@edb/messaging` Upcasters (ADR-0004 / ADR-0008).
 */
final class UpcastersTest extends TestCase
{
    #[Test]
    public function old_versions_are_upgraded_step_by_step(): void
    {
        $upcasters = self::moneyAsObject();
        $v1 = $this->versioned(1, ['orderId' => 'o-1', 'amountCents' => 300, 'currency' => 'MXN']);

        $latest = $upcasters->upcast($v1);

        self::assertSame(2, $latest->version);
        self::assertSame(['orderId' => 'o-1', 'amount' => ['cents' => 300, 'currency' => 'MXN']], $latest->payload);
        self::assertSame($v1->id, $latest->id, 'identity (and so inbox dedupe) is preserved');
        self::assertSame(1, $upcasters->latest('RefundPayment'));
    }

    #[Test]
    public function newer_versions_than_supported_are_rejected(): void
    {
        $this->expectException(UnsupportedMessageVersion::class);
        self::moneyAsObject()->upcast($this->versioned(9, []));
    }

    #[Test]
    public function the_consumer_upcasts_before_routing_and_parks_unknown_versions(): void
    {
        $handler = new class implements MessageHandler
        {
            /** @var list<array<string, mixed>> */
            public array $seen = [];

            public function handle(Message $message): void
            {
                $this->seen[] = $message->payload;
            }
        };
        $inbox = new InMemoryInbox;
        $dlq = new RecordingDeadLetterQueue;
        $consumer = new MessageConsumer(
            'payments',
            (new HandlerMap)->register('ProcessPayment', $handler),
            $inbox,
            $inbox,
            new RetryPolicy(3, 100),
            $dlq,
            new RecordingSleeper,
            new NullLogger,
            upcasters: self::moneyAsObject(),
        );
        $record = fn (Message $m) => new ConsumedMessage('payment.commands', 0, 1, 'o-1', $m->toJson(), []);

        self::assertSame(ProcessingOutcome::Processed, $consumer->process($record($this->versioned(1, ['amountCents' => 5, 'currency' => 'MXN']))));
        self::assertSame([['amount' => ['cents' => 5, 'currency' => 'MXN']]], $handler->seen);
        self::assertSame(ProcessingOutcome::DeadLettered, $consumer->process($record($this->versioned(7, []))));
    }

    private static function moneyAsObject(): Upcasters
    {
        return (new Upcasters)->register('ProcessPayment', 1, static function (array $p): array {
            $amount = ['cents' => $p['amountCents'] ?? null, 'currency' => $p['currency'] ?? null];
            unset($p['amountCents'], $p['currency']);

            return $p + ['amount' => $amount];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function versioned(int $version, array $payload): Message
    {
        $m = Messages::make('ProcessPayment', 'o-1', $payload);

        return new Message($m->id, $m->type, $m->aggregateId, $payload, $m->source, $m->occurredAt, $m->correlationId, $m->causationId, $version);
    }
}
