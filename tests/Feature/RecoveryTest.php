<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\ReminderRule;
use App\Models\ReminderSchedule;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecoveryTest extends TestCase
{
    public function test_consistent_backup_restore_and_workspace_migration_rollback(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bildau-recovery-');
        $original = config('database.connections.sqlite.database');
        $name = 'recovery-test-'.bin2hex(random_bytes(6));
        $backup = storage_path('app/private/backups/'.$name.'.sqlite');
        DB::purge('sqlite');
        config(['database.connections.sqlite.database' => $path]);
        try {
            Artisan::call('migrate', ['--force' => true]);
            User::create(['name' => 'Recovery fixture', 'email' => 'restore@example.test', 'password' => 'synthetic-passphrase']);
            Integration::create(['name' => 'youtrack', 'secrets' => ['token' => 'synthetic-restore-secret'], 'settings' => ['project' => ['id' => '0-1']]]);
            DB::table('draft_images')->insert(['id' => '00000000-0000-4000-8000-000000000001', 'name' => 'recovery.png', 'mime' => 'image/png', 'content' => 'synthetic-image-bytes', 'created_at' => now()]);
            DB::table('daily_reviews')->insert(['day' => '2026-11-10', 'summary' => 'Saved daily facts', 'created_at' => now(), 'updated_at' => now()]);
            $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));
            $peer = new \PDO('sqlite:'.$path);
            $peer->exec('PRAGMA busy_timeout = 1');
            DB::transaction(function () use ($peer) {
                $this->assertSame('Saved daily facts', DB::table('daily_reviews')->value('summary'));
                $this->assertSame('Saved daily facts', $peer->query('SELECT summary FROM daily_reviews')->fetchColumn(), 'WAL readers remain available while a write transaction is reserved.');
                try {
                    $peer->exec("UPDATE daily_reviews SET summary = 'Concurrent write'");
                    $this->fail('Another writer must wait before the first transaction reads and writes.');
                } catch (\PDOException $error) {
                    $this->assertSame(5, $error->errorInfo[1]);
                }
                DB::table('daily_reviews')->update(['summary' => 'Saved daily facts']);
            });
            $this->assertSame(1, $peer->exec("UPDATE daily_reviews SET summary = 'Saved daily facts'"), 'The next writer proceeds after commit.');
            $peer = null;
            DB::table('daily_entries')->insert(['title' => 'Outside work', 'kind' => 'meeting', 'outcome' => 'done', 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('agent_runs')->insert(['id' => '00000000-0000-4000-8000-000000000002', 'purpose' => 'daily_summary', 'state' => 'completed', 'model' => 'synthetic-model', 'prompt' => 'Saved private question', 'workspace' => '/tmp/workspace', 'result' => 'Saved findings', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('intake_sources')->insert(['id' => '00000000-0000-4000-8000-000000000003', 'subject' => 'Original email', 'sender' => 'reporter@example.test', 'reference' => 'Synthetic source', 'text' => 'Original request', 'raw_email' => 'Original raw message', 'attachments' => '[]', 'created_at' => now()]);
            DB::table('personal_reminders')->insert(['title' => 'Pre-ticket contact', 'due_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $ticket = Ticket::create(['remote_id' => 'rollback-ticket', 'identifier' => 'REQ-ROLLBACK', 'summary' => 'Retained reminder history', 'payload' => [], 'source_created_at' => now(), 'source_updated_at' => now(), 'synced_at' => now(), 'version' => str_repeat('a', 64)]);
            $ticket->update(['notes' => 'Original private reminder text']);
            $this->artisan('migrate:rollback', ['--step' => 2, '--force' => true])->assertSuccessful();
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $this->assertDatabaseHas('personal_reminders', ['origin_key' => 'ticket-notes:'.$ticket->id, 'notes' => 'Original private reminder text']);
            $this->assertSame('Original private reminder text', $ticket->fresh()->notes);
            $schedule = ReminderSchedule::create(['name' => 'Rollback schedule', 'purpose' => 'Retained purpose', 'tickets' => [], 'template' => 'Saved wording', 'next_run_at' => now()]);
            $rule = ReminderRule::create(['ticket_id' => $ticket->id, 'reminder_schedule_id' => $schedule->id, 'request_id' => 'manual:rollback', 'evidence' => 'Retained purpose', 'requested_at' => now(), 'due_at' => now()->addDays(3), 'channels' => ['manual_email'], 'recipient_id' => 'synthetic-reporter', 'template' => 'Saved wording', 'sent_at' => now(), 'status' => 'waiting']);
            DB::table('deliveries')->insert(['reminder_rule_id' => $rule->id, 'cycle' => 1, 'channel' => 'smtp', 'status' => 'accepted', 'delivered_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $this->artisan('dashboard:backup', ['name' => $name])->assertSuccessful();
            $this->assertFileExists($backup);
            $snapshot = new \PDO('sqlite:'.$backup);
            $this->assertSame('ok', $snapshot->query('PRAGMA integrity_check')->fetchColumn());
            $this->assertStringNotContainsString('synthetic-restore-secret', $snapshot->query('SELECT secrets FROM integrations')->fetchColumn());
            $snapshot = null;
            $removed = Ticket::create(['remote_id' => 'removed-ticket', 'identifier' => 'REQ-REMOVED', 'summary' => 'Removed in YouTrack', 'payload' => [], 'source_created_at' => now(), 'source_updated_at' => now(), 'synced_at' => now(), 'version' => str_repeat('r', 64)]);
            $removed->delete();
            $this->assertNull(Ticket::find($removed->id));
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('tickets', 'deleted_at'));
            $this->assertDatabaseHas('tickets', ['id' => $removed->id, 'identifier' => 'REQ-REMOVED']);
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('standup_meetings'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('personal_reminders', 'origin_key'));
            $this->assertDatabaseHas('personal_reminders', ['title' => 'Pre-ticket contact']);
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('reminder_schedules'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('reminder_rules', 'reminder_schedule_id'));
            $this->assertDatabaseHas('reminder_rules', ['id' => $rule->id, 'evidence' => 'Retained purpose', 'template' => 'Saved wording', 'status' => 'waiting']);
            $this->assertDatabaseHas('deliveries', ['reminder_rule_id' => $rule->id, 'channel' => 'smtp', 'status' => 'accepted']);
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('personal_reminders'));
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('personal_reminders'));
            $this->assertSame('synthetic-restore-secret', Integration::first()->secrets['token']);
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('reminder_rules', 'recipient_role'));
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('intake_sources'));
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('intake_sources'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('proposals', 'intake_source_id'));
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('ai_review_sources'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('agent_runs', 'ai_review_id'));
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('agent_runs'));
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('daily_entries'));
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('daily_reviews'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('action_events', 'event_key'));
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('ai_reviews'));
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('draft_images'));
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('draft_images'));
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('integrations'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('reminder_rules', 'subject'));
            $this->assertSame('synthetic-restore-secret', Integration::first()->secrets['token']);
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('integrations'));
            DB::purge('sqlite');
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            copy($backup, $path);
            $this->assertSame('restore@example.test', User::first()->email);
            $this->assertSame('Pre-ticket contact', DB::table('personal_reminders')->value('title'));
            $this->assertSame('Saved daily facts', DB::table('daily_reviews')->value('summary'));
            $this->assertSame('Outside work', DB::table('daily_entries')->value('title'));
            $this->assertSame('Saved findings', DB::table('agent_runs')->value('result'));
            $this->assertSame('Original raw message', DB::table('intake_sources')->value('raw_email'));
            $this->assertSame('synthetic-image-bytes', DB::table('draft_images')->value('content'));
            $this->assertSame('synthetic-restore-secret', Integration::first()->secrets['token']);
            $this->assertSame('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        } finally {
            DB::purge('sqlite');
            config(['database.connections.sqlite.database' => $original]);
            foreach ([$path, $path.'-wal', $path.'-shm', $backup] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
