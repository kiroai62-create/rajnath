<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI usage (Admin › AI assistant): one row per provider per India-time day with calls and tokens,
 * used for the daily token limit of each provider, and a short log of every AI call (kept 30 days).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('provider', 40);
            $table->unsignedInteger('calls')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->unsignedBigInteger('tokens_in')->default(0);
            $table->unsignedBigInteger('tokens_out')->default(0);
            $table->timestamps();
            $table->unique(['day', 'provider']);
        });

        Schema::create('ai_call_log', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 40);
            $table->string('model', 120)->nullable();
            $table->string('purpose', 20)->default('general');
            $table->string('status', 10);           // ok | limit | error
            $table->unsignedInteger('tokens_in')->nullable();
            $table->unsignedInteger('tokens_out')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('error', 255)->nullable();
            $table->dateTime('created_at');
            $table->index('created_at');
            $table->index(['provider', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_call_log');
        Schema::dropIfExists('ai_usage_daily');
    }
};
