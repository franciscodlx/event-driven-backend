<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Ordering\Application\Admission\AdmissionPolicy;
use Ordering\Application\Admission\InFlightOrders;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sheds new orders with 429 + Retry-After when too many are in flight (ADR-0012). Retrying with the same
 * Idempotency-Key is always safe: a shed request created nothing.
 */
final readonly class AdmissionControl
{
    public function __construct(
        private AdmissionPolicy $policy,
        private InFlightOrders $inFlight,
        private LoggerInterface $logger,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $decision = $this->policy->decide($this->inFlight->count());
        if ($decision->admitted) {
            /** @var Response */
            return $next($request);
        }

        $this->logger->warning('Order shed by admission control', [
            'inFlight' => $decision->inFlight,
            'retryAfterSeconds' => $decision->retryAfterSeconds,
        ]);

        return response()->json([
            'type' => 'about:blank',
            'title' => 'Too many orders in progress',
            'status' => Response::HTTP_TOO_MANY_REQUESTS,
            'detail' => 'The order was not created. Retry with the same Idempotency-Key after Retry-After seconds.',
        ], Response::HTTP_TOO_MANY_REQUESTS, [
            'Retry-After' => (string) $decision->retryAfterSeconds,
            'Content-Type' => 'application/problem+json',
        ]);
    }
}
