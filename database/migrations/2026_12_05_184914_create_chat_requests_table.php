<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist per-student request keys and completed replies for durable replay. */
    public function up(): void
    {
        Schema::create('chat_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('message_hash', 64);
            $table->text('reply')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'request_id']);
        });
    }

    /** Remove replay records when rolling back this feature. */
    public function down(): void
    {
        Schema::dropIfExists('chat_requests');
    }
};
