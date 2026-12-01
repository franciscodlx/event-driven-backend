<?php

declare(strict_types=1);

namespace Messaging\Consumer;

use Messaging\Exception\MalformedMessage;
use Messaging\Exception\NonRetryable;
use Messaging\Exception\UnsupportedMessageVersion;
use Messaging\Inbox\Inbox;
use Messaging\Message;
use Messaging\Metrics\MessagingMetrics;
use Messaging\RetryPolicy;
use Messaging\Support\Sleeper;
use Messaging\Support\TransactionManager;
use Messaging\Tracing\MessageTracing;
use Messaging\Versioning\Upcasters;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Transport-agnostic consumption pipeline:
 *
 *   decode → route → [transaction: inbox dedupe + handler] → retry with backoff → DLQ
 *
 * Retries are blocking (in-place) on purpose: the partition is not advanced until the message is
 * either processed or parked, which preserves per-aggregate ordering. They are bounded by the
 * retry policy so a poison message cannot stall the partition forever.
 *
 * Every outcome is measured (`messaging.process.duration`, ADR-0007).
 *
 * Processing runs inside a CONSUMER span that continues the producer's trace; it is the active span
 * while the handler runs, so messages the handler writes to the outbox join the same trace.
 */
final readonly class MessageConsumer
{
    public function __construct(
        private string $consumerName,
        private HandlerMap $handlers,
        private Inbox $inbox,
        private TransactionManager $transactions,
        private RetryPolicy $retryPolicy,
        private DeadLetterQueue $deadLetters,
        private Sleeper $sleeper,
        private LoggerInterface $logger,
        private ?MessageTracing $tracing = null,
        private ?MessagingMetrics $metrics = null,
        private ?Upcasters $upcasters = null,
    ) {}

    public function process(ConsumedMessage $raw): ProcessingOutcome
    {
        $startedAt = hrtime(true);
        $span = ($this->tracing ?? MessageTracing::disabled())->startProcess($raw, $this->consumerName);
        $scope = $span->activate();
        try {
            $outcome = $this->processWithin($span, $raw);
            $span->setAttribute('edb.processing.outcome', $outcome->value);
            $this->metrics?->recordProcessed($raw, $this->consumerName, $outcome, (hrtime(true) - $startedAt) / 1e9);

            return $outcome;
        } catch (Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());

            throw $e;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    private function processWithin(SpanInterface $span, ConsumedMessage $raw): ProcessingOutcome
    {
        try {
            $message = Message::fromJson($raw->body);
        } catch (MalformedMessage $e) {
            return $this->deadLetter($span, $raw, $e, 1, $raw->logContext());
        }

        $span->setAttribute('edb.message.version', $message->version);
        try {
            $received = $message->version;
            $message = ($this->upcasters ?? new Upcasters)->upcast($message);
            if ($message->version !== $received) {
                $span->setAttribute('edb.message.upcasted_from', $received);
            }
        } catch (UnsupportedMessageVersion $e) {
            return $this->deadLetter($span, $raw, $e, 1, $message->logContext() + $raw->logContext());
        }

        $context = $message->logContext() + $raw->logContext();
        $handler = $this->handlers->find($message->type);
        if ($handler === null) {
            $this->logger->debug('No handler for message type; skipping', $context);

            return ProcessingOutcome::Ignored;
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $outcome = $this->transactions->run(function () use ($message, $handler): ProcessingOutcome {
                    if (! $this->inbox->markAsProcessed($message->id, $this->consumerName)) {
                        return ProcessingOutcome::Duplicate;
                    }
                    $handler->handle($message);

                    return ProcessingOutcome::Processed;
                });

                $this->logger->info($outcome === ProcessingOutcome::Duplicate
                    ? 'Duplicate message skipped (already processed)'
                    : 'Message processed', $context + ['attempt' => $attempt]);

                return $outcome;
            } catch (Throwable $e) {
                if ($e instanceof NonRetryable || ! $this->retryPolicy->canRetry($attempt)) {
                    return $this->deadLetter($span, $raw, $e, $attempt, $context);
                }

                $delayMs = $this->retryPolicy->delayMs($attempt);
                $this->metrics?->recordRetry($raw, $this->consumerName);
                $span->addEvent('retry', ['attempt' => $attempt, 'retryInMs' => $delayMs, 'error' => $e->getMessage()]);
                $this->logger->warning('Message handling failed; retrying', $context + [
                    'attempt' => $attempt,
                    'retryInMs' => $delayMs,
                    'error' => $e->getMessage(),
                ]);
                $this->sleeper->sleepMs($delayMs);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function deadLetter(SpanInterface $span, ConsumedMessage $raw, Throwable $reason, int $attempts, array $context): ProcessingOutcome
    {
        $span->recordException($reason, ['attempts' => $attempts]);
        $span->setStatus(StatusCode::STATUS_ERROR, 'dead-lettered: '.$reason->getMessage());
        $this->deadLetters->park($raw, $reason, $attempts);
        $this->logger->error('Message sent to dead-letter topic', $context + [
            'attempts' => $attempts,
            'errorClass' => $reason::class,
            'error' => $reason->getMessage(),
        ]);

        return ProcessingOutcome::DeadLettered;
    }
}
