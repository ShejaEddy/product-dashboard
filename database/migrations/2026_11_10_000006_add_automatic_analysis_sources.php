<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->foreignUuid('ai_review_id')->nullable()->constrained('ai_reviews')->nullOnDelete();
        });
        Schema::create('ai_review_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('ai_review_id')->constrained('ai_reviews')->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->string('source_key', 64)->unique();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_review_sources');
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->dropForeign(['ai_review_id']);
            $table->dropColumn('ai_review_id');
        });
    }
};
