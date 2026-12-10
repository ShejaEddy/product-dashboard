<?php

namespace App\Livewire;

use App\Models\AgentRun;
use App\Models\QaReport;
use App\Services\Handoffs;
use App\Services\Workspace;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class AgentPanel extends Component
{
    #[Locked]
    public ?int $reportId = null;

    #[Locked]
    public ?int $dayId = null;

    #[Locked]
    public ?string $runId = null;

    #[Locked]
    public ?string $reviewId = null;

    public string $selectedRun = '';

    public array $answers = [];

    public string $problem = '';

    public string $notice = '';

    public function mount(?int $reportId = null, ?int $dayId = null, ?string $reviewId = null): void
    {
        $this->reportId = $reportId;
        $this->dayId = $dayId;
        $this->reviewId = $reviewId;
        $this->runId = AgentRun::when($reportId, fn ($q) => $q->where('qa_report_id', $reportId))->when($dayId, fn ($q) => $q->where('daily_review_id', $dayId))->when($reviewId, fn ($q) => $q->where('ai_review_id', $reviewId))->latest()->orderByDesc('id')->value('id');
        $this->selectedRun = $this->runId ?? '';
    }

    #[On('agent-run-started')]
    public function refreshRun(?int $reportId = null, ?int $dayId = null, ?string $reviewId = null): void
    {
        if (($reportId && $reportId === $this->reportId) || ($dayId && $dayId === $this->dayId) || ($reviewId && $reviewId === $this->reviewId)) {
            $this->runId = AgentRun::when($this->reportId, fn ($q) => $q->where('qa_report_id', $this->reportId))->when($this->dayId, fn ($q) => $q->where('daily_review_id', $this->dayId))->when($this->reviewId, fn ($q) => $q->where('ai_review_id', $this->reviewId))->latest()->orderByDesc('id')->value('id');
            $this->selectedRun = $this->runId ?? '';
        }
    }

    public function updatedSelectedRun(): void
    {
        $run = AgentRun::when($this->reportId, fn ($q) => $q->where('qa_report_id', $this->reportId))->when($this->dayId, fn ($q) => $q->where('daily_review_id', $this->dayId))->when($this->reviewId, fn ($q) => $q->where('ai_review_id', $this->reviewId))->findOrFail($this->selectedRun);
        $this->runId = $run->id;
        $this->answers = [];
    }

    public function cancelRun(): void
    {
        $cancelled = AgentRun::whereKey($this->runId)->where('state', 'queued')->update(['state' => 'cancelled', 'updated_at' => now()]);
        $cancelling = ! $cancelled && AgentRun::whereKey($this->runId)->whereIn('state', ['starting', 'running', 'waiting'])->update(['state' => 'cancelling', 'updated_at' => now()]);
        $this->problem = '';
        $this->notice = __($cancelled ? 'Queued run cancelled. It never started.' : ($cancelling ? 'Cancellation requested. Wait for the companion to confirm it before starting another run.' : 'This run is already finished or stopping. Review its recorded outcome.'));
    }

    public function reconcileStoppedRun(): void
    {
        $health = Workspace::preference('agent_status', []);
        if (! empty($health['heartbeat']) && now()->subMinutes(2)->lt(Carbon::parse($health['heartbeat'])) && ($health['mode'] ?? '') === 'service') {
            $this->problem = __('The companion is connected. Request cancellation and wait for its outcome.');

            return;
        }
        AgentRun::whereKey($this->runId)->whereIn('state', ['starting', 'running', 'waiting', 'cancelling'])->update(['state' => 'interrupted', 'error' => 'Companion connection was lost. No task was automatically replayed.', 'pending_request' => null, 'response' => null]);
        $this->problem = '';
        $this->notice = __('Run marked interrupted. Reconnect the companion before continuing; an active saved turn must be reconciled in Codex.');
    }

    public function resumeRun(): void
    {
        if ($this->reviewId) {
            $this->problem = __('Use task feedback to create a new saved revision. An imported result is never overwritten or replayed.');

            return;
        }
        $run = AgentRun::findOrFail($this->runId);
        if (! in_array($run->state, ['failed', 'interrupted', 'cancelled', 'completed'], true)) {
            $this->problem = __('This run is still active. Wait for its recorded outcome.');

            return;
        }
        try {
            $next = app(Handoffs::class)->queue($run->purpose, $run->thread_id ? 'Continue the saved task from its last confirmed checkpoint and next unfinished step. Reuse saved context and evidence; repeat completed checks only when relevant source, code, data or role changed. Preserve the original result format and read-only/publication boundaries. Complete authorized cleanup and report remaining evidence, blockers and next actions concisely.' : $run->prompt, $run->qa_report_id, $run->daily_review_id, $run->ai_review_id, $run->model, $run->thread_id);
            $this->runId = $next->id;
            $this->problem = '';
            $this->notice = __('A new turn was requested in the saved conversation. No earlier task was automatically replayed.');
        } catch (\Throwable $exception) {
            $this->problem = $exception->getMessage();
        }
    }

    public function answerRequest(bool $approve, string $requestId): void
    {
        $run = AgentRun::findOrFail($this->runId);
        $pending = $run->pending_request;
        if ($run->state !== 'waiting' || ! $pending || (string) $pending['id'] !== $requestId) {
            $this->problem = __('This request is no longer awaiting a response. Refresh the run state.');

            return;
        }
        $method = $pending['method'];
        if ($this->reviewId && $run->purpose !== 'investigation' && $approve && ! str_ends_with($method, 'requestUserInput')) {
            $this->problem = __('Assistance cannot approve tool execution or filesystem access. Use a technical investigation for that.');

            return;
        }
        if (str_ends_with($method, 'requestUserInput')) {
            $result = ['answers' => []];
            foreach ($pending['params']['questions'] ?? [] as $index => $question) {
                $answer = $this->answers[$index] ?? '';
                if ($approve && ! trim($answer)) {
                    $this->addError('answers.'.$index, __('Enter or choose an answer.'));

                    return;
                }
                $result['answers'][$question['id']] = ['answers' => [$approve ? $answer : 'Decline']];
            }
        } elseif ($method === 'item/permissions/requestApproval') {
            $permissions = $approve ? ($pending['params']['permissions'] ?? []) : [];
            $writes = $permissions['fileSystem']['write'] ?? [];
            foreach ($permissions['fileSystem']['entries'] ?? [] as $entry) {
                if (($entry['access'] ?? '') !== 'write') {
                    continue;
                }
                if (($entry['path']['type'] ?? '') !== 'path') {
                    $this->problem = __('Broad filesystem grants are unavailable here. Use a specific local fixture path.');

                    return;
                }
                $writes[] = $entry['path']['path'];
            }
            foreach ($writes as $path) {
                if (! str_starts_with($path, rtrim($run->workspace, '/').'/') || str_contains($path, '/../')) {
                    $this->problem = __('Write permission must be limited to the selected local workspace. Application fixes and remote writes remain outside this investigation.');

                    return;
                }
            }
            $result = ['permissions' => $permissions, 'scope' => 'turn', 'strictAutoReview' => true];
        } else {
            if ($method === 'item/fileChange/requestApproval' && $approve) {
                $this->problem = __('Application file changes are not approved in a ticket investigation. Return a developer handoff instead.');

                return;
            }
            $result = ['decision' => $approve ? 'accept' : 'decline'];
        }
        $run->update(['response' => ['request_id' => $pending['id'], 'result' => $result]]);
        $this->answers = [];
        $this->dispatch('desk-saved', models: ['answers']);
        $this->problem = '';
        $this->notice = __('Response recorded for this request only. Waiting for the companion.');
    }

    public function saveFindings(): void
    {
        $run = AgentRun::whereKey($this->runId)->where('state', 'completed')->whereNotNull('qa_report_id')->firstOrFail();
        $id = QaReport::where('report->agent_run_id', $run->id)->latest()->value('id')
            ?? app(Handoffs::class)->saveFindings(QaReport::findOrFail($run->qa_report_id), $run->result ?? '', run: $run)->id;
        $this->dispatch('open-saved-investigation', id: $id);
        $this->problem = '';
        $this->notice = __('Findings saved as separate working notes. Your original notes were preserved.');
    }

    public function render()
    {
        $runs = AgentRun::when($this->reportId, fn ($q) => $q->where('qa_report_id', $this->reportId))->when($this->dayId, fn ($q) => $q->where('daily_review_id', $this->dayId))->when($this->reviewId, fn ($q) => $q->where('ai_review_id', $this->reviewId))->latest()->orderByDesc('id')->limit(10)->get();
        if (! $this->runId && $runs->isNotEmpty()) {
            $this->runId = $runs->first()->id;
        }
        $this->selectedRun = $this->runId ?? '';

        return view('livewire.agent-panel', ['run' => $runs->firstWhere('id', $this->runId), 'runs' => $runs]);
    }
}
