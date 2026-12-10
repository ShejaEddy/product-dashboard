<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->string('name')->primary();
            $table->text('secrets')->nullable();
            $table->json('settings')->nullable();
            $table->string('status')->default('setup');
            $table->string('error')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->string('remote_id')->unique();
            $table->string('identifier')->unique();
            $table->string('summary');
            $table->text('description')->nullable();
            $table->string('status')->nullable()->index();
            $table->string('priority')->nullable()->index();
            $table->boolean('resolved')->default(false);
            $table->json('reporter')->nullable();
            $table->json('assignee')->nullable();
            $table->json('tags')->nullable();
            $table->json('payload');
            $table->json('comments')->nullable();
            $table->json('activities')->nullable();
            $table->timestamp('source_created_at');
            $table->timestamp('source_updated_at')->index();
            $table->timestamp('synced_at');
            $table->string('version', 64);
            $table->string('reviewed_version', 64)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('next_actor')->default('Unclear')->index();
            $table->text('action_evidence')->nullable();
            $table->string('action_version', 64)->nullable();
            $table->text('notes')->nullable();
            $table->text('draft')->nullable();
            $table->boolean('priority_review')->default(false);
            $table->json('impact')->nullable();
            $table->timestamps();
        });
        Schema::create('mail_messages', function (Blueprint $table) {
            $table->id();
            $table->string('remote_id')->unique();
            $table->string('thread_id')->index();
            $table->string('message_id')->nullable();
            $table->string('subject');
            $table->text('sender');
            $table->json('recipients')->nullable();
            $table->longText('body');
            $table->json('attachments')->nullable();
            $table->timestamp('received_at');
            $table->boolean('selected')->default(false)->index();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('mail_message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind');
            $table->json('data');
            $table->json('baseline')->nullable();
            $table->string('state')->default('draft')->index();
            $table->text('result')->nullable();
            $table->timestamps();
        });
        Schema::create('reminder_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->string('request_id');
            $table->text('evidence');
            $table->timestamp('requested_at');
            $table->timestamp('due_at')->index();
            $table->unsignedInteger('interval_days')->default(7);
            $table->unsignedInteger('max_reminders')->default(2);
            $table->string('delivery_time')->default('09:00');
            $table->json('channels');
            $table->string('recipient_id');
            $table->string('recipient_email')->nullable();
            $table->boolean('identity_verified')->default(false);
            $table->string('status')->default('draft')->index();
            $table->text('template');
            $table->unsignedInteger('cycle')->default(1);
            $table->timestamp('snoozed_until')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->unique(['ticket_id', 'request_id']);
        });
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reminder_rule_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('cycle');
            $table->string('channel');
            $table->string('status');
            $table->string('remote_id')->nullable();
            $table->string('message_id')->nullable();
            $table->text('detail')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['reminder_rule_id', 'cycle', 'channel']);
        });
        Schema::create('qa_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->string('mode');
            $table->string('verdict');
            $table->json('report');
            $table->timestamps();
        });
        Schema::create('action_events', function (Blueprint $table) {
            $table->id();
            $table->string('actor');
            $table->string('action');
            $table->string('subject')->nullable();
            $table->string('result');
            $table->json('evidence')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('preferences', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['preferences', 'action_events', 'qa_reports', 'deliveries', 'reminder_rules', 'proposals', 'mail_messages', 'tickets', 'integrations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
