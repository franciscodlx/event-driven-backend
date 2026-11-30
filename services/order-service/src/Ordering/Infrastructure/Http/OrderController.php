<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Http;

use Illuminate\Http\JsonResponse;
use Ordering\Application\PlaceOrder\PlaceOrderHandler;
use Ordering\Application\Query\OrderQueries;
use Symfony\Component\HttpFoundation\Response;

final readonly class OrderController
{
    public function __construct(
        private PlaceOrderHandler $placeOrder,
        private OrderQueries $queries,
    ) {}

    /**
     * 202 Accepted: the order exists, but its outcome is decided asynchronously by the saga.
     */
    public function store(PlaceOrderRequest $request): JsonResponse
    {
        $result = $this->placeOrder->handle($request->toCommand());

        return response()
            ->json(['data' => $this->queries->findOrder($result->orderId)], Response::HTTP_ACCEPTED)
            ->header('Location', route('orders.show', ['orderId' => $result->orderId]))
            ->header('Idempotent-Replayed', $result->replayed ? 'true' : 'false');
    }

    public function show(string $orderId): JsonResponse
    {
        $order = $this->queries->findOrder($orderId);
        abort_if($order === null, Response::HTTP_NOT_FOUND, 'Order not found');

        return response()->json(['data' => $order]);
    }
}
