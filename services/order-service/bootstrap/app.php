<?php

declare(strict_types=1);

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\TraceRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Ordering\Application\PlaceOrder\IdempotencyKeyReused;
use Ordering\Domain\Exception\InvalidOrderTransition;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Outermost: the span must cover the whole request, including the request-id middleware.
        $middleware->prepend([TraceRequests::class, AssignRequestId::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);
        $exceptions->dontReport([IdempotencyKeyReused::class, InvalidOrderTransition::class]);

        $exceptions->render(fn (IdempotencyKeyReused $e) => response()->json(['message' => $e->getMessage()], 422));
        $exceptions->render(fn (InvalidArgumentException $e) => response()->json(['message' => $e->getMessage()], 422));
        $exceptions->render(fn (InvalidOrderTransition $e) => response()->json(['message' => $e->getMessage()], 409));
    })->create();
