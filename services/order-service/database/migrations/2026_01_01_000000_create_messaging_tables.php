<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transactional outbox + idempotent-consumer inbox (same schema as the Node services).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_messages', function (Blueprint $table): void {
            $table->bigIncrements('sequence');          // commit order → publish order
            $table->uuid('id')->unique();               // = envelope id = consumers' dedupe key
            $table->string('topic');
            $table->string('message_key');              // Kafka record key (aggregate id)
            $table->string('type');
            $table->json('payload');                    // full envelope
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at', 6);
            $table->text('last_error')->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('published_at', 6)->nullable();

            $table->index(['status', 'available_at']);
            $table->index(['message_key', 'status']);
        });

        Schema::create('inbox_messages', function (Blueprint $table): void {
            $table->uuid('message_id');
            $table->string('consumer');
            $table->timestampTz('processed_at', 6)->index();

            $table->primary(['message_id', 'consumer']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_messages');
        Schema::dropIfExists('outbox_messages');
    }
};
