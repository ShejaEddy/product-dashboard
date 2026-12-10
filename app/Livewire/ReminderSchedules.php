<?php

namespace App\Livewire;

use App\Exceptions\ReminderBlocked;
use App\Jobs\RunReminderSchedule;
use App\Models\ReminderRule;
use App\Models\ReminderSchedule;
use App\Models\Ticket;
use App\Services\Reminders;
use App\Services\Workspace;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class ReminderSchedules extends Component
{
    use WithFileUploads, WithPagination;

    public const FORM_FIELDS = ['name', 'purpose', 'ticketIds', 'quietDays', 'intervalDays', 'clock', 'deliveryTime', 'mode', 'template', 'verified'];

    public $pastedImage;

    #[Session]
    public bool $editing = false;

    #[Session]
    public ?int $scheduleId = null;

    #[Session]
    public string $name = '';

    #[Session]
    public string $purpose = 'Check the next step';

    #[Session]
    public array $ticketIds = [];

    #[Session]
    public int $quietDays = 3;

    #[Session]
    public int $intervalDays = 3;

    #[Session]
    public string $clock = 'reply';

    #[Session]
    public string $deliveryTime = '09:00';

    #[Session]
    public string $mode = 'prepare';

    #[Session]
    public string $template = '';

    public bool $verified = false;

    #[Locked]
    public array $preview = [];

    #[Locked]
    public string $previewConfig = '';

    public string $notice = '';

    public string $problem = '';

    public function mount(): void
    {
        $selected = request()->query('scheduleTickets', '');
        if (! $this->editing && is_string($selected) && preg_match('/\A\d+(?:,\d+){0,19}\z/', $selected)) {
            $this->newSchedule();
            $this->ticketIds = array_map('intval', explode(',', $selected));
        }
    }

    public function newSchedule(?int $id = null): void
    {
        $this->resetValidation();
        $this->reset('preview', 'previewConfig', 'verified', 'notice', 'problem');
        $this->editing = true;
        $this->scheduleId = $id;
        if ($id) {
            $schedule = ReminderSchedule::findOrFail($id);
            foreach (['name', 'purpose', 'clock', 'mode', 'template'] as $field) {
                $this->$field = $schedule->$field;
            }
            $this->quietDays = $schedule->quiet_days;
            $this->intervalDays = $schedule->interval_days;
            $this->deliveryTime = $schedule->delivery_time;
            $this->ticketIds = array_map('intval', array_keys($schedule->tickets));
        } else {
            $this->reset('name', 'purpose', 'ticketIds', 'quietDays', 'intervalDays', 'clock', 'deliveryTime', 'mode');
            $this->purpose = __('Check the next step');
            $this->template = "{name},\n\n".__('Could you please add an update on this ticket and let us know the next step?')."\n\n[{ticket}]({url}) {title}\n\n".__('Best regards,')."  \nEddy";
        }
        $this->dispatch('desk-loaded', models: self::FORM_FIELDS);
    }

    public function updated(string $property): void
    {
        if ($property !== 'verified') {
            $this->reset('preview', 'previewConfig', 'verified', 'notice', 'problem');
        }
        $this->dispatch('desk-saved', models: [$property]);
    }

    public function previewSchedule(): void
    {
        $this->validate(['name' => 'required|string|max:120', 'purpose' => 'required|string|max:255', 'deliveryTime' => 'required|date_format:H:i', 'mode' => 'required|in:prepare,send']);
        $this->ticketIds = array_map('intval', $this->ticketIds);
        $this->preview = app(Reminders::class)->previewSchedule($this->ticketIds, $this->quietDays, $this->intervalDays, $this->clock, $this->template);
        $this->previewConfig = hash('sha256', json_encode([$this->ticketIds, $this->quietDays, $this->intervalDays, $this->clock, $this->template, $this->mode, $this->deliveryTime, $this->purpose]));
        $this->verified = false;
        $this->notice = __('Preview only. Check every recipient and message before enabling this schedule.');
    }

    public function saveSchedule(): void
    {
        $this->validate(['verified' => 'accepted', 'name' => 'required|string|max:120']);
        $previous = $this->preview;
        $signature = $this->previewConfig;
        $this->previewSchedule();
        if (! $signature || $signature !== $this->previewConfig || collect($this->preview)->contains(fn ($row, $id) => empty($row['version']) || ($row['version'] ?? null) !== ($previous[$id]['version'] ?? null) || array_intersect_key($row, array_flip(['person_id', 'name', 'email', 'role'])) !== array_intersect_key($previous[$id] ?? [], array_flip(['person_id', 'name', 'email', 'role'])) || empty($row['person_id']) || empty($row['name']))) {
            $this->problem = (new ReminderBlocked('schedule_context_changed'))->getMessage();

            return;
        }
        $lastRules = ReminderRule::whereIn('ticket_id', $this->ticketIds)->selectRaw('ticket_id, MAX(id) AS latest_id')->groupBy('ticket_id')->pluck('latest_id', 'ticket_id');
        $targets = collect($this->preview)->map(fn ($row) => [...array_intersect_key($row, array_flip(['version', 'person_id', 'name', 'email', 'role'])), 'approved_at' => now()->toIso8601String(), 'after_rule_id' => (int) $lastRules->get($row['ticket_id'], 0)])->all();
        $next = now()->timezone('Africa/Kigali')->setTimeFromTimeString($this->deliveryTime);
        if ($next->lte(now())) {
            $next = $next->addDay();
        }
        $values = ['name' => $this->name, 'purpose' => $this->purpose, 'tickets' => $targets, 'quiet_days' => $this->quietDays, 'interval_days' => $this->intervalDays,
            'clock' => $this->clock, 'delivery_time' => $this->deliveryTime, 'mode' => $this->mode, 'template' => $this->template, 'enabled' => true, 'cursor' => 0, 'outcomes' => [], 'next_run_at' => $next->utc()];
        $schedule = $this->scheduleId ? ReminderSchedule::findOrFail($this->scheduleId) : new ReminderSchedule;
        $schedule->fill($values)->save();
        Workspace::record('Enabled reminder schedule', $schedule->name, $this->mode === 'prepare' ? 'Prepares drafts only' : 'Owner approved scheduled sending', ['schedule' => $schedule->id, 'tickets' => $this->ticketIds, 'quiet_days' => $this->quietDays, 'interval_days' => $this->intervalDays]);
        $this->editing = false;
        $this->notice = __('Schedule enabled. Nothing was sent now. The next check is :time Kigali.', ['time' => $next->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i')]);
        $this->problem = '';
        $this->dispatch('desk-saved', models: self::FORM_FIELDS);
        $this->js("const target = new URL(location.href); target.searchParams.delete('scheduleTickets'); history.replaceState(history.state, '', target.pathname + target.search + target.hash);");
    }

    public function pauseSchedule(int $id): void
    {
        ReminderSchedule::findOrFail($id)->update(['enabled' => false]);
        Workspace::record('Paused reminder schedule', (string) $id, 'Existing drafts and delivery history retained');
        $this->notice = __('Schedule paused. An email already being sent cannot be recalled. Drafts and history remain.');
    }

    public function pauseAllSchedules(): void
    {
        $count = DB::transaction(function () {
            $count = ReminderSchedule::where('enabled', true)->update(['enabled' => false]);
            if ($count) {
                Workspace::record('Paused all reminder schedules', 'Recurring reminders', 'Existing drafts and delivery history retained', ['schedule_count' => $count]);
            }

            return $count;
        });
        $this->resetValidation();
        $this->problem = '';
        $this->notice = $count
            ? __('All schedules paused (:count). Existing drafts, personal follow-ups and delivery history are unchanged. Emails already being sent cannot be recalled.', ['count' => $count])
            : __('There are no active schedules to pause.');
    }

    public function checkNow(int $id): void
    {
        $schedule = ReminderSchedule::findOrFail($id);
        abort_unless($schedule->enabled, 422);
        $schedule->update(['next_run_at' => now()->timezone('Africa/Kigali')->isWeekend() ? Reminders::workingDate(now()->timezone('Africa/Kigali')->setTimeFromTimeString($schedule->delivery_time))->utc() : now()]);
        RunReminderSchedule::dispatch($id);
        $this->notice = now()->timezone('Africa/Kigali')->isWeekend() ? (new ReminderBlocked('schedule_weekend'))->getMessage() : __('Check queued. Interval, reply and duplicate checks still apply. Results appear below after the worker finishes.');
    }

    public function cancelEditing(): void
    {
        $this->editing = false;
        $this->reset('preview', 'previewConfig', 'verified', 'notice', 'problem');
        $this->dispatch('desk-saved', models: self::FORM_FIELDS);
    }

    public function dismissFeedback(): void
    {
        $this->reset('notice', 'problem');
        $this->resetValidation();
    }

    public function storeImage(): array
    {
        $this->validate(['pastedImage' => 'required|image|mimes:jpg,jpeg,png,gif,webp|max:10240']);
        $result = Workspace::image($this->pastedImage);
        $this->pastedImage->delete();
        $this->pastedImage = null;

        return $result;
    }

    public function render()
    {
        return view('livewire.reminder-schedules', [
            'activeScheduleCount' => ReminderSchedule::where('enabled', true)->count(),
            'schedules' => ReminderSchedule::latest('id')->paginate(10, pageName: 'schedulePage'),
            'tickets' => $this->editing ? Ticket::where('resolved', false)->orderBy('identifier')->get(['id', 'identifier', 'summary']) : collect(),
        ]);
    }
}
