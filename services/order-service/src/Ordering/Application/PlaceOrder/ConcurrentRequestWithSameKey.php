<?php

declare(strict_types=1);

namespace Ordering\Application\PlaceOrder;

use RuntimeException;

final class ConcurrentRequestWithSameKey extends RuntimeException {}
