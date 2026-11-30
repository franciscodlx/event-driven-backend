<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Messaging\Infrastructure\Kafka\KafkaConsumerLoop;

final class ConsumeMessagesCommand extends Command
{
    protected $signature = 'messaging:consume';

    protected $description = 'Consume saga replies from Kafka (idempotent, with retries and DLQ)';

    private bool $stopping = false;

    public function handle(KafkaConsumerLoop $loop): int
    {
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stopping = true;
        });

        /** @var list<string> $topics */
        $topics = config('messaging.consumer.topics');
        $loop->run($topics, fn (): bool => $this->stopping);

        return self::SUCCESS;
    }
}
