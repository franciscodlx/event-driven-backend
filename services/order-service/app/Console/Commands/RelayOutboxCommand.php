<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Messaging\Metrics\MessagingMetrics;
use Messaging\Outbox\OutboxMonitor;
use Messaging\Outbox\OutboxRelay;
use Messaging\Support\Clock;
use Messaging\Support\Sleeper;
use Messaging\Telemetry\TelemetryFlusher;
use Ordering\Infrastructure\Telemetry\OrderingMetrics;
use Psr\Log\LoggerInterface;
use Throwable;

final class RelayOutboxCommand extends Command
{
    protected $signature = 'outbox:relay {--once : Relay a single batch and exit}';

    protected $description = 'Publish pending transactional-outbox messages to Kafka';

    private bool $stopping = false;

    public function handle(OutboxRelay $relay, Sleeper $sleeper, TelemetryFlusher $telemetry): int
    {
        if ($this->option('once')) {
            $this->info(sprintf('Published %d message(s)', $relay->relayOnce()));
            $telemetry->flush();

            return self::SUCCESS;
        }

        $this->observeDatabaseGauges();
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stopping = true;
        });
        $idleMs = (int) config('messaging.outbox.poll_interval_ms');
        $this->components->info('Outbox relay running');

        while (! $this->stopping) {
            try {
                // Drain quickly while there is backlog; back off when idle.
                if ($relay->relayOnce() === 0) {
                    $telemetry->flushTraces(); // idle: export the spans of the last batches
                    $sleeper->sleepMs($idleMs);
                }
            } catch (Throwable $e) {
                report($e);
                $sleeper->sleepMs($idleMs * 5);
            }
            $telemetry->tick();
        }

        $telemetry->flush();

        return self::SUCCESS;
    }

    /**
     * The relay is the one long-running process per database, so it samples the DB-derived gauges
     * (outbox backlog, orders, sagas) on each metrics export (ADR-0007).
     */
    private function observeDatabaseGauges(): void
    {
        $this->laravel->make(MessagingMetrics::class)->observeOutbox(
            $this->laravel->make(OutboxMonitor::class),
            $this->laravel->make(Clock::class),
            $this->laravel->make(LoggerInterface::class),
        );
        $this->laravel->make(OrderingMetrics::class)->observe();
    }
}
