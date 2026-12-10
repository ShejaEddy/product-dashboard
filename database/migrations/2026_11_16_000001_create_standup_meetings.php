<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_reminders', function (Blueprint $table) {
            $table->string('origin_key')->nullable()->unique();
        });
        Schema::create('standup_meetings', function (Blueprint $table) {
            $table->id();
            $table->date('day')->unique();
            $table->text('agenda')->default('');
            $table->timestamp('shared_at')->nullable();
            $table->string('shared_hash')->nullable();
            $table->timestamps();
        });
        Schema::create('standup_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained('standup_meetings')->cascadeOnDelete();
            $table->string('topic_key');
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('owner');
            $table->text('question');
            $table->text('decision')->nullable();
            $table->string('outcome')->default('pending');
            $table->date('due_at')->nullable();
            $table->timestamp('discussed_at')->nullable();
            $table->json('source')->nullable();
            $table->timestamps();
            $table->unique(['meeting_id', 'topic_key']);
            $table->index(['topic_key', 'meeting_id']);
        });
        DB::table('tickets')->select(['id', 'identifier', 'notes'])->whereNotNull('notes')->where('notes', '!=', '')->orderBy('id')->chunkById(100, function ($tickets) {
            DB::table('personal_reminders')->insert($tickets->map(fn ($ticket) => [
                'origin_key' => 'ticket-notes:'.$ticket->id, 'title' => $ticket->identifier.' · Review saved reminder', 'notes' => $ticket->notes,
                'source_url' => url('/tickets/'.$ticket->identifier), 'due_at' => now()->timezone('Africa/Kigali')->addDay()->setTime(9, 0)->utc(),
                'interval_days' => 3, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ])->all());
        });
        DB::table('daily_entries')->select(['id', 'title', 'notes'])->where('kind', 'note')->orderBy('id')->chunkById(100, function ($entries) {
            DB::table('personal_reminders')->insert($entries->map(fn ($entry) => [
                'origin_key' => 'daily-note:'.$entry->id, 'title' => $entry->title, 'notes' => $entry->notes,
                'due_at' => now()->timezone('Africa/Kigali')->addDay()->setTime(9, 0)->utc(), 'interval_days' => 3,
                'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('standup_items');
        Schema::dropIfExists('standup_meetings');
        Schema::table('personal_reminders', function (Blueprint $table) {
            $table->dropUnique(['origin_key']);
            $table->dropColumn('origin_key');
        });
    }
};
