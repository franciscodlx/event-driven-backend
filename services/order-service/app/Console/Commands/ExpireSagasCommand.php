<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Ordering\Application\Saga\ExpireOverdueSagas;

final class ExpireSagasCommand extends Command
{
    protected $signature = 'saga:expire {--limit=100}';

    protected $description = 'Send a TimedOut signal to sagas whose current step exceeded its deadline';

    public function handle(ExpireOverdueSagas $expire): int
    {
        $count = $expire((int) $this->option('limit'));
        if ($count > 0) {
            $this->info(sprintf('Expired %d saga step(s)', $count));
        }

        return self::SUCCESS;
    }
}
