<?php

declare(strict_types=1);

namespace Messaging\Infrastructure\Database;

use Illuminate\Database\ConnectionInterface;
use Messaging\Support\TransactionManager;

final readonly class DatabaseTransactionManager implements TransactionManager
{
    public function __construct(private ConnectionInterface $db) {}

    public function run(callable $work): mixed
    {
        return $this->db->transaction(static fn () => $work());
    }
}
