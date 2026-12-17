<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where an enquiry came from (website, app, whatsapp, justdial, phone, walk-in…) and the lead id at the source. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->string('source', 20)->default('website')->after('user_id');
            $table->string('source_ref', 80)->nullable()->after('source');
            $table->unique(['source', 'source_ref']);
            $table->index(['source', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropUnique(['source', 'source_ref']);
            $table->dropIndex(['source', 'created_at']);
            $table->dropColumn(['source', 'source_ref']);
        });
    }
};
