<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Palmistry readings get an AI first draft from the two photos; Acharya Ji's team reviews and approves it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('palm_readings', function (Blueprint $table) {
            $table->dateTime('ai_drafted_at')->nullable();
            $table->string('ai_provider', 60)->nullable();
            $table->string('ai_error', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('palm_readings', function (Blueprint $table) {
            $table->dropColumn(['ai_drafted_at', 'ai_provider', 'ai_error']);
        });
    }
};
