<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store the immutable ticket preview and its decision on the originating chat turn. */
    public function up(): void
    {
        Schema::table('chat_requests', function (Blueprint $table): void {
            $table->json('ticket_proposal')->nullable();
            $table->timestamp('ticket_expires_at')->nullable();
            $table->string('ticket_decision', 10)->nullable();
            $table->string('approved_ticket_number')->nullable();
        });
    }

    /** Remove approval metadata while preserving created tickets. */
    public function down(): void
    {
        Schema::table('chat_requests', function (Blueprint $table): void {
            $table->dropColumn(['ticket_proposal', 'ticket_expires_at', 'ticket_decision', 'approved_ticket_number']);
        });
    }
};
