<?php

namespace App\Jobs;

use App\Models\ReminderSchedule;
use App\Services\Reminders;
use App\Services\Workspace;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunReminderSchedule implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public int $tries = 0;

    public int $timeout = 150;

    public function __construct(public int $scheduleId) {}

    public function uniqueId(): string
    {
        return (string) $this->scheduleId;
    }

    public function handle(Reminders $reminders): void
    {
        $locale = app()->getLocale();
        $selected = Workspace::preference('locale', $locale);
        app()->setLocale(in_array($selected, ['en', 'de'], true) ? $selected : $locale);
        try {
            $schedule = ReminderSchedule::find($this->scheduleId);
            if ($schedule?->enabled && $schedule->next_run_at->lte(now()) && ! $reminders->runSchedule($schedule)) {
                $this->release(1);
            }
        } finally {
            app()->setLocale($locale);
        }
    }
}
