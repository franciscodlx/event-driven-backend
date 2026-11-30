<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('customer_id', 100)->index();
            $table->string('status', 16);
            $table->string('status_reason')->nullable();
            $table->unsignedBigInteger('total_cents');
            $table->char('currency', 3);
            $table->json('items');
            $table->timestampTz('placed_at', 6);
            $table->timestampTz('updated_at', 6);
        });

        Schema::create('order_sagas', function (Blueprint $table): void {
            $table->uuid('order_id')->primary();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->string('state', 32);
            $table->unsignedInteger('step_timeout_seconds');
            $table->timestampTz('deadline_at', 6)->nullable()->index();
            $table->string('failure_reason')->nullable();
            $table->json('history');
            $table->timestampTz('updated_at', 6);
        });

        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->char('fingerprint', 64);
            $table->uuid('order_id');
            $table->timestampTz('created_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('order_sagas');
        Schema::dropIfExists('orders');
    }
};
