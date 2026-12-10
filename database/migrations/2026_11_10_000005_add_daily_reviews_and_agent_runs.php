<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('action_events', function (Blueprint $table) {
            $table->string('event_key')->nullable()->unique();
            $table->index(['actor', 'created_at']);
        });
        Schema::create('daily_reviews', function (Blueprint $table) {
            $table->id();
            $table->date('day')->unique();
            $table->json('opening')->nullable();
            $table->json('latest')->nullable();
            $table->text('summary')->nullable();
            $table->text('priorities')->nullable();
            $table->string('summary_version')->nullable();
            $table->timestamps();
        });
        Schema::create('daily_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('occurred_at')->index();
            $table->string('kind');
            $table->string('outcome');
            $table->string('title');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('agent_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('qa_report_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('daily_review_id')->nullable()->constrained()->nullOnDelete();
            $table->string('purpose');
            $table->string('state')->default('queued')->index();
            $table->string('model');
            $table->text('prompt');
            $table->string('workspace');
            $table->string('thread_id')->nullable();
            $table->string('turn_id')->nullable();
            $table->json('progress')->nullable();
            $table->json('pending_request')->nullable();
            $table->json('response')->nullable();
            $table->longText('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_runs');
        Schema::dropIfExists('daily_entries');
        Schema::dropIfExists('daily_reviews');
        Schema::table('action_events', function (Blueprint $table) {
            $table->dropIndex(['actor', 'created_at']);
            $table->dropUnique(['event_key']);
            $table->dropColumn('event_key');
        });
    }
};
