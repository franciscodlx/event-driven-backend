<?php

declare(strict_types=1);

namespace Messaging\Telemetry;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface as SdkMeterProvider;
use OpenTelemetry\SDK\Trace\TracerProviderInterface as SdkTracerProvider;

/**
 * PHP has no background threads, so the SDK's batch span processor and metric reader only export
 * when something asks them to. Long-running workers (relay, consumer) call:
 *
 * - `flushTraces()` when idle, so traces show up promptly without giving up batching while busy;
 * - `tick()` on every loop iteration, which exports metrics every `OTEL_METRIC_EXPORT_INTERVAL` ms
 *   (that is also when observable gauges are sampled);
 * - `flush()` on shutdown.
 *
 * Without an SDK (tests, telemetry disabled) every call is a no-op.
 */
final class TelemetryFlusher
{
    private float $lastMetricsExportMs;

    public function __construct(
        private readonly TracerProviderInterface $tracers,
        private readonly MeterProviderInterface $meters,
        private readonly int $metricsIntervalMs = 60_000,
    ) {
        $this->lastMetricsExportMs = self::nowMs();
    }

    public static function fromGlobals(): self
    {
        $interval = getenv('OTEL_METRIC_EXPORT_INTERVAL');

        return new self(
            Globals::tracerProvider(),
            Globals::meterProvider(),
            is_numeric($interval) && (int) $interval > 0 ? (int) $interval : 60_000,
        );
    }

    public function flushTraces(): void
    {
        if ($this->tracers instanceof SdkTracerProvider) {
            $this->tracers->forceFlush();
        }
    }

    public function tick(): void
    {
        if (self::nowMs() - $this->lastMetricsExportMs >= $this->metricsIntervalMs) {
            $this->exportMetrics();
        }
    }

    public function flush(): void
    {
        $this->flushTraces();
        $this->exportMetrics();
    }

    private function exportMetrics(): void
    {
        $this->lastMetricsExportMs = self::nowMs();
        if ($this->meters instanceof SdkMeterProvider) {
            $this->meters->forceFlush();
        }
    }

    private static function nowMs(): float
    {
        return hrtime(true) / 1e6;
    }
}
