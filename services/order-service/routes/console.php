<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('saga:expire')->everyFiveSeconds();
Schedule::command('messaging:prune')->hourly();
