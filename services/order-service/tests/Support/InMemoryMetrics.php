<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenTelemetry\SDK\Metrics\Data\Gauge;
use OpenTelemetry\SDK\Metrics\Data\Histogram;
use OpenTelemetry\SDK\Metrics\Data\HistogramDataPoint;
use OpenTelemetry\SDK\Metrics\Data\NumberDataPoint;
use OpenTelemetry\SDK\Metrics\Data\Sum;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Metrics\TemporalityPreference;

/**
 * Real metrics SDK with an in-memory exporter: collect() and read data points by name/attributes.
 */
final class InMemoryMetrics
{
    public readonly MeterProviderInterface $provider;

    private readonly InMemoryExporter $exporter;

    private readonly ExportingReader $reader;

    public function __construct()
    {
        // Cumulative, like the OTLP → Prometheus pipeline: every collect() sees totals since start.
        $this->exporter = new InMemoryExporter(temporality: TemporalityPreference::cumulative());
        $this->reader = new ExportingReader($this->exporter);
        $this->provider = MeterProvider::builder()->addReader($this->reader)->build();
    }

    /**
     * Sum/gauge value (or histogram count) of the data point of $name whose attributes include $attributes.
     *
     * @param  array<string, string>  $attributes
     */
    public function value(string $name, array $attributes = []): int|float|null
    {
        $this->reader->collect();
        $found = null;
        foreach ($this->exporter->collect(reset: true) as $metric) {
            if ($metric->name !== $name) {
                continue;
            }
            $data = $metric->data;
            if (! $data instanceof Sum && ! $data instanceof Gauge && ! $data instanceof Histogram) {
                continue;
            }
            foreach ($data->dataPoints as $point) {
                /** @var NumberDataPoint|HistogramDataPoint $point */
                if (array_intersect_assoc($attributes, $point->attributes->toArray()) === $attributes) {
                    $found = $point instanceof HistogramDataPoint ? $point->count : $point->value;
                }
            }
        }

        return $found;
    }
}
