<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\MessagingServiceProvider;
use App\Providers\OrderingServiceProvider;

return [
    AppServiceProvider::class,
    MessagingServiceProvider::class,
    OrderingServiceProvider::class,
];
