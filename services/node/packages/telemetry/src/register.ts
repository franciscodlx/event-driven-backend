/**
 * OpenTelemetry bootstrap. Preload it so instrumentation is in place before the app imports
 * `pg` or `http`:
 *
 *   node --import @edb/telemetry/register dist/main.js
 *
 * Everything is configured through the standard OTEL_* variables (OTEL_SERVICE_NAME,
 * OTEL_EXPORTER_OTLP_ENDPOINT, OTEL_SDK_DISABLED, …). The libraries themselves only depend on
 * `@opentelemetry/api`, which stays a no-op when this file is not loaded (tests, local scripts).
 */
import { diag } from '@opentelemetry/api';
import { register } from 'node:module';

register('@opentelemetry/instrumentation/hook.mjs', import.meta.url);

const { NodeSDK } = await import('@opentelemetry/sdk-node');
const { OTLPTraceExporter } = await import('@opentelemetry/exporter-trace-otlp-proto');
const { OTLPMetricExporter } = await import('@opentelemetry/exporter-metrics-otlp-proto');
const { PeriodicExportingMetricReader } = await import('@opentelemetry/sdk-metrics');
const { HttpInstrumentation } = await import('@opentelemetry/instrumentation-http');
const { PgInstrumentation } = await import('@opentelemetry/instrumentation-pg');

const PROBES = new Set(['/health', '/ready']);

// Metrics are pushed over OTLP like traces (the collector exposes them to Prometheus). Same knobs as
// the PHP SDK: OTEL_METRICS_EXPORTER=none disables them, OTEL_METRIC_EXPORT_INTERVAL sets the period.
const metricsEnabled = (process.env.OTEL_METRICS_EXPORTER ?? 'otlp') !== 'none';
const exportIntervalMillis = Number(process.env.OTEL_METRIC_EXPORT_INTERVAL) || 60_000;

const sdk = new NodeSDK({
  traceExporter: new OTLPTraceExporter(),
  metricReaders: metricsEnabled
    ? [new PeriodicExportingMetricReader({ exporter: new OTLPMetricExporter(), exportIntervalMillis })]
    : [],
  instrumentations: [
    new HttpInstrumentation({
      // Liveness/readiness probes every few seconds are noise, not traffic.
      ignoreIncomingRequestHook: (request) => PROBES.has(request.url ?? ''),
    }),
    // Only inside an existing span (message processing, HTTP request): the outbox relay polls
    // several times per second and would otherwise flood the backend with root spans.
    new PgInstrumentation({ requireParentSpan: true }),
  ],
});

sdk.start();

let stopping = false;
const shutdown = (): void => {
  if (stopping) return;
  stopping = true;
  // Flush buffered spans; the application's own shutdown handler decides when to exit.
  sdk.shutdown().catch((error: unknown) => diag.error('OpenTelemetry shutdown failed', error));
};
process.once('SIGTERM', shutdown);
process.once('SIGINT', shutdown);
