<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reminder_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('purpose');
            $table->json('tickets');
            $table->unsignedInteger('quiet_days')->default(3);
            $table->unsignedInteger('interval_days')->default(3);
            $table->string('clock')->default('reply');
            $table->string('delivery_time')->default('09:00');
            $table->string('mode')->default('prepare');
            $table->boolean('enabled')->default(false);
            $table->text('template');
            $table->json('outcomes')->nullable();
            $table->unsignedInteger('cursor')->default(0);
            $table->timestamp('next_run_at')->index();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
        Schema::table('reminder_rules', function (Blueprint $table) {
            $table->foreignId('reminder_schedule_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reminder_rules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reminder_schedule_id');
        });
        Schema::dropIfExists('reminder_schedules');
    }
};
