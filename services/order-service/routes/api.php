<?php

declare(strict_types=1);

use App\Http\Middleware\AdmissionControl;
use Illuminate\Support\Facades\Route;
use Ordering\Infrastructure\Http\OrderController;

Route::post('/orders', [OrderController::class, 'store'])->middleware(AdmissionControl::class)->name('orders.store');
Route::get('/orders/{orderId}', [OrderController::class, 'show'])->whereUuid('orderId')->name('orders.show');
