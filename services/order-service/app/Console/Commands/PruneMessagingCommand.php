<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Messaging\Inbox\Inbox;
use Messaging\Outbox\OutboxStore;
use Messaging\Support\Clock;

final class PruneMessagingCommand extends Command
{
    protected $signature = 'messaging:prune {--hours= : Retention window (defaults to config)}';

    protected $description = 'Delete published outbox rows and old inbox entries';

    public function handle(OutboxStore $outbox, Inbox $inbox, Clock $clock): int
    {
        $hours = (int) ($this->option('hours') ?? config('messaging.outbox.retention_hours'));
        $before = $clock->now()->modify(sprintf('-%d hours', $hours));

        // Inbox retention must exceed the longest possible redelivery window (Kafka retention).
        $this->info(sprintf(
            'Pruned %d outbox and %d inbox row(s) older than %dh',
            $outbox->prunePublished($before),
            $inbox->pruneProcessedBefore($before),
            $hours,
        ));

        return self::SUCCESS;
    }
}
