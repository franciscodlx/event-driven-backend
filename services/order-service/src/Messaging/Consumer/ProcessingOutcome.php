<?php

declare(strict_types=1);

namespace Messaging\Consumer;

enum ProcessingOutcome: string
{
    case Processed = 'processed';
    case Duplicate = 'duplicate';
    case Ignored = 'ignored';
    case DeadLettered = 'dead_lettered';
}
