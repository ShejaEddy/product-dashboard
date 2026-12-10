<?php

namespace App\Jobs;

use App\Models\Integration;
use App\Models\ReminderSchedule;
use App\Models\Ticket;
use App\Services\AiReviews;
use App\Services\Gmail;
use App\Services\Reminders;
use App\Services\Reports;
use App\Services\Standups;
use App\Services\Workspace;
use App\Services\YouTrack;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncWorkspace implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public int $tries = 0;

    public int $timeout = 110;

    public function __construct(public bool $force = false) {}

    public function handle(YouTrack $youtrack, Gmail $gmail, Reminders $reminders): void
    {
        app(Standups::class)->ensureSharingReminder();
        Ticket::refreshWorkflow();
        Workspace::put('worker_heartbeat', now()->toIso8601String());
        foreach (['youtrack' => $youtrack, 'gmail' => $gmail] as $name => $service) {
            $integration = Integration::find($name);
            if (! $integration || empty($integration->secrets) || ($name === 'gmail' && empty($integration->secrets['token']['access_token']))) {
                continue;
            }
            if (! $this->force && empty($integration->settings['sync_run']) && $integration->synced_at?->gt(now()->subMinutes(5))) {
                continue;
            }
            try {
                $complete = $service->sync();
                if ($complete === false) {
                    $this->release(1);

                    return;
                }
            } catch (Throwable $exception) {
                $message = $name === 'youtrack'
                    ? 'YouTrack refresh failed. Check access in Settings, then refresh. Cached tickets were retained.'
                    : 'Gmail refresh failed. Reconnect the mailbox in Settings, then refresh. Cached messages were retained.';
                $settings = $integration->fresh()->settings ?? [];
                if ($name === 'gmail') {
                    unset($settings['sync_run']);
                }
                $integration->update(['settings' => $settings, 'status' => 'attention', 'error' => $message]);
                Workspace::record('Synchronization failed', $name, $message);
            }
        }
        $reminders->reviewManualReplies();
        ReminderSchedule::where('enabled', true)->where('next_run_at', '<=', now())->select('id')->lazyById()->each(fn ($schedule) => RunReminderSchedule::dispatch($schedule->id));
        app(Reports::class)->observeDay();
        app(AiReviews::class)->scheduleChanged();
        Workspace::put('worker_heartbeat', now()->toIso8601String());
    }
}
