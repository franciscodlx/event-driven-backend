<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Messaging\Consumer\HandlerMap;
use Messaging\Support\Clock;
use Messaging\Support\IdGenerator;
use Messaging\Support\TransactionManager;
use OpenTelemetry\API\Globals;
use Ordering\Application\Admission\AdmissionPolicy;
use Ordering\Application\Admission\InFlightOrders;
use Ordering\Application\Monitoring\OrderingStats;
use Ordering\Application\PlaceOrder\IdempotencyKeys;
use Ordering\Application\PlaceOrder\PlaceOrderHandler;
use Ordering\Application\Query\OrderQueries;
use Ordering\Application\Saga\SagaOutcomes;
use Ordering\Application\Saga\SagaReplyHandler;
use Ordering\Application\SagaOutbox;
use Ordering\Domain\OrderRepository;
use Ordering\Domain\Saga\OrderSagaRepository;
use Ordering\Infrastructure\Persistence\CachedInFlightOrders;
use Ordering\Infrastructure\Persistence\DatabaseIdempotencyKeys;
use Ordering\Infrastructure\Persistence\DatabaseInFlightOrders;
use Ordering\Infrastructure\Persistence\DatabaseOrderingStats;
use Ordering\Infrastructure\Persistence\DatabaseOrderQueries;
use Ordering\Infrastructure\Persistence\DatabaseOrderRepository;
use Ordering\Infrastructure\Persistence\DatabaseOrderSagaRepository;
use Ordering\Infrastructure\Telemetry\MetricsSagaOutcomes;
use Ordering\Infrastructure\Telemetry\OrderingMetrics;
use Psr\Log\LoggerInterface;

final class OrderingServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        OrderRepository::class => DatabaseOrderRepository::class,
        OrderSagaRepository::class => DatabaseOrderSagaRepository::class,
        IdempotencyKeys::class => DatabaseIdempotencyKeys::class,
        OrderQueries::class => DatabaseOrderQueries::class,
        OrderingStats::class => DatabaseOrderingStats::class,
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

        $this->app->singleton(AdmissionPolicy::class, fn () => new AdmissionPolicy(
            (int) config('ordering.admission.max_in_flight'),
            (int) config('ordering.admission.drain_per_second'),
        ));
        $this->app->singleton(InFlightOrders::class, fn (Application $app) => new CachedInFlightOrders(
            new DatabaseInFlightOrders($app->make('db')->connection()),
            (int) config('ordering.admission.cache_ms'),
        ));

        $this->app->singleton(SagaOutcomes::class, fn (Application $app) => new MetricsSagaOutcomes(
            Globals::meterProvider(),
            $app->make('db')->connection(),
        ));

        $this->app->singleton(OrderingMetrics::class, fn (Application $app) => new OrderingMetrics(
            Globals::meterProvider(),
            $app->make(OrderingStats::class),
            $app->make(Clock::class),
            $app->make(LoggerInterface::class),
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
