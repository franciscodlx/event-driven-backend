<?php

declare(strict_types=1);

namespace Messaging\Metrics;

enum RelayOutcome: string
{
    case Published = 'published';
    case RetryScheduled = 'retry_scheduled';
    case Failed = 'failed';
}
