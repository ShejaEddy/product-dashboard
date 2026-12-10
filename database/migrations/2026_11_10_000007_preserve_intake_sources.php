<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('subject');
            $table->text('sender');
            $table->text('reference')->nullable();
            $table->longText('text');
            $table->binary('raw_email')->nullable();
            $table->json('attachments')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::table('proposals', function (Blueprint $table) {
            $table->foreignUuid('intake_source_id')->nullable()->constrained('intake_sources')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropForeign(['intake_source_id']);
            $table->dropColumn('intake_source_id');
        });
        Schema::dropIfExists('intake_sources');
    }
};
