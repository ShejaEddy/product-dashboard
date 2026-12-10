<?php

namespace App\Http\Controllers;

use App\Models\AgentRun;
use App\Models\AiReview;
use App\Models\QaReport;
use App\Models\Ticket;
use App\Services\AiReviews;
use App\Services\Handoffs;
use App\Services\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class LocalAgentController extends Controller
{
    public function heartbeat(Request $request)
    {
        $data = $request->validate(['mode' => 'required|in:service,probe,stopped', 'authenticated' => 'required|boolean', 'models' => 'present|array|max:200', 'models.*.id' => 'required|string|max:100', 'models.*.name' => 'required|string|max:200', 'workspace' => 'required|string|max:2000', 'dashboard_path' => 'required|string|max:2000', 'skills' => 'present|array', 'error' => 'nullable|string|max:2000', 'capabilities' => 'sometimes|array']);
        DB::table('preferences')->upsert(collect([
            'codex_models' => collect($data['models'])->map(fn ($model) => ['id' => $model['id'], 'name' => $model['name']])->all(),
            'agent_status' => ['heartbeat' => now()->toIso8601String(), 'mode' => $data['mode'], 'authenticated' => $data['authenticated'], 'skills' => $data['skills'], 'error' => $data['error'] ?? null, 'capabilities' => $data['capabilities'] ?? []],
            'dashboard_host_path' => $data['dashboard_path'],
        ])->map(fn ($value, $key) => ['key' => $key, 'value' => json_encode($value)])->values()->all(), ['key'], ['value']);

        return response()->json(['ok' => true, 'workspace' => Workspace::preference('codex_workspace_path', $data['workspace'])]);
    }

    public function next()
    {
        $run = DB::transaction(function () {
            $run = AgentRun::where('state', 'queued')->oldest()->first();
            if (! $run || ! AgentRun::whereKey($run->id)->where('state', 'queued')->update(['state' => 'starting', 'updated_at' => now()])) {
                return null;
            }

            return $run->fresh();
        });
        if (! $run) {
            return response()->json(['run' => null]);
        }

        if ($run->ai_review_id) {
            $review = AiReview::findOrFail($run->ai_review_id);
            if (! app(AiReviews::class)->canStartAutomatic($review) || ! AiReview::whereKey($review->id)->where('state', 'prepared')->update(['state' => 'analyzing', 'updated_at' => now()])) {
                $review->refresh();
                $run->update(['state' => $review->state === 'failed' ? 'failed' : 'cancelled', 'error' => $review->error ?: __('This analysis is no longer pending. No model request was made.')]);

                return response()->json(['run' => null]);
            }
        }

        return response()->json(['run' => ['id' => $run->id, 'purpose' => $run->purpose, 'prompt' => $run->prompt, 'model' => $run->model, 'workspace' => $run->workspace, 'thread_id' => $run->thread_id]]);
    }

    public function event(Request $request, AgentRun $run)
    {
        $data = $request->validate(['state' => ['required', Rule::in(['starting', 'running', 'waiting', 'completed', 'failed', 'interrupted', 'cancelled'])], 'thread_id' => 'nullable|string|max:200', 'turn_id' => 'nullable|string|max:200', 'progress' => 'sometimes|array|max:50', 'progress.*' => 'string|max:2000', 'pending_request' => 'nullable|array', 'result' => 'nullable|string|max:1000000', 'error' => 'nullable|string|max:2000']);
        if (in_array($run->state, ['completed', 'failed', 'cancelled', 'interrupted'], true)) {
            return response()->json(['ok' => false, 'code' => 'AGENT_RUN_FINISHED'], 409);
        }
        if ($run->state === 'cancelling' && ! in_array($data['state'], ['cancelled', 'failed', 'interrupted'], true)) {
            return response()->json(['ok' => false, 'cancel' => true], 409);
        }
        if (! empty($data['pending_request']) && strlen(json_encode($data['pending_request'])) > 50000) {
            return response()->json(['code' => 'AGENT_REQUEST_TOO_LARGE'], 422);
        }
        $run->update($data);
        if ($run->state === 'completed' && $run->purpose === 'investigation' && $run->qa_report_id) {
            try {
                if (! QaReport::where('report->agent_run_id', $run->id)->exists()) {
                    app(Handoffs::class)->saveFindings(QaReport::findOrFail($run->qa_report_id), $run->result ?? '', run: $run);
                }
            } catch (\Throwable) {
                $run->update(['error' => 'Findings could not be validated. The original output is preserved; review it before saving again.']);
            }
        }
        if ($run->state === 'completed' && in_array($run->purpose, ['ticket_analysis', 'investigation'], true) && $run->ai_review_id) {
            try {
                $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($run->result));
                $review = AiReview::findOrFail($run->ai_review_id);
                if ($review->state !== 'ready') {
                    app(AiReviews::class)->receive($review, json_decode($text, true, 512, JSON_THROW_ON_ERROR));
                }
            } catch (\Throwable) {
                $run->update(['state' => 'failed', 'error' => 'The model result could not be validated. Review the saved output before trying again.']);
                AiReview::whereKey($run->ai_review_id)->where('state', '!=', 'ready')->update(['state' => 'failed', 'error' => 'Codex returned an invalid analysis result. No suggestions were imported.']);
            }
        }

        if ($run->ai_review_id && in_array($run->state, ['failed', 'interrupted', 'cancelled'], true)) {
            AiReview::whereKey($run->ai_review_id)->where('state', '!=', 'ready')->update(['state' => 'failed', 'error' => $run->error ?: 'Codex analysis stopped. No automatic retry was made.']);
        }

        if ($run->ai_review_id && ($review = AiReview::find($run->ai_review_id))) {
            app(AiReviews::class)->pauseAutomatic($review);
        }

        return response()->json(['ok' => true]);
    }

    public function registerInvestigation(Request $request)
    {
        $data = $request->validate(['reference' => 'required|uuid', 'ticket' => 'required|string|exists:tickets,identifier', 'purpose' => ['required', Rule::in(['reproduce', 'requirements', 'reassess', 'verify', 'custom'])], 'question' => 'required|string|min:3|max:30000', 'title' => 'nullable|string|max:255']);
        $ticket = Ticket::where('identifier', $data['ticket'])->firstOrFail();
        $investigation = Cache::lock('native-investigation:'.$data['reference'], 10)->block(2, function () use ($ticket, $data) {
            $existing = QaReport::where('report->external_reference', $data['reference'])->first();
            if ($existing) {
                abort_unless($existing->ticket_id === $ticket->id && ($existing->report['purpose'] ?? '') === $data['purpose'] && ($existing->report['question'] ?? '') === $data['question'] && ($existing->report['title'] ?? '') === ($data['title'] ?? $ticket->identifier.' investigation'), 409, __('This investigation reference belongs to different work. Use its saved context or a new reference.'));

                return $existing;
            }

            return QaReport::create(['ticket_id' => $ticket->id, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => ['title' => $data['title'] ?? $ticket->identifier.' investigation', 'question' => $data['question'], 'purpose' => $data['purpose'], 'source_version' => $ticket->version, 'external_reference' => $data['reference']]]);
        });

        return response()->json(['id' => $investigation->id, 'url' => route('workspace.investigation', ['reference' => $investigation->id]), 'context_url' => url('/local-agent/investigations/'.$investigation->id.'/context'), 'findings_url' => url('/local-agent/investigations/'.$investigation->id.'/findings'), 'saved' => true, 'published' => false]);
    }

    public function findings(Request $request, QaReport $investigation)
    {
        if (is_string($request->input('report'))) {
            $decoded = json_decode($request->input('report'), true);
            abort_unless(is_array($decoded), 422, 'Report must contain a JSON object.');
            $request->merge(['report' => $decoded]);
        }
        $data = $request->validate(['text' => 'required|string|max:100000', 'report' => 'nullable|array', 'suggested_reply' => 'nullable|string|max:30000', 'run_id' => 'nullable|uuid', 'images' => 'sometimes|array|max:10', 'images.*' => 'file|image|mimes:png,jpg,jpeg,webp|max:10240']);
        $run = ! empty($data['run_id']) ? AgentRun::where('qa_report_id', $investigation->id)->findOrFail($data['run_id']) : null;
        $result = app(Handoffs::class)->saveFindings($investigation, $data['text'], $data['report'] ?? null, $request->file('images', []), $data['suggested_reply'] ?? '', $run);

        return response()->json(['id' => $result->id, 'verdict' => $result->verdict, 'url' => route('workspace.investigation', ['reference' => $result->id]), 'saved' => true, 'published' => false]);
    }

    public function reviewResult(Request $request, AiReview $review)
    {
        abort_unless($review->provider === 'codex', 422);
        try {
            $data = $request->isJson() ? $request->json()->all() : json_decode($request->validate(['result' => 'required|string|max:100000'])['result'], true);
            abort_unless(is_array($data), 422, __('Return a valid result JSON object.'));
            abort_if(strlen(json_encode($data)) > 100000, 422, __('Result exceeds the local return budget.'));
            $request->validate(['images' => 'sometimes|array|max:10', 'images.*' => 'file|image|mimes:png,jpg,jpeg,webp|max:10240']);
            app(AiReviews::class)->receive($review, $data, $request->file('images', []));
        } catch (ValidationException|HttpException $exception) {
            $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
            if ($status !== 422) {
                throw $exception;
            }
            $detail = $exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode(' ') : $exception->getMessage();
            $message = '[AI_RESULT_INVALID] '.__('The result could not be validated. Your work is unchanged; check the task schema and saved outcome.').' '.Str::limit(strip_tags($detail), 400);
            AiReview::whereKey($review->id)->where('state', '!=', 'ready')->update(['state' => 'failed', 'error' => $message, 'updated_at' => now()]);

            return response()->json(['code' => 'AI_RESULT_INVALID', 'message' => $message, 'saved' => false, 'published' => false], 422);
        }

        return response()->json(['id' => $review->id, 'saved' => true, 'published' => false, 'url' => route('workspace.assistance', ['reference' => $review->id]), 'message' => __('Product Desk updated. Open the saved result to preview and confirm.')]);
    }

    public function control(AgentRun $run)
    {
        $response = $run->response;

        return response()->json(['state' => $run->state, 'response' => $response]);
    }

    public function acknowledge(Request $request, AgentRun $run)
    {
        $id = $request->validate(['request_id' => 'required'])['request_id'];
        if (($run->pending_request['id'] ?? null) !== $id) {
            return response()->json(['code' => 'AGENT_STALE_REQUEST'], 409);
        }
        $run->update(['pending_request' => null, 'response' => null, 'state' => 'running']);

        return response()->json(['ok' => true]);
    }
}
