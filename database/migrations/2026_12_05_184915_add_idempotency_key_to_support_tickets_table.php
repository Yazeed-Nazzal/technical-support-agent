<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Allow one AI ticket per student and trusted operation key, preserving legacy rows. */
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->string('idempotency_key', 64)->nullable();
            $table->unique(['user_id', 'idempotency_key']);
        });
    }

    /** Remove ticket deduplication metadata without deleting tickets. */
    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
    }
};
