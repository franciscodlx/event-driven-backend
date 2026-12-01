<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use OpenTelemetry\API\Trace\Span;

/**
 * Adds the active trace/span ids to every log record, so logs and traces can be correlated
 * (same field names as the Node services' pino mixin).
 */
final class AddTraceContext implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $context = Span::getCurrent()->getContext();
        if (! $context->isValid()) {
            return $record;
        }

        return $record->with(extra: $record->extra + [
            'traceId' => $context->getTraceId(),
            'spanId' => $context->getSpanId(),
        ]);
    }
}
