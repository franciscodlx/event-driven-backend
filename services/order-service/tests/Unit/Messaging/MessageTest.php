<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use Messaging\Exception\MalformedMessage;
use Messaging\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Messages;

final class MessageTest extends TestCase
{
    #[Test]
    public function it_round_trips_through_json(): void
    {
        $original = Messages::make('StockReserved', 'agg-1', ['orderId' => 'agg-1', 'n' => 3]);

        $decoded = Message::fromJson($original->toJson());

        self::assertEquals($original, $decoded);
    }

    #[Test]
    public function empty_payloads_are_serialized_as_objects(): void
    {
        self::assertStringContainsString('"payload":{}', Messages::make('Ping', 'a')->toJson());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'not json' => ['{oops'];
        yield 'not an object' => ['"text"'];
        yield 'missing fields' => ['{"id":"1","type":"X"}'];
        yield 'id is not a uuid' => ['{"id":"1","type":"X","version":1,"source":"s","occurredAt":"2026-01-01T00:00:00Z","aggregateId":"a","correlationId":"a","payload":{}}'];
        yield 'bad date' => ['{"id":"0190c5a4-7b7e-7000-8000-000000000001","type":"X","version":1,"source":"s","occurredAt":"nope","aggregateId":"a","correlationId":"a","payload":{}}'];
    }

    #[Test]
    #[DataProvider('malformed')]
    public function it_rejects_malformed_envelopes(string $json): void
    {
        $this->expectException(MalformedMessage::class);
        Message::fromJson($json);
    }
}
