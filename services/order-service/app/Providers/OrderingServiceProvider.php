<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Messaging\Consumer\HandlerMap;
use Messaging\Support\Clock;
use Messaging\Support\IdGenerator;
use Messaging\Support\TransactionManager;
use Ordering\Application\PlaceOrder\IdempotencyKeys;
use Ordering\Application\PlaceOrder\PlaceOrderHandler;
use Ordering\Application\Query\OrderQueries;
use Ordering\Application\Saga\SagaReplyHandler;
use Ordering\Application\SagaOutbox;
use Ordering\Domain\OrderRepository;
use Ordering\Domain\Saga\OrderSagaRepository;
use Ordering\Infrastructure\Persistence\DatabaseIdempotencyKeys;
use Ordering\Infrastructure\Persistence\DatabaseOrderQueries;
use Ordering\Infrastructure\Persistence\DatabaseOrderRepository;
use Ordering\Infrastructure\Persistence\DatabaseOrderSagaRepository;

final class OrderingServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        OrderRepository::class => DatabaseOrderRepository::class,
        OrderSagaRepository::class => DatabaseOrderSagaRepository::class,
        IdempotencyKeys::class => DatabaseIdempotencyKeys::class,
        OrderQueries::class => DatabaseOrderQueries::class,
        SagaOutbox::class => SagaOutbox::class,
    ];

    public function register(): void
    {
        $this->app->singleton(PlaceOrderHandler::class, fn (Application $app) => new PlaceOrderHandler(
            $app->make(OrderRepository::class),
            $app->make(OrderSagaRepository::class),
            $app->make(IdempotencyKeys::class),
            $app->make(SagaOutbox::class),
            $app->make(TransactionManager::class),
            $app->make(IdGenerator::class),
            $app->make(Clock::class),
            (int) config('ordering.saga.step_timeout_seconds'),
        ));
    }

    public function boot(): void
    {
        // Message routing table for this service's consumer group.
        $this->callAfterResolving(HandlerMap::class, function (HandlerMap $handlers, Application $app): void {
            $replies = $app->make(SagaReplyHandler::class);
            foreach (SagaReplyHandler::handledTypes() as $type) {
                $handlers->register($type, $replies);
            }
        });
    }
}
