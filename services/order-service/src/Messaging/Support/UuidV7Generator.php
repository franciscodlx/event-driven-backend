<?php

declare(strict_types=1);

namespace Messaging\Support;

use Ramsey\Uuid\Uuid;

/**
 * Time-ordered UUIDs keep B-tree indexes compact and make ids roughly sortable by creation.
 */
final class UuidV7Generator implements IdGenerator
{
    public function generate(): string
    {
        return Uuid::uuid7()->toString();
    }
}
