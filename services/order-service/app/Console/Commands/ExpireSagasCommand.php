<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Messaging\Support\Sleeper;
use Messaging\Telemetry\TelemetryFlusher;
use Ordering\Application\Saga\ExpireOverdueSagas;
use Throwable;

/**
 * Enforces saga step timeouts. `--watch` runs it as a long-lived worker (like the outbox relay):
 * a fixed-interval loop that does not depend on wall-clock minutes, so clock jumps (NTP, a paused VM)
 * cannot stall it — unlike sub-minute tasks of `schedule:work` (ADR-0009).
 */
final class ExpireSagasCommand extends Command
{
    protected $signature = 'saga:expire {--limit=100} {--watch : Keep running, checking every SAGA_EXPIRE_INTERVAL_MS}';

    protected $description = 'Send a TimedOut signal to sagas whose current step exceeded its deadline';

    private bool $stopping = false;

    public function handle(ExpireOverdueSagas $expire, Sleeper $sleeper, TelemetryFlusher $telemetry): int
    {
        $limit = (int) $this->option('limit');
        if (! $this->option('watch')) {
            $this->report($expire($limit));

            return self::SUCCESS;
        }

        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stopping = true;
        });
        $intervalMs = (int) config('ordering.saga.expire_interval_ms');
        $this->components->info(sprintf('Saga expirer running (every %d ms)', $intervalMs));

        while (! $this->stopping) {
            try {
                // A full batch means there may be more overdue sagas: go again without waiting.
                $expired = $expire($limit);
                $this->report($expired);
                if ($expired < $limit) {
                    $telemetry->flushTraces();
                    $sleeper->sleepMs($intervalMs);
                }
            } catch (Throwable $e) {
                report($e);
                $sleeper->sleepMs($intervalMs * 5);
            }
            $telemetry->tick();
        }
        $telemetry->flush();

        return self::SUCCESS;
    }

    private function report(int $count): void
    {
        if ($count > 0) {
            $this->info(sprintf('Expired %d saga step(s)', $count));
        }
    }
}
