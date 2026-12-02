// k6 load test of the order API (ADR-0011): constant arrival rate, so a slow system shows up as
// latency and dropped iterations instead of silently lowering the load (closed-model bias).
//   make load RATE=20 DURATION=2m
import http from 'k6/http';
import { check } from 'k6';
import { Counter } from 'k6/metrics';

const BASE_URL = __ENV.BASE_URL || 'http://order-api:8080/api';
const RATE = Number(__ENV.RATE || 20);
const DURATION = __ENV.DURATION || '2m';

// Mostly healthy traffic plus the two business rejections (same mix as the chaos test).
const PAYLOADS = [
  ...Array(8).fill({ customerId: 'cust-1', currency: 'MXN', items: [{ sku: 'SKU-001', quantity: 1, unitPriceCents: 15000 }] }),
  { customerId: 'cust-1', currency: 'MXN', items: [{ sku: 'SKU-002', quantity: 1, unitPriceCents: 2000000 }] },
  { customerId: 'cust-1', currency: 'MXN', items: [{ sku: 'SKU-LIMITED', quantity: 5, unitPriceCents: 1000 }] },
];

const accepted = new Counter('orders_accepted');
const shed = new Counter('orders_shed');

// 429 is the system protecting itself (admission control, ADR-0012), not a failure: it creates nothing and
// the client retries later with the same Idempotency-Key.
http.setResponseCallback(http.expectedStatuses(202, 429));

export const options = {
  scenarios: {
    orders: {
      executor: 'constant-arrival-rate',
      rate: RATE,
      timeUnit: '1s',
      duration: DURATION,
      preAllocatedVUs: Math.max(10, RATE * 2),
      maxVUs: Math.max(50, RATE * 10),
    },
  },
  // The API side of the SLOs: availability 99.9 % and a responsive accept path.
  thresholds: {
    http_req_failed: ['rate<0.001'],
    http_req_duration: ['p(95)<300', 'p(99)<1000'],
    checks: ['rate>0.999'],
    dropped_iterations: ['count<1'],
  },
  summaryTrendStats: ['avg', 'p(50)', 'p(95)', 'p(99)', 'max'],
};

export default function () {
  const body = PAYLOADS[(__VU + __ITER) % PAYLOADS.length];
  const res = http.post(`${BASE_URL}/orders`, JSON.stringify(body), {
    headers: { 'Content-Type': 'application/json', 'Idempotency-Key': `load-${__VU}-${__ITER}-${Date.now()}` },
    tags: { name: 'POST /orders' },
  });
  check(res, { 'accepted (202) or shed (429)': (r) => r.status === 202 || r.status === 429 });
  if (res.status === 202) accepted.add(1);
  if (res.status === 429) shed.add(1);
}

export function handleSummary(data) {
  return { '/results/k6-summary.json': JSON.stringify(data), stdout: textSummary(data) };
}

function textSummary(data) {
  const m = data.metrics;
  const d = m.http_req_duration.values;
  const fmt = (v) => `${v.toFixed(1)} ms`;
  const lines = [
    `  requests: ${m.http_reqs.values.count} (${m.http_reqs.values.rate.toFixed(1)}/s), failed: ${(m.http_req_failed.values.rate * 100).toFixed(3)} %`,
    `  latency: p50 ${fmt(d['p(50)'])} · p95 ${fmt(d['p(95)'])} · p99 ${fmt(d['p(99)'])} · max ${fmt(d.max)}`,
    `  accepted: ${m.orders_accepted ? m.orders_accepted.values.count : 0} · shed with 429: ${m.orders_shed ? m.orders_shed.values.count : 0}`,
    `  dropped iterations: ${m.dropped_iterations ? m.dropped_iterations.values.count : 0}`,
    `  thresholds: ${Object.entries(data.metrics).flatMap(([name, metric]) => Object.entries(metric.thresholds || {}).map(([t, r]) => `${r.ok ? '✓' : '✗'} ${name} ${t}`)).join(' · ')}`,
  ];
  return lines.join('\n') + '\n';
}
