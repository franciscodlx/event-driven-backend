<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Messaging\Outbox\Outbox;
use Messaging\Outbox\OutboxRelay;
use Messaging\Transport\OutboundMessage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Messages;

final class OutboxRelayTest extends FeatureTestCase
{
    #[Test]
    public function it_publishes_pending_messages_in_commit_order_with_the_aggregate_as_key(): void
    {
        $this->placeOrder('key-00000001');
        $this->placeOrder('key-00000002');

        $published = $this->app->make(OutboxRelay::class)->relayOnce();

        self::assertSame(4, $published);
        self::assertSame(['ReserveStock', 'OrderPlaced', 'ReserveStock', 'OrderPlaced'], $this->producer->sentTypes());
        self::assertSame(0, DB::table('outbox_messages')->where('status', 'pending')->count());
        self::assertSame(0, $this->app->make(OutboxRelay::class)->relayOnce(), 'nothing is published twice');
    }

    #[Test]
    public function a_failed_message_holds_back_later_messages_with_the_same_key(): void
    {
        $outbox = $this->app->make(Outbox::class);
        $first = Messages::make('First', 'order-A');
        $second = Messages::make('Second', 'order-A');
        $other = Messages::make('Other', 'order-B');
        foreach ([$first, $second, $other] as $message) {
            $outbox->add('topic', $message);
        }
        $relay = $this->app->make(OutboxRelay::class);

        $this->producer->failures[$first->id] = 'broker unavailable';
        $this->producer->failures[$second->id] = 'broker unavailable';
        $relay->relayOnce();
        unset($this->producer->failures[$first->id], $this->producer->failures[$second->id]);

        // While "First" waits for its retry, "Second" must not overtake it; other keys flow freely.
        $relay->relayOnce();
        self::assertSame(['Other'], $this->producer->sentTypes());

        $this->clock->advance('+2 seconds');
        $relay->relayOnce();
        self::assertSame(['Other', 'First', 'Second'], $this->producer->sentTypes());
        self::assertSame('order-A', $this->producer->sent[1]->key);
        self::assertInstanceOf(OutboundMessage::class, $this->producer->sent[2]);
    }
}
