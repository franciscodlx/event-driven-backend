<?php

declare(strict_types=1);

namespace Tests\Support;

use Messaging\Transport\DeliveryReport;
use Messaging\Transport\OutboundMessage;
use Messaging\Transport\Producer;

final class InMemoryProducer implements Producer
{
    /** @var list<OutboundMessage> */
    public array $sent = [];

    /** @var array<string, string> message id => error to simulate */
    public array $failures = [];

    public function send(array $messages): DeliveryReport
    {
        $report = new DeliveryReport;
        foreach ($messages as $message) {
            if (isset($this->failures[$message->id])) {
                $report->fail($message->id, $this->failures[$message->id]);

                continue;
            }
            $this->sent[] = $message;
        }

        return $report;
    }

    /**
     * @return list<string>
     */
    public function sentTypes(?string $topic = null): array
    {
        return array_values(array_map(
            static fn (OutboundMessage $m) => $m->headers['message-type'] ?? '?',
            array_filter($this->sent, static fn (OutboundMessage $m) => $topic === null || $m->topic === $topic),
        ));
    }
}
