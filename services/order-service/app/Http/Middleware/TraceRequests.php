<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * SERVER span for every HTTP request, continuing an incoming W3C `traceparent` when present.
 * The span is active while the request runs, so outbox messages written by the use case carry it,
 * and the trace id is returned in `X-Trace-Id` to look the request up in Jaeger.
 */
final class TraceRequests
{
    public const string TRACE_HEADER = 'X-Trace-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $parent = Globals::propagator()->extract($request->headers->all());
        $span = Globals::tracerProvider()->getTracer('edb.http')
            ->spanBuilder($request->method() ?: 'HTTP') // refined to "METHOD /route" once routed
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setParent($parent)
            ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $request->method())
            ->setAttribute(UrlAttributes::URL_PATH, '/'.ltrim($request->path(), '/'))
            ->startSpan();
        $scope = $span->activate();

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());
            throw $e;
        } finally {
            $scope->detach();
            if (isset($response)) {
                $this->describe($span, $request, $response);
            }
            $span->end();
        }

        if ($span->getContext()->isValid()) {
            $response->headers->set(self::TRACE_HEADER, $span->getContext()->getTraceId());
        }

        return $response;
    }

    private function describe(SpanInterface $span, Request $request, Response $response): void
    {
        $route = $request->route();
        if ($route instanceof Route) {
            $template = '/'.ltrim($route->uri(), '/');
            $span->updateName($request->method().' '.$template);
            $span->setAttribute(HttpAttributes::HTTP_ROUTE, $template);
        }
        $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $response->getStatusCode());
        if ($response->getStatusCode() >= 500) {
            $span->setStatus(StatusCode::STATUS_ERROR);
        }
    }
}
