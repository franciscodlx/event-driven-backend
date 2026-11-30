<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Ordering\Infrastructure\Http\OrderController;

Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
Route::get('/orders/{orderId}', [OrderController::class, 'show'])->whereUuid('orderId')->name('orders.show');
