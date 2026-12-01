<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Messaging\Outbox\OutboxRelay;
use Messaging\Support\Sleeper;
use Messaging\Tracing\MessageTracing;
use Throwable;

final class RelayOutboxCommand extends Command
{
    protected $signature = 'outbox:relay {--once : Relay a single batch and exit}';

    protected $description = 'Publish pending transactional-outbox messages to Kafka';

    private bool $stopping = false;

    public function handle(OutboxRelay $relay, Sleeper $sleeper, MessageTracing $tracing): int
    {
        if ($this->option('once')) {
            $this->info(sprintf('Published %d message(s)', $relay->relayOnce()));
            $tracing->flush();

            return self::SUCCESS;
        }

        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stopping = true;
        });
        $idleMs = (int) config('messaging.outbox.poll_interval_ms');
        $this->components->info('Outbox relay running');

        while (! $this->stopping) {
            try {
                // Drain quickly while there is backlog; back off when idle.
                if ($relay->relayOnce() === 0) {
                    $tracing->flush(); // idle: export the spans of the last batches
                    $sleeper->sleepMs($idleMs);
                }
            } catch (Throwable $e) {
                report($e);
                $sleeper->sleepMs($idleMs * 5);
            }
        }

        $tracing->flush();

        return self::SUCCESS;
    }
}
