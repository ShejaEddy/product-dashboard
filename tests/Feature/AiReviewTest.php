<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeTickets;
use App\Livewire\AgentPanel;
use App\Livewire\Desk;
use App\Models\AgentRun;
use App\Models\AiReview;
use App\Models\Integration;
use App\Models\MailMessage;
use App\Models\Proposal;
use App\Models\QaReport;
use App\Models\ReminderRule;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AiReviews;
use App\Services\Gmail;
use App\Services\Proposals;
use App\Services\Workspace;
use App\Services\YouTrack;
use Google\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AiReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_analysis_import_review_and_bulk_actions_require_valid_evidence_and_current_sources(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $quote = 'The invoice is never issued automatically, leaving client orders unbilled.';
        $issue = ['id' => '2-ai', 'idReadable' => 'REQ-AI', 'summary' => 'Invoice workflow', 'description' => $quote, 'created' => now()->subDays(10)->getTimestampMs(), 'updated' => now()->getTimestampMs(), 'resolved' => null, 'reporter' => ['id' => 'reporter-ai'], 'comments' => [['id' => 'deleted-comment', 'text' => 'private-deleted-content', 'deleted' => true, 'created' => now()->subDay()->getTimestampMs()]], 'attachments' => [['id' => 'image-ai', 'mimeType' => 'image/png', 'name' => 'evidence.png', 'url' => '/api/files/image-ai?sign=private-signed-access']], 'customFields' => [['id' => 'status-instance', 'name' => 'Status', '$type' => 'StateIssueCustomField', 'value' => ['id' => 's-pending', 'name' => 'Pending']], ['id' => 'priority-instance', 'name' => 'Priority', '$type' => 'SingleEnumIssueCustomField', 'value' => ['id' => 'p-normal', 'name' => 'Normal']]]];
        $fields = [['id' => 'status-field', 'field' => ['name' => 'Status'], '$type' => 'StateProjectCustomField', 'bundle' => ['values' => [['id' => 's-pending', 'name' => 'Pending'], ['id' => 's-confirmed', 'name' => 'Confirmed']]]], ['id' => 'priority-field', 'field' => ['name' => 'Priority'], '$type' => 'EnumProjectCustomField', 'bundle' => ['values' => [['id' => 'p-normal', 'name' => 'Normal'], ['id' => 'p-major', 'name' => 'Major']]]]];
        $issue['customFields'][] = ['id' => 'assignee-instance', 'name' => 'Assignee', '$type' => 'SingleUserIssueCustomField', 'value' => null];
        $fields[] = ['id' => 'assignee-project-field', 'field' => ['name' => 'Assignee'], '$type' => 'UserProjectCustomField', 'bundle' => ['values' => [['id' => 'developer-ai', 'fullName' => 'Synthetic Developer']]]];
        Integration::create(['name' => 'youtrack', 'settings' => ['fields' => $fields, 'tags' => []]]);
        $ticket = Ticket::create(['remote_id' => '2-ai', 'identifier' => 'REQ-AI', 'summary' => 'Invoice workflow', 'description' => $quote, 'status' => 'Pending', 'priority' => 'Normal', 'payload' => $issue, 'comments' => $issue['comments'], 'version' => YouTrack::version($issue), 'source_created_at' => now()->subDays(10), 'source_updated_at' => now(), 'synced_at' => now()]);
        $service = app(AiReviews::class);
        $desk = Livewire::test(Desk::class, ['section' => 'actions'])->set('aiTab', 'analyze')->assertSee('Choose tickets and prepare actions')->call('prepareAiReview')->assertHasErrors('aiTicketIds')->call('selectAiTickets')->assertSet('aiTicketIds', [$ticket->id]);
        $desk->set('aiProvider', 'openai')->call('prepareAiReview')->assertSee('Add and verify an OpenAI API key');
        $this->assertDatabaseCount('ai_reviews', 0);
        $desk->set('aiProvider', 'codex')->call('prepareAiReview')->assertHasNoErrors()->assertSee('Codex review prepared');
        $review = AiReview::findOrFail($desk->get('aiReviewId'));
        $this->assertSame($review->id, $service->prepare([$ticket->id], 'codex')->id);
        $context = json_encode($service->context($review));
        $this->assertStringNotContainsString('private-deleted-content', $context);
        $this->assertStringNotContainsString('private-signed-access', $context);
        $desk->call('openAiCodex')->assertDispatched('open-codex', fn ($name, $params) => str_contains(urldecode($params['url']), '/local-agent/reviews/'.$review->id.'/result'));
        $this->assertTrue(Storage::disk('local')->exists('ai-reviews/'.$review->id.'.json'));
        Storage::disk('local')->delete('ai-reviews/'.$review->id.'.json');
        $desk->call('downloadAiReview')->assertFileDownloaded('ticket-review-'.$review->id.'.json');
        $changes = [['ticket' => 'REQ-AI', 'field' => 'Priority', 'value_id' => 'p-major', 'quote' => $quote, 'reason' => 'Missing invoices require an impact review.', 'confidence' => 'medium'], ['ticket' => 'REQ-AI', 'field' => 'Status', 'value_id' => 's-confirmed', 'quote' => $quote, 'reason' => 'The owner should confirm the workflow requirement before development.', 'confidence' => 'low']];
        $desk->set('aiImport', 'not JSON')->call('importAiReview')->assertHasErrors('aiImport');
        foreach (['ticket', 'value_id', 'quote'] as $invalid) {
            $bad = $changes;
            $bad[0][$invalid] = 'invented or unrelated value';
            try {
                $service->import($review, ['changes' => $bad]);
                $this->fail('Invalid AI output accepted');
            } catch (ValidationException) {
                $this->assertDatabaseCount('proposals', 0);
                $this->assertSame('prepared', $review->fresh()->state);
            }
        }
        $desk->set('aiImport', "```json\n".json_encode(['changes' => $changes])."\n```")->call('importAiReview')->assertHasNoErrors()->assertSee('Suggestions saved for review');
        $this->assertSame('ready', $review->fresh()->state);
        $suggestions = Proposal::where('data->origin', 'ai-review')->get();
        $this->assertCount(2, $suggestions);
        $desk->set('aiImport', json_encode(['changes' => $changes]))->call('importAiReview')->assertHasErrors('aiImport');
        $this->assertDatabaseCount('proposals', 2);
        $desk->set('aiFieldFilter', 'Priority')->assertViewHas('aiActions', fn ($rows) => $rows->total() === 1)->call('selectAiActions')->assertSet('aiActionIds', [$suggestions->first()->id]);
        $desk->set('aiFieldFilter', '')->set('aiActionIds', $suggestions->pluck('id')->all())->set('aiBulkMode', 'priority')->call('reviewAiBulk')->assertViewHas('aiPreview', fn ($rows) => $rows->count() === 1)->call('applyAiBulk')->assertHasErrors('aiBulkConfirmed');
        $api = Mockery::mock(YouTrack::class);
        $api->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $api->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $current = $issue;
        $api->shouldReceive('fresh')->andReturnUsing(fn () => $current);
        $api->shouldReceive('request')->once()->with('POST', 'issues/2-ai?fields=id,idReadable,customFields(id,name,value(id,name))', Mockery::on(fn ($data) => count($data['customFields']) === 2 && collect($data['customFields'])->pluck('name')->sort()->values()->all() === ['Priority', 'Status'] && collect($data['customFields'])->pluck('id')->sort()->values()->all() === ['priority-instance', 'status-instance'] && collect($data['customFields'])->pluck('$type')->sort()->values()->all() === ['SingleEnumIssueCustomField', 'StateIssueCustomField']))->andReturn(['id' => '2-ai']);
        $this->app->instance(YouTrack::class, $api);
        $desk->set('aiBulkMode', 'both')->call('reviewAiBulk')->set('aiBulkConfirmed', true)->call('applyAiBulk')->assertHasNoErrors()->assertSee('1 tickets updated');
        $this->assertSame(['applied'], Proposal::whereIn('id', $suggestions->pluck('id'))->distinct()->pluck('state')->all());
        $this->assertDatabaseCount('proposals', 3);
        $desk->set('aiStateFilter', 'applied')->call('selectAiActions')->assertSet('aiActionIds', [])->set('aiStateFilter', 'draft');
        try {
            $service->apply($suggestions->pluck('id')->all(), 'both');
            $this->fail('Already applied actions were retried');
        } catch (ValidationException) {
            $this->assertDatabaseCount('proposals', 3);
        }
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-5-mini']]]), 'api.openai.com/v1/responses' => Http::sequence()->push(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"ok":true}']]]]])->push(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['changes' => $changes])]]]], 'usage' => ['input_tokens' => 120, 'output_tokens' => 40, 'total_tokens' => 160]])->push(['error' => ['message' => 'not rendered secret']], 429)]);
        Livewire::test(Desk::class, ['section' => 'settings'])->set('openaiKey', 'synthetic-private-key')->set('openaiModel', 'gpt-5-mini')->call('saveOpenAi')->assertSet('openaiKey', '')->assertSee('AI credentials verified')->assertDontSee('synthetic-private-key');
        $this->assertStringNotContainsString('synthetic-private-key', DB::table('integrations')->where('name', 'openai')->value('secrets'));
        $service->verifyModel('gpt-5-mini');
        $desk->set('aiProvider', 'openai')->call('prepareAiReview');
        $apiReview = AiReview::find($desk->get('aiReviewId'));
        Queue::assertPushed(AnalyzeTickets::class, fn ($job) => $job->reviewId === $apiReview->id);
        (new AnalyzeTickets($apiReview->id))->handle($service);
        $this->assertSame('ready', $apiReview->fresh()->state);
        $desk->call('prepareAiReview')->assertSee('Reused the saved analysis')->assertSee('Reported tokens: 120 input');
        $this->assertSame(120, $apiReview->fresh()->input['usage']['input_tokens']);
        Queue::assertPushed(AnalyzeTickets::class, 1);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.openai.com/v1/responses' && $request['store'] === false && $request['max_output_tokens'] === 6000 && $request['text']['format']['strict'] === true);
        $pending = Proposal::where('data->review_id', $apiReview->id)->get();
        $desk->call('dismissAiAction', $pending->first()->id);
        $this->assertSame('dismissed', $pending->first()->fresh()->state);
        $conflictApi = Mockery::mock(YouTrack::class);
        $conflictApi->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $conflictApi->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $changed = $issue;
        $changed['description'] .= ' New source evidence.';
        $conflictApi->shouldReceive('fresh')->once()->andReturn($changed);
        $conflictApi->shouldNotReceive('request');
        $this->app->instance(YouTrack::class, $conflictApi);
        $outcomes = $service->apply([$pending->last()->id], 'status');
        $this->assertSame('conflict', $outcomes[$ticket->id]);
        $this->assertSame('conflict', $pending->last()->fresh()->state);
        $batchId = json_decode($pending->last()->fresh()->result, true)['batch_id'];
        Proposal::whereKey($batchId)->update(['state' => 'applied']);
        $desk->call('refreshAiOutcome', $pending->last()->id)->assertSee('Saved bulk outcome refreshed');
        $this->assertSame('applied', $pending->last()->fresh()->state);
        $retryReview = AiReview::create(['provider' => 'codex', 'state' => 'prepared', 'input' => $review->input]);
        $service->import($retryReview, ['changes' => [$changes[0]]]);
        $uncertain = Proposal::where('data->review_id', $retryReview->id)->first();
        $uncertainApi = Mockery::mock(YouTrack::class);
        $uncertainApi->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $uncertainApi->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $uncertainApi->shouldReceive('fresh')->once()->andReturn($issue);
        $uncertainApi->shouldReceive('request')->once()->andThrow(new ConnectionException('Synthetic ambiguous transport'));
        $this->app->instance(YouTrack::class, $uncertainApi);
        $this->assertSame('uncertain', $service->apply([$uncertain->id], 'priority')[$ticket->id]);
        $this->assertSame('uncertain', $uncertain->fresh()->state);
        $failed = AiReview::create(['provider' => 'openai', 'state' => 'prepared', 'input' => $apiReview->input]);
        $failed->update(['input' => array_merge($failed->input, ['automatic' => true])]);
        Workspace::put('smart_assistance', ['enabled' => true, 'provider' => 'openai', 'daily_limit' => 10]);
        $this->assertSame(YouTrack::version($failed->input['tickets'][0]['baseline']), $failed->input['tickets'][0]['version']);
        $sourceCheck = Mockery::mock(YouTrack::class);
        $sourceCheck->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $sourceCheck->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $sourceCheck->shouldReceive('fresh')->once()->andReturn($failed->input['tickets'][0]['baseline']);
        $this->app->instance(YouTrack::class, $sourceCheck);
        $service->analyze($failed);
        $this->assertNotEmpty(Workspace::preference('smart_assistance', [])['paused_reason']);
        $this->assertSame('failed', $failed->fresh()->state);
        $this->assertStringContainsString('AI_PROVIDER_HTTP_429', $failed->fresh()->error);
        $desk->call('openAiReview', $failed->id)->assertSet('aiReviewId', $failed->id);
        $empty = AiReview::create(['provider' => 'codex', 'state' => 'prepared', 'input' => $review->input]);
        $service->import($empty, ['changes' => []]);
        $this->assertSame('ready', $empty->fresh()->state);
        $assignment = AiReview::create(['provider' => 'codex', 'state' => 'prepared', 'input' => $review->input]);
        $service->import($assignment, ['changes' => [['ticket' => 'REQ-AI', 'field' => 'Assignee', 'value_id' => 'developer-ai', 'quote' => $quote, 'reason' => 'Proposed owner for the confirmed invoice problem.', 'confidence' => 'low']]]);
        $assignmentProposal = Proposal::where('data->review_id', $assignment->id)->first();
        $assignmentApi = Mockery::mock(YouTrack::class);
        $assignmentApi->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $assignmentApi->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $assignmentApi->shouldReceive('fresh')->once()->andReturn($issue);
        $assignmentApi->shouldReceive('request')->once()->with('POST', 'issues/2-ai?fields=id,idReadable,customFields(id,name,value(id,name))', ['customFields' => [['id' => 'assignee-instance', 'name' => 'Assignee', '$type' => 'SingleUserIssueCustomField', 'value' => ['id' => 'developer-ai']]]])->andReturn(['id' => '2-ai']);
        $this->app->instance(YouTrack::class, $assignmentApi);
        $this->assertSame('applied', $service->apply([$assignmentProposal->id], 'assignee')[$ticket->id]);
        $reused = $service->prepare([$ticket->id], 'codex');
        $this->assertSame('ready', $reused->state);
        $updated = $issue;
        $updated['description'] .= ' A new relevant requirement.';
        $ticket->update(['payload' => $updated, 'version' => YouTrack::version($updated)]);
        $changedReview = $service->prepare([$ticket->id], 'codex');
        $this->assertNotSame($reused->id, $changedReview->id);
        $context = $service->context($changedReview);
        $this->assertSame($updated['description'], $context['tickets'][0]['description']);
        $updated['description'] = str_repeat('Full evidence must not be silently dropped. ', 1500);
        $ticket->update(['payload' => $updated, 'version' => YouTrack::version($updated)]);
        try {
            $service->prepare([$ticket->id], 'codex');
            $this->fail('Oversized context must not start an AI request.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('48 KB context budget', $exception->getMessage());
        }
        $this->withSession(['locale' => 'de'])->get('/desk/actions')->assertOk()->assertSee('lang="de"', false);
        $this->withSession(['locale' => 'en']);
        app()->setLocale('en');
        Workspace::put('local_agent_token_hash', hash('sha256', 'synthetic-return-token'));
        $headers = ['Authorization' => 'Bearer synthetic-return-token'];
        $assistance = Livewire::test(Desk::class, ['section' => 'tickets'])->call('openAssistant', 'filters')->set('assistantQuestion', 'Find tickets with no reply for three days')->call('runAssistant')->assertDispatched('open-codex');
        $task = AiReview::findOrFail($assistance->get('assistantReviewId'));
        $this->assertSame('filters', $task->input['purpose']);
        $callback = '/local-agent/reviews/'.$task->id.'/result';
        $result = ['summary' => 'Quiet for three days', 'content' => '', 'filters' => [['field' => 'replyAge', 'condition' => 'after', 'values' => ['3']]], 'parts' => []];
        $this->postJson($callback, $result)->assertUnauthorized();
        $this->postJson($callback, $result, $headers + ['Origin' => 'http://localhost'])->assertForbidden();
        $this->postJson($callback, $result, $headers)->assertOk()->assertJsonPath('saved', true)->assertJsonPath('published', false)->assertJsonPath('id', $task->id);
        $before = Proposal::count();
        $this->postJson($callback, $result, $headers)->assertOk();
        $this->assertSame($before, Proposal::count());
        $this->postJson($callback, array_merge($result, ['summary' => 'Different result']), $headers)->assertConflict();
        $assistance->call('$refresh')->assertViewHas('unreadAiCount', fn ($count) => $count > 0)->assertViewHas('notificationKeys', fn ($keys) => count(array_filter($keys, fn ($key) => str_starts_with($key, 'ai:'))) > 0)->assertViewHas('assistantFilterCount', fn ($count) => is_int($count));
        $assistance->call('openAssistantResult', $task->id)->call('useAssistantResult')->assertSet('filters.replyAge.after', '3')->assertSet('showAssistant', false);
        $this->assertContains($task->id.':ready', Workspace::preference('ai_seen:'.auth()->id()));
        $assistance->call('openAssistantResult', $task->id)->set('assistantQuestion', 'Also include only unreviewed activity')->call('runAssistant')->assertDispatched('open-codex');
        $revision = AiReview::findOrFail($assistance->get('assistantReviewId'));
        $this->assertNotSame($task->id, $revision->id);
        $this->assertSame($task->id, $revision->input['parent_id']);
        $this->assertEquals($result, $revision->input['previous_result']);
        $this->assertSame('ready', $task->fresh()->state);
        $invalid = array_merge($result, ['filters' => [['field' => 'delete_database', 'condition' => 'include', 'values' => ['yes']]]]);
        $this->postJson('/local-agent/reviews/'.$revision->id.'/result', $invalid, $headers)->assertUnprocessable();
        $this->assertSame('failed', $revision->fresh()->state);
        $invalid['filters'] = [['field' => 'replyAge', 'condition' => 'after', 'values' => ['-1']]];
        $this->postJson('/local-agent/reviews/'.$revision->id.'/result', $invalid, $headers)->assertUnprocessable();
        $invalid['filters'] = [['field' => 'status', 'condition' => 'include', 'values' => ['invented-status']]];
        $this->postJson('/local-agent/reviews/'.$revision->id.'/result', $invalid, $headers)->assertUnprocessable();
        $this->postJson('/local-agent/reviews/'.$revision->id.'/result', array_merge($result, ['content' => 'Unexpected filter instructions']), $headers)->assertUnprocessable();
        $this->assertSame('failed', $revision->fresh()->state);
        $this->postJson('/local-agent/reviews/'.$revision->id.'/result', $result, $headers)->assertOk();
        $reminder = Livewire::test(Desk::class)->call('openEmailReminder', $ticket->id)->call('openAssistant', 'reminder')->set('assistantQuestion', 'Improve the current question without changing the audience')->call('runAssistant');
        $messageTask = AiReview::findOrFail($reminder->get('assistantReviewId'));
        $originalSubject = $reminder->get('manualSubject');
        $message = ['summary' => 'Shorter question', 'content' => "Hello,\n\nCould you answer the open question? [REQ-AI](".$ticket->sourceUrl().")\n\nBest regards,\nEddy", 'filters' => [], 'parts' => []];
        $this->postJson('/local-agent/reviews/'.$messageTask->id.'/result', $message, $headers)->assertOk();
        $reminder->set('manualBody', 'New unsaved wording')->call('useAssistantResult')->assertSee('The source changed')->assertSet('manualBody', 'New unsaved wording');
        $reminder->set('manualBody', $messageTask->input['context']['text'])->call('useAssistantResult')->assertSet('manualBody', $message['content'])->assertSet('manualSubject', $originalSubject);
        $this->assertDatabaseCount('deliveries', 0);
        $intake = Livewire::test(Desk::class)->call('createDraft')->set('requestSummary', 'Two original requests')->set('requestDescription', 'Please fix the invoice issue. Please add the part pictures. Contact original@example.test.')->set('requester', 'Original Requester <original@example.test>')->call('openAssistant', 'intake')->call('runAssistant');
        $intakeTask = AiReview::findOrFail($intake->get('assistantReviewId'));
        $split = ['summary' => 'Two independent requests', 'content' => '', 'filters' => [], 'parts' => [['title' => 'Invoice issue', 'content' => 'Fix the invoice issue.', 'quote' => 'Please fix the invoice issue.'], ['title' => 'Part pictures', 'content' => 'Add the part pictures.', 'quote' => 'Please add the part pictures.']]];
        $this->postJson('/local-agent/reviews/'.$intakeTask->id.'/result', $split, $headers)->assertOk();
        $intake->call('useAssistantResult')->assertSet('requestOriginal', $intakeTask->input['context']['text'])->assertSet('requestParts.0.selected', true)->assertSet('requestParts.1.title', 'Part pictures');
        $this->assertStringContainsString('original@example.test', $intake->get('requestParts')[1]['description']);
        $apiTask = $service->prepareAssistance('daily', ['day' => '2026-11-11', 'facts' => 'One manual send recorded, delivery unknown.', 'version' => 'synthetic', 'text' => ''], 'openai', 'Rewrite only these facts', 'gpt-5-mini');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/responses' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['summary' => 'Factual wording', 'content' => 'One manual send was recorded; delivery is unknown.', 'filters' => [], 'parts' => []])]]]], 'usage' => ['input_tokens' => 40, 'output_tokens' => 15]])]);
        $service->analyze($apiTask);
        $this->assertSame('ready', $apiTask->fresh()->state, $apiTask->fresh()->error ?? '');
        $this->assertSame(40, $apiTask->fresh()->input['usage']['input_tokens']);
        $this->postJson('/local-agent/reviews/'.$apiTask->id.'/result', $result, $headers)->assertUnprocessable();
        Workspace::put('codex_models', [['id' => 'local-model', 'name' => 'Local model']]);
        Workspace::put('codex_model', 'local-model');
        Workspace::put('codex_workspace_path', '/tmp/synthetic-workspace');
        Workspace::put('agent_status', ['mode' => 'service', 'authenticated' => true, 'heartbeat' => now()->toIso8601String()]);
        $local = Livewire::test(Desk::class, ['section' => 'tickets'])->call('openAssistant', 'filters')->set('assistantQuestion', 'Find tickets needing a three-day check')->call('runAssistant', 'dashboard')->assertHasNoErrors();
        $localReview = AiReview::findOrFail($local->get('assistantReviewId'));
        $localRun = AgentRun::where('ai_review_id', $localReview->id)->firstOrFail();
        $local->call('runAssistant', 'dashboard');
        $this->assertSame(1, AgentRun::where('ai_review_id', $localReview->id)->count());
        $panel = Livewire::test(AgentPanel::class, ['reviewId' => $localReview->id])->assertSee('Dashboard assistance')->call('cancelRun');
        $this->assertSame('cancelled', $localRun->fresh()->state);
        $local->call('runAssistant', 'dashboard');
        $this->assertSame(2, AgentRun::where('ai_review_id', $localReview->id)->count());
        $next = $this->postJson('/local-agent/next', [], $headers)->assertOk()->json('run');
        $this->assertSame($localReview->id, AgentRun::findOrFail($next['id'])->ai_review_id);
        $this->postJson('/local-agent/runs/'.$next['id'].'/event', ['state' => 'completed', 'result' => json_encode($result)], $headers)->assertOk();
        $this->assertSame('ready', $localReview->fresh()->state);
        Livewire::test(AgentPanel::class, ['reviewId' => $localReview->id])->call('resumeRun')->assertSee('Use task feedback to create a new saved revision');
        $tagSet = [
            ['id' => 'review-blue', 'name' => Ticket::REVIEW_LABELS['blue']],
            ['id' => 'review-green', 'name' => Ticket::REVIEW_LABELS['green']],
            ['id' => 'review-peer', 'name' => Ticket::REVIEW_LABELS['peer']],
            ['id' => 'unrelated', 'name' => 'Keep this tag'],
        ];
        $connection = Integration::findOrFail('youtrack');
        $connection->update(['settings' => array_merge($connection->settings, ['tags' => $tagSet])]);
        $labelIds = [];
        $snapshots = [];
        foreach (range(1, 8) as $number) {
            $payload = $issue;
            $payload['id'] = '2-label-'.$number;
            $payload['idReadable'] = 'REQ-LABEL-'.$number;
            $payload['summary'] = 'Review-label fixture '.$number;
            $payload['tags'] = match ($number) {
                2 => [$tagSet[0]], 3 => [$tagSet[1]], 4 => [$tagSet[0], $tagSet[1], $tagSet[3]], 6 => [$tagSet[2]], default => []
            };
            $payload['comments'] = [['id' => 'label-comment-'.$number, 'created' => now()->subDays(4)->getTimestampMs(), 'text' => 'Explicitly review this result before deciding the next step.', 'author' => ['id' => $number === 5 ? 'reporter-ai' : 'label-dev', 'fullName' => $number === 5 ? 'Reporter' : 'Developer']]];
            $payload['customFields'][0]['value'] = ['id' => 'waiting-review', 'name' => 'Waiting for review'];
            $record = Ticket::create(['remote_id' => $payload['id'], 'identifier' => $payload['idReadable'], 'summary' => $payload['summary'], 'description' => $payload['description'], 'status' => 'Waiting for review', 'priority' => 'Normal', 'reporter' => $payload['reporter'], 'tags' => $payload['tags'], 'comments' => $payload['comments'], 'payload' => $payload, 'version' => YouTrack::version($payload), 'source_created_at' => now()->subDays(10), 'source_updated_at' => now(), 'synced_at' => now()]);
            $labelIds[] = $record->id;
            $snapshots[$record->id] = $payload;
        }
        Proposal::create(['ticket_id' => $labelIds[6], 'kind' => 'tag', 'state' => 'uncertain', 'baseline' => $snapshots[$labelIds[6]], 'data' => ['operation' => 'add', 'tag_id' => 'review-blue']]);
        $labelApi = Mockery::mock(YouTrack::class);
        $labelApi->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $labelApi->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $labelRefreshes = 0;
        $labelApi->shouldReceive('importMatches')->andReturnUsing(function () use ($labelIds, &$labelRefreshes) {
            if (++$labelRefreshes > 1) {
                Ticket::findOrFail($labelIds[7])->update(['status' => 'Done', 'resolved' => true]);
            }

            return 8;
        });
        $labelApi->shouldReceive('fresh')->andReturnUsing(fn ($identifier) => $snapshots[Ticket::where('identifier', $identifier)->value('id')]);
        $labelApi->shouldReceive('request')->once()->with('POST', 'issues/2-label-1/tags', ['id' => 'review-blue'])->andReturn(['id' => 'review-blue']);
        $labelApi->shouldReceive('request')->once()->with('POST', 'issues/2-label-6/tags', ['id' => 'review-blue'])->andReturn(['id' => 'review-blue']);
        foreach ([3, 5] as $number) {
            $labelApi->shouldReceive('request')->once()->with('POST', 'issues/2-label-'.$number.'/tags', ['id' => 'review-blue'])->andReturn(['id' => 'review-blue']);
        }
        $labelApi->shouldNotReceive('request')->with('DELETE', 'issues/2-label-4/tags/review-green', []);
        $this->app->instance(YouTrack::class, $labelApi);
        $labels = Livewire::test(Desk::class, ['section' => 'actions'])->assertSet('aiTab', 'analyze')->call('useActionPreset', 'tags')->set('search', 'Review-label fixture')->assertSet('includeReminded', true)->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 8);
        $labels->call('recoverDraft', ['kind' => 'page'], ['aiTicketIds' => $labelIds])->assertSet('aiTicketIds', fn ($ids) => count($ids) === 8 && in_array($labelIds[1], $ids, true));
        $connection->update(['settings' => array_merge($connection->settings, ['tags' => [$tagSet[0]]])]);
        $labels->set('aiTicketIds', [$labelIds[0]])->call('prepareReviewLabels')->assertHasNoErrors();
        $this->assertSame('change', $labels->get('reviewLabelPreview')[0]['state'], 'An optional blue tag action does not require a green tag to exist.');
        $connection->update(['settings' => array_merge($connection->settings, ['tags' => $tagSet])]);
        $labels->call('setReviewLabelView', 'both')->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1)->call('setReviewLabelView', 'all')->set('aiTicketIds', $labelIds)->call('prepareReviewLabels')->assertHasNoErrors();
        $preview = collect($labels->get('reviewLabelPreview'));
        $this->assertSame(4, $preview->where('state', 'change')->count());
        $this->assertSame(2, $preview->where('state', 'unchanged')->count());
        $this->assertSame(2, $preview->where('state', 'blocked')->count());
        $this->assertSame([Ticket::REVIEW_LABELS['blue'], Ticket::REVIEW_LABELS['green'], 'Keep this tag'], $preview->firstWhere('id', $labelIds[3])['after']);
        $this->assertSame('change', $preview->firstWhere('id', $labelIds[4])['state'], 'Adding an optional tag is not an email or a change of ownership.');
        $proposalIds = $labels->get('aiActionIds');
        $this->assertCount(4, $proposalIds);
        $firstDraft = Proposal::findOrFail($proposalIds[0]);
        $extraTag = Proposal::create(['ticket_id' => $firstDraft->ticket_id, 'kind' => 'tag', 'state' => 'draft', 'baseline' => $firstDraft->baseline, 'data' => array_merge($firstDraft->data, ['tag_id' => 'unrelated', 'manual_key' => 'another-owner-tag-choice'])]);
        try {
            $service->apply([$firstDraft->id, $extraTag->id], 'tags');
            $this->fail('Two same-snapshot tag writes for one ticket must not run sequentially.');
        } catch (ValidationException) {
            $this->assertSame('draft', $firstDraft->fresh()->state);
            $this->assertSame('draft', $extraTag->fresh()->state);
        }
        $labels->call('reviewAiBulk')->assertViewHas('aiPreview', fn ($rows) => $rows->count() === 4)->call('applyAiBulk')->assertHasErrors('aiBulkConfirmed')->set('aiBulkConfirmed', true)->call('applyAiBulk')->assertHasNoErrors()->assertSet('aiTab', 'suggestions')->assertSet('reviewLabelPreview', []);
        $this->assertSame(['applied'], Proposal::whereIn('id', $proposalIds)->distinct()->pluck('state')->all());
        $labels->call('$refresh')->assertViewHas('unreadActionCount', fn ($count) => $count >= 2)->assertViewHas('notificationKeys', fn ($keys) => count(array_filter($keys, fn ($key) => str_starts_with($key, 'action:'))) >= 2)->call('openActionNotification', $proposalIds[0])->assertRedirect();
        $this->assertContains($proposalIds[0].':applied', Workspace::preference('action_seen:'.auth()->id()));
        $ticket->update(['payload' => $issue, 'description' => $quote, 'version' => YouTrack::version($issue)]);
        $nativeMetadata = AiReview::create(['provider' => 'codex', 'state' => 'prepared', 'input' => $review->input]);
        $this->postJson('/local-agent/reviews/'.$nativeMetadata->id.'/result', ['changes' => [], 'recommendations' => []], $headers)->assertOk()->assertJsonPath('saved', true)->assertJsonPath('published', false);
        $metadataFeedback = Livewire::test(Desk::class, ['section' => 'actions'])->call('openAiReview', $nativeMetadata->id)->set('aiProvider', 'openai')->set('assistantQuestion', 'Recheck the status against the exact invoice evidence.')->call('refineAiReview')->assertHasNoErrors();
        $apiRevision = AiReview::findOrFail($metadataFeedback->get('aiReviewId'));
        $this->assertSame('openai', $apiRevision->provider);
        $this->assertSame($nativeMetadata->id, $apiRevision->input['parent_id']);
        $this->assertSame($apiRevision->id, $metadataFeedback->get('assistantReviewId'));
        Queue::assertPushed(AnalyzeTickets::class, fn ($job) => $job->reviewId === $apiRevision->id);
        $metadataFeedback->set('aiProvider', 'codex')->set('assistantQuestion', 'Use Codex to reconsider the assignee evidence.')->call('refineAiReview')->assertHasNoErrors()->assertDispatched('open-codex');
        $nativeRevision = AiReview::findOrFail($metadataFeedback->get('aiReviewId'));
        $this->assertSame('codex', $nativeRevision->provider);
        $this->assertSame($apiRevision->id, $nativeRevision->input['parent_id']);
        $this->assertSame('ready', $nativeMetadata->fresh()->state);
        $history = Livewire::test(Desk::class, ['section' => 'actions'])->assertViewHas('aiReviews', fn ($rows) => $rows->total() > 10 && $rows->perPage() === 10)->call('gotoPage', 2, 'aiReviewsPage')->assertViewHas('aiReviews', fn ($rows) => $rows->currentPage() === 2);
        $oldReads = [];
        $rows = [];
        foreach (range(1, 206) as $number) {
            $id = (string) Str::uuid();
            $rows[] = ['id' => $id, 'provider' => 'codex', 'state' => 'ready', 'input' => json_encode(['purpose' => 'filters', 'locale' => 'en', 'model' => 'local-model', 'question' => 'Historical synthetic task '.$number, 'context' => ['catalog' => [], 'text' => '']]), 'result' => json_encode(['summary' => 'Historical result', 'content' => '', 'filters' => [], 'parts' => []]), 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)];
            if ($number <= 205) {
                $oldReads[] = $id.':ready';
            }
        }
        DB::table('ai_reviews')->insert($rows);
        Workspace::put('ai_seen:'.auth()->id(), [...Workspace::preference('ai_seen:'.auth()->id(), []), ...$oldReads]);
        $history->call('$refresh');
        $unread = $history->viewData('unreadAiCount');
        $history->call('openAssistantResult', $id)->assertViewHas('unreadAiCount', fn ($count) => $count === $unread - 1);
        $this->assertContains($oldReads[0], Workspace::preference('ai_seen:'.auth()->id()));

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Integration::findOrFail('youtrack')->update(['secrets' => ['token' => 'synthetic-source-sync-token'], 'settings' => array_merge(Integration::findOrFail('youtrack')->settings, ['project' => ['id' => 'project-sync']])]);
        $remote = array_merge($issue, ['id' => '2-sync', 'idReadable' => 'REQ-SYNC', 'tags' => [], 'comments' => [], 'attachments' => [], 'links' => [], 'summary' => 'Source synchronization', 'description' => 'Preserve the actual source description.', 'reporter' => ['id' => 'sync-reporter', 'fullName' => 'Reporter Sync', 'email' => 'reporter-sync@example.test']]);
        $local = Ticket::create(['remote_id' => $remote['id'], 'identifier' => $remote['idReadable'], 'summary' => $remote['summary'], 'source_created_at' => now()->subDays(10), 'source_updated_at' => now(), 'synced_at' => now(), 'description' => 'Old local description', 'status' => 'Pending', 'priority' => 'Normal', 'reporter' => $remote['reporter'], 'tags' => [], 'payload' => $remote, 'comments' => [], 'version' => YouTrack::version($remote), 'notes' => 'Private investigation stays', 'draft' => 'Unpublished comment stays', 'reviewed_at' => now()->subDay()]);
        $writes = 0;
        $failRefresh = false;
        $created = null;
        $linked = array_merge($remote, ['id' => '2-linked-sync', 'idReadable' => 'REQ-LINKED-SYNC']);
        $matches = true;
        Http::fake(function ($request) use (&$remote, &$writes, &$failRefresh, &$created, &$linked, &$matches, $tagSet) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/mcp') {
                if (($request['method'] ?? '') === 'tools/call') {
                    $writes++;
                    $remote['links'] = [['id' => 'sync-link', 'issues' => [['id' => $linked['id'], 'idReadable' => $linked['idReadable']]]]];
                    $linked['links'] = [['id' => 'sync-link', 'issues' => [['id' => $remote['id'], 'idReadable' => $remote['idReadable']]]]];
                }

                return Http::response(['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => ['content' => [['type' => 'text', 'text' => '{"ok":true}']]]]);
            }
            if ($request->method() === 'GET' && $failRefresh && str_ends_with($path, '/2-sync')) {
                $failRefresh = false;

                return Http::response([], 503);
            }
            if ($request->method() === 'POST' && $path === '/api/issues') {
                $writes++;
                $created = array_merge($remote, ['id' => '2-created-sync', 'idReadable' => 'REQ-CREATED-SYNC', 'summary' => $request['summary'], 'description' => $request['description']]);

                return Http::response($created);
            }
            $source = str_contains($path, 'created-sync') || str_contains($path, 'CREATED-SYNC') ? $created : (str_contains(strtolower($path), 'linked-sync') ? $linked : $remote);
            if ($request->method() === 'GET') {
                if (str_ends_with($path, '/comments')) {
                    return Http::response(array_slice($source['comments'], (int) ($request['$skip'] ?? 0), 100));
                }
                if (str_ends_with($path, '/attachments')) {
                    return Http::response($source['attachments']);
                }
                if ($path === '/api/issues') {
                    return Http::response(((int) ($request['$skip'] ?? 0) || ! $matches) ? [] : [['id' => $remote['id'], 'idReadable' => $remote['idReadable']]]);
                }

                return Http::response($source);
            }
            $writes++;
            if (str_ends_with($path, '/tags')) {
                $remote['tags'][] = $tagSet[0];
            } elseif (str_contains($path, '/tags/')) {
                $remote['tags'] = [];
            } elseif (str_ends_with($path, '/comments')) {
                $remote['comments'][] = ['id' => 'sync-comment', 'text' => $request['text'], 'created' => now()->getTimestampMs(), 'author' => ['id' => 'owner']];
            } else {
                foreach ($request['customFields'] ?? [] as $field) {
                    foreach ($remote['customFields'] as &$value) {
                        if ($value['id'] === $field['id']) {
                            $value = array_merge($value, $field);
                        }
                    }
                    unset($value);
                }
            }
            $remote['updated'] += 1000;
            if (str_ends_with($path, '/tags/review-blue')) {
                $failRefresh = true;
            }

            return Http::response(['id' => str_ends_with($path, '/comments') ? 'sync-comment' : $remote['id']]);
        });
        $realApi = new YouTrack;
        $this->app->instance(YouTrack::class, $realApi);
        $publisher = app(Proposals::class);
        $tagDraft = Proposal::create(['ticket_id' => $local->id, 'kind' => 'tag', 'baseline' => $remote, 'data' => ['origin' => 'manual-action', 'operation' => 'add', 'tag_id' => 'review-blue', 'field' => 'Tags', 'previous' => '', 'suggested' => Ticket::REVIEW_LABELS['blue'], 'reason' => 'Explicit handoff', 'confidence' => 'high']]);
        $publisher->apply($tagDraft);
        $this->assertSame('applied', $tagDraft->fresh()->state);
        $this->assertFalse($tagDraft->sourceRefreshPending());
        $this->assertSame([Ticket::REVIEW_LABELS['blue']], array_column($local->fresh()->tags, 'name'));
        $this->assertSame($remote['description'], $local->fresh()->description);
        $this->assertSame(YouTrack::version($remote), $local->fresh()->version);
        $this->assertSame('Private investigation stays', $local->fresh()->notes);
        $this->assertSame('Unpublished comment stays', $local->fresh()->draft);
        $this->assertNotNull($local->fresh()->reviewed_at);
        $statusDraft = Proposal::create(['ticket_id' => $local->id, 'kind' => 'update', 'baseline' => $remote, 'data' => ['customFields' => [['id' => 'status-instance', 'name' => 'Status', 'value' => ['id' => 's-confirmed', 'name' => 'Confirmed']], ['id' => 'priority-instance', 'name' => 'Priority', 'value' => ['id' => 'p-major', 'name' => 'Major']], ['id' => 'assignee-instance', 'name' => 'Assignee', 'value' => ['id' => 'sync-dev', 'fullName' => 'Developer Sync']]]]]);
        $publisher->apply($statusDraft);
        $this->assertSame(['Confirmed', 'Major', 'sync-dev'], [$local->fresh()->status, $local->fresh()->priority, $local->fresh()->assignee['id']]);
        $statusDraft->refresh()->update(['data' => array_merge($statusDraft->data, ['origin' => 'ai-batch', 'suggestion_ids' => []]), 'result' => json_encode(['id' => $local->remote_id, 'source_refresh_pending' => true])]);
        $child = Proposal::create(['ticket_id' => $local->id, 'kind' => 'update', 'state' => 'applied', 'data' => ['origin' => 'manual-action', 'field' => 'Status', 'previous' => 'Pending', 'suggested' => 'Confirmed', 'reason' => 'Reviewed grouping', 'confidence' => 'high'], 'result' => json_encode(['batch_id' => $statusDraft->id, 'outcome' => $statusDraft->result])]);
        $statusDraft->update(['data' => array_merge($statusDraft->data, ['suggestion_ids' => [$child->id]])]);
        $this->assertTrue($child->sourceRefreshPending());
        $writeCount = $writes;
        Livewire::test(Desk::class, ['section' => 'actions'])->call('refreshPublishedTicket', $child->id)->assertSee('Nothing was published again.');
        $this->assertFalse($child->fresh()->sourceRefreshPending());
        $this->assertSame($writeCount, $writes);
        $commentDraft = Proposal::create(['ticket_id' => $local->id, 'kind' => 'comment', 'baseline' => $remote, 'data' => ['text' => 'Verified current findings']]);
        $publisher->apply($commentDraft);
        $this->assertSame('Verified current findings', $local->fresh()->comments[0]['text']);
        $removeDraft = Proposal::create(['ticket_id' => $local->id, 'kind' => 'tag', 'baseline' => $remote, 'data' => ['origin' => 'manual-action', 'operation' => 'remove', 'tag_id' => 'review-blue', 'field' => 'Tags', 'previous' => Ticket::REVIEW_LABELS['blue'], 'suggested' => 'None', 'reason' => 'Reviewed removal', 'confidence' => 'high']]);
        $publisher->apply($removeDraft);
        $this->assertSame('applied', $removeDraft->fresh()->state);
        $this->assertTrue($removeDraft->sourceRefreshPending());
        $this->assertNotEmpty($local->fresh()->tags);
        app()->setLocale('de');
        Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $removeDraft->id)->assertSee('Lokale Aktualisierung ausstehend')->assertSee('Lokales Ticket aktualisieren');
        app()->setLocale('en');
        $writeCount = $writes;
        Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $removeDraft->id)->assertSee('Local refresh pending')->call('refreshPublishedTicket', $removeDraft->id)->assertSee('Nothing was published again.')->assertDontSee('Local refresh pending');
        $this->assertSame($writeCount, $writes);
        $this->assertSame([], $local->fresh()->tags);
        $this->assertFalse($removeDraft->fresh()->sourceRefreshPending());
        $sourceMail = MailMessage::create(['remote_id' => 'sync-intake', 'thread_id' => 'sync-intake-thread', 'subject' => 'Source for created ticket', 'sender' => 'source-sync@example.test', 'body' => 'Required result', 'received_at' => now()]);
        $createDraft = Proposal::create(['mail_message_id' => $sourceMail->id, 'kind' => 'create', 'baseline' => [], 'data' => ['summary' => 'Created and synchronized', 'description' => 'Required result', 'requester' => 'External requester', 'source' => 'Manual request', 'reference' => 'source-sync-case', 'duplicates_reviewed' => true]]);
        $publisher->apply($createDraft);
        $this->assertSame('REQ-CREATED-SYNC', Ticket::findOrFail($createDraft->fresh()->ticket_id)->identifier);
        $this->assertFalse($createDraft->sourceRefreshPending());
        $this->assertSame($createDraft->ticket_id, $sourceMail->fresh()->ticket_id);
        Integration::where('name', 'youtrack')->update(['synced_at' => now()->subDay(), 'status' => 'attention']);
        $rule = ReminderRule::create(['ticket_id' => $local->id, 'request_id' => 'manual:sync', 'evidence' => 'Request a response', 'recipient_id' => 'sync-reporter', 'recipient_role' => 'reporter', 'recipient_name' => 'Reporter Sync', 'recipient_email' => 'reporter-sync@example.test', 'requested_at' => now()->subDays(2), 'sent_at' => now()->subDay(), 'due_at' => now()->addDays(3), 'interval_days' => 3, 'status' => 'waiting', 'channels' => ['manual_email'], 'subject' => 'REQ-SYNC', 'template' => 'Review the ticket', 'identity_verified' => true]);
        $remote['comments'][] = ['id' => 'sync-reply', 'created' => now()->getTimestampMs(), 'text' => 'I have reviewed the result.', 'author' => ['id' => 'sync-reporter', 'fullName' => 'Reporter Sync']];
        $remote['customFields'][0]['value'] = ['id' => 'waiting-review', 'name' => 'Waiting for review'];
        $remote['summary'] = 'Changed known ticket from live search';
        $live = Livewire::test(Desk::class, ['section' => 'tickets'])->set('liveQuery', 'id: REQ-SYNC')->call('runLiveSearch')->assertHasNoErrors()->assertSee('Live results and ticket snapshots refreshed.');
        $this->assertSame('Changed known ticket from live search', $local->fresh()->summary);
        $this->assertSame('Waiting for review', $local->fresh()->status);
        $this->assertSame('review', $rule->fresh()->status);
        $matches = false;
        $live->call('refreshSources', true)->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 0);
        $this->assertSame(0, $writes - $writeCount - 1);
        $this->assertSame('Private investigation stays', $local->fresh()->notes);
        $linkDraft = Proposal::create(['ticket_id' => $local->id, 'kind' => 'link', 'baseline' => $remote, 'data' => ['target' => $linked['idReadable'], 'link_type' => 'relates to']]);
        $writeCount = $writes;
        $publisher->apply($linkDraft);
        $this->assertSame('applied', $linkDraft->fresh()->state);
        $this->assertFalse($linkDraft->sourceRefreshPending());
        $this->assertSame($linked['id'], $local->fresh()->payload['links'][0]['issues'][0]['id']);
        $this->assertSame($remote['id'], Ticket::where('remote_id', $linked['id'])->firstOrFail()->payload['links'][0]['issues'][0]['id']);
        $this->assertSame($writeCount + 1, $writes);

        $this->app->forgetInstance(YouTrack::class);
        $source = Mockery::mock(YouTrack::class);
        $source->shouldReceive('importMatches')->andReturnNull();
        $this->app->instance(YouTrack::class, $source);
        $email = "From: Reporter Example <reporter@example.test>\r\nSubject: Invoice screen problem\r\nMessage-ID: <investigate@example.test>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=example\r\n\r\n--example\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nThe invoice action shows no result. Check document 15.\r\n--example\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=report.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('%PDF-1.4 Synthetic reporter document')."\r\n--example--\r\n";
        $ticketsBefore = Ticket::count();
        $proposalsBefore = Proposal::count();
        $intake = Livewire::test(Desk::class)->call('createDraft')->set('eml', UploadedFile::fake()->createWithContent('report.eml', $email))->call('importEml')->assertSet('requestSummary', 'Invoice screen problem')->assertSet('requestOriginal', 'The invoice action shows no result. Check document 15.')->call('startIntakeInvestigation')->assertHasErrors('intakeInvestigationType');
        $intake->set('intakeInvestigationType', 'reproduce')->call('startIntakeInvestigation')->assertHasNoErrors();
        $case = AiReview::where('input->context->investigate', true)->latest('created_at')->firstOrFail();
        $this->assertSame('reproduce', $case->input['context']['investigation_type']);
        $this->assertSame($ticketsBefore, Ticket::count());
        $this->assertSame($proposalsBefore, Proposal::count());
        $this->assertSame('prepared', $case->state);
        $context = $service->context($case);
        $this->assertSame('report.pdf', $context['context']['attachments'][0]['name']);
        $this->getJson('/local-agent/reviews/'.$case->id.'/source')->assertUnauthorized();
        $this->withHeaders($headers)->get('/local-agent/reviews/'.$case->id.'/source')->assertOk()->assertContent($email);
        $this->withHeaders($headers)->get('/local-agent/reviews/'.$case->id.'/source/attachments/0')->assertOk()->assertContent('%PDF-1.4 Synthetic reporter document');
        $this->withHeaders($headers)->get('/local-agent/reviews/'.$case->id.'/source/attachments/99')->assertNotFound();
        $this->get(route('intake.attachment', [$case->input['context']['source_id'], 0]))->assertOk()->assertContent('%PDF-1.4 Synthetic reporter document');
        $this->assertStringContainsString('qa-ticket', urldecode($service->codexLink($case)));
        $panel = Livewire::test(Desk::class, ['section' => 'qa'])->call('openAssistantResult', $case->id)->call('useAssistantResult')->assertSee('Complete the chosen investigation type');
        $report = ['mode' => 'intake', 'classification' => 'Reproduced', 'environment' => 'local', 'host' => 'http://localhost', 'observed_at' => now()->toIso8601String(), 'role' => 'Synthetic tester', 'provenance' => 'Synthetic local behavior, not a reporter case verification', 'steps' => ['Open invoice 15', 'Press Create invoice'], 'recommended_action' => 'confirmed', 'recommendation_reason' => 'The invoice action needs a fix.', 'checks' => [['criterion' => 'Create invoice', 'required' => true, 'status' => 'Fail', 'expected' => 'Invoice appears', 'actual' => 'No invoice appeared', 'evidence' => 'Observed empty result and checked the saved state.', 'url' => 'http://localhost/invoices/15', 'steps' => ['Open invoice 15', 'Press Create invoice'], 'image' => 'invoice.png']]];
        $result = ['summary' => 'The invoice action did not create an invoice.', 'content' => "The invoice action did not create an invoice.\n\nSteps: open the invoice and press Create invoice. Expected: one new invoice. Actual: no invoice.", 'filters' => [], 'parts' => [], 'report' => $report];
        $bad = $result;
        unset($bad['report']['checks'][0]['url']);
        $callback = '/local-agent/reviews/'.$case->id.'/result';
        $this->postJson($callback, $bad, $headers)->assertUnprocessable()->assertJsonPath('saved', false);
        $this->assertSame('failed', $case->fresh()->state);
        $imagesBefore = DB::table('draft_images')->count();
        $this->withHeaders($headers)->post($callback, ['result' => json_encode($bad), 'images' => [UploadedFile::fake()->image('invoice.png')]])->assertUnprocessable();
        $this->assertSame($imagesBefore, DB::table('draft_images')->count());
        $this->postJson($callback, $result, $headers)->assertUnprocessable()->assertJsonPath('saved', false);
        $image = UploadedFile::fake()->image('invoice.png');
        $detailImage = UploadedFile::fake()->image('detail.png');
        $this->withHeaders($headers)->post($callback, ['result' => json_encode($result), 'images' => [$image, $detailImage]])->assertOk()->assertJsonPath('published', false);
        $this->withHeaders($headers)->post($callback, ['result' => json_encode($result), 'images' => [$image, $detailImage]])->assertOk();
        $this->assertSame($imagesBefore + 2, DB::table('draft_images')->count());
        $this->postJson($callback, array_merge($result, ['summary' => 'Changed evidence']), $headers)->assertConflict();
        $this->assertTrue($service->intakeReady($case->fresh()));
        $this->assertSame(1, DB::table('action_events')->where('event_key', 'ai-result:'.$case->id)->count());
        $this->assertDatabaseHas('action_events', ['event_key' => 'ai-result:'.$case->id, 'actor' => auth()->user()->email]);
        $this->assertSame($proposalsBefore, Proposal::count());
        $panel->call('openAssistantResult', $case->id)->assertSee('Observed screen')->assertSee('Create invoice')->assertSee('invoice.png')->call('useAssistantResult')->assertSet('intakePublicText', $result['content'])->set('intakePublicText', 'See http://localhost/invoices/15')->call('prepareIntakeOutcome')->assertSee('Keep local URLs');
        $panel->set('intakePublicText', $result['content'])->call('prepareIntakeOutcome')->assertHasNoErrors();
        $proposal = Proposal::where('data->intake_review_id', $case->id)->firstOrFail();
        $this->assertSame('create', $proposal->kind);
        $this->assertSame($result['summary'], $proposal->data['summary']);
        $this->assertFalse($proposal->data['duplicates_reviewed']);
        $this->assertSame($case->input['context']['source_id'], $proposal->intake_source_id);
        $panel->call('prepareIntakeOutcome');
        $this->assertSame(1, Proposal::where('data->intake_review_id', $case->id)->count());
        $proposal->update(['data' => array_merge($proposal->data, ['description' => 'Owner edited wording in Drafts.'])]);
        $panel->set('intakePublicText', 'Different owner wording in the source case.')->call('prepareIntakeOutcome')->assertSee('already has different wording')->assertSee('Ticket wording for review')->assertSet('intakePublicText', 'Different owner wording in the source case.')->assertNotDispatched('desk-saved');
        $this->assertSame('Owner edited wording in Drafts.', $proposal->fresh()->data['description']);

        $sourceDraft = Proposal::create(['intake_source_id' => $case->input['context']['source_id'], 'kind' => 'create', 'state' => 'draft', 'data' => ['summary' => 'Saved email draft', 'description' => 'Original draft wording', 'requester' => 'Original requester', 'source' => 'Original reference', 'reference' => 'keep-this-create-reference', 'customFields' => [], 'duplicates_reviewed' => true]]);
        $draftImage = UploadedFile::fake()->image('owner-draft.png');
        $draftImageId = (string) Str::uuid();
        DB::table('draft_images')->insert(['id' => $draftImageId, 'name' => 'owner-draft.png', 'mime' => 'image/png', 'content' => $draftImage->getContent(), 'created_at' => now()]);
        $draftCount = Proposal::count();
        $draftWrites = $writes;
        $runsBefore = AgentRun::count();
        $draftPanel = Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $sourceDraft->id)->assertSee('Start investigation')->set('proposalSummary', 'Edited invoice request')->set('proposalText', 'The owner wants the invoice action checked, including document 15.'."\n\n![Owner screenshot](/media/".$draftImageId.')')->set('proposalRequester', 'Edited requester')->set('proposalSource', 'Edited source reference')->call('startIntakeInvestigation', $sourceDraft->id)->assertHasErrors('intakeInvestigationType');
        $this->assertSame('Original draft wording', $sourceDraft->fresh()->data['description']);
        foreach (array_keys(Desk::INTAKE_INVESTIGATIONS) as $type) {
            $draftPanel->set('intakeInvestigationType', $type)->call('startIntakeInvestigation', $sourceDraft->id)->assertHasNoErrors();
        }
        $draftCase = AiReview::where('input->context->proposal_id', $sourceDraft->id)->where('input->context->investigation_type', 'reproduce')->firstOrFail();
        $draftPanel->set('intakeInvestigationType', 'reproduce')->call('startIntakeInvestigation', $sourceDraft->id);
        $this->assertSame(count(Desk::INTAKE_INVESTIGATIONS), AiReview::where('input->context->proposal_id', $sourceDraft->id)->count());
        $this->assertSame($draftCount, Proposal::count());
        $this->assertSame($runsBefore, AgentRun::count());
        $this->assertSame('Edited requester', $draftCase->input['context']['requester']);
        $this->assertSame('Edited invoice request', $draftCase->input['context']['title']);
        $this->assertStringContainsString('document 15', $draftCase->input['context']['text']);
        $this->assertSame('report.pdf', $service->context($draftCase)['context']['attachments'][0]['name']);
        $this->assertSame('owner-draft.png', $service->context($draftCase)['context']['attachments'][1]['name']);
        $this->assertStringNotContainsString('/media/', $service->context($draftCase)['context']['text']);
        $this->withHeader('Authorization', 'Bearer invalid')->getJson('/local-agent/reviews/'.$draftCase->id.'/source/attachments/1')->assertUnauthorized();
        $this->withHeaders($headers)->get('/local-agent/reviews/'.$draftCase->id.'/source/attachments/1')->assertOk()->assertContent($draftImage->getContent())->assertHeader('Content-Type', 'image/png');
        $this->getJson('/local-agent/reviews/'.$draftCase->id.'/source/attachments/2', $headers)->assertNotFound();
        $this->assertDatabaseHas('intake_sources', ['id' => $case->input['context']['source_id'], 'raw_email' => $email, 'text' => 'The invoice action shows no result. Check document 15.']);
        $draftPanel->call('createDraft')->assertSet('proposalId', null)->assertDontSee('Investigate this draft')->assertSeeHtml('id="select-intakeinvestigationtype"')->assertDontSeeHtml('id="draft-investigation-type"');
        $draftPanel->call('openProposal', $sourceDraft->id)->assertSee('Open saved investigation');
        $draftCasePanel = Livewire::test(Desk::class, ['section' => 'qa'])->call('openAssistantResult', $draftCase->id)->assertSee('Return to source draft')->call('runAssistant', 'dashboard')->assertSee('The qa-ticket skill is unavailable');
        $this->assertSame($runsBefore, AgentRun::count());
        Workspace::put('agent_status', ['mode' => 'service', 'authenticated' => true, 'heartbeat' => now()->toIso8601String(), 'skills' => ['qa-ticket']]);
        $draftCasePanel->call('runAssistant', 'dashboard')->assertHasNoErrors()->assertSet('problem', '');
        $draftRun = AgentRun::where('ai_review_id', $draftCase->id)->firstOrFail();
        $this->assertSame('investigation', $draftRun->purpose);
        $this->assertStringContainsString('Edited invoice request', $draftRun->prompt);
        $this->assertStringContainsString('/source/attachments/0', $draftRun->prompt);
        $draftResult = $result;
        unset($draftResult['report']['checks'][0]['image']);
        $service->receive($draftCase, $draftResult);
        $this->postJson('/local-agent/runs/'.$draftRun->id.'/event', ['state' => 'completed', 'result' => 'Saved findings for preview.'], $headers)->assertOk();
        $this->assertSame('completed', $draftRun->fresh()->state);
        $sourceDraft->refresh()->update(['data' => array_merge($sourceDraft->data, ['description' => 'Newer owner wording must stay.'])]);
        $draftCasePanel->call('openAssistantResult', $draftCase->id)->call('useAssistantResult')->call('prepareIntakeOutcome')->assertSee('Your newer edits and findings were kept');
        $this->assertSame('Newer owner wording must stay.', $sourceDraft->fresh()->data['description']);
        $this->assertSame($draftCount, Proposal::count());
        $draftPanel->call('openProposal', $sourceDraft->id)->set('intakeInvestigationType', 'reproduce')->call('startIntakeInvestigation', $sourceDraft->id);
        $updatedCase = AiReview::where('input->context->proposal_id', $sourceDraft->id)->where('input->context->text', 'Newer owner wording must stay.')->firstOrFail();
        $service->receive($updatedCase, $draftResult);
        $draftCasePanel->call('openAssistantResult', $updatedCase->id)->call('useAssistantResult')->call('prepareIntakeOutcome')->assertHasNoErrors()->assertRedirect(route('workspace.proposal', ['reference' => $sourceDraft->id]));
        $sourceDraft->refresh();
        $this->assertSame($draftCount, Proposal::count());
        $this->assertSame($draftResult['content'], $sourceDraft->data['description']);
        $this->assertSame('keep-this-create-reference', $sourceDraft->data['reference']);
        $this->assertSame($updatedCase->id, $sourceDraft->data['intake_review_id']);
        $this->assertFalse($sourceDraft->data['duplicates_reviewed']);
        $draftCasePanel->call('prepareIntakeOutcome')->assertHasNoErrors();
        $this->assertSame(1, DB::table('action_events')->where('event_key', 'intake-draft:'.$updatedCase->id)->count());
        $draftPanel->call('openProposal', $sourceDraft->id)->set('intakeInvestigationType', 'custom')->call('startIntakeInvestigation', $sourceDraft->id);
        $continuation = AiReview::where('input->context->proposal_id', $sourceDraft->id)->where('input->context->investigation_type', 'custom')->where('input->parent_id', $updatedCase->id)->firstOrFail();
        $this->assertSame($updatedCase->fresh()->result, $continuation->input['previous_result']);
        foreach (['applied', 'deleted'] as $state) {
            $unavailable = Proposal::create(['intake_source_id' => $sourceDraft->intake_source_id, 'kind' => 'create', 'state' => 'draft', 'data' => ['summary' => 'Later unavailable draft', 'description' => 'Check this source', 'requester' => 'Reporter', 'source' => 'Synthetic source']]);
            $draftPanel->call('openProposal', $unavailable->id)->set('intakeInvestigationType', 'reproduce')->call('startIntakeInvestigation', $unavailable->id);
            $unavailableCase = AiReview::where('input->context->proposal_id', $unavailable->id)->firstOrFail();
            $state === 'deleted' ? $unavailable->delete() : $unavailable->update(['state' => 'applied']);
            $service->receive($unavailableCase, $draftResult);
            $draftCasePanel->call('openAssistantResult', $unavailableCase->id)->call('useAssistantResult')->call('prepareIntakeOutcome')->assertSee('The source draft is no longer editable');
            $this->assertSame('ready', $unavailableCase->fresh()->state);
        }
        Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $commentDraft->id)->assertSee('Investigate ticket')->assertDontSee('Start investigation');
        $this->assertSame($draftWrites, $writes);
        $this->assertSame($ticketsBefore, Ticket::count());

        $panel->set('intakeInvestigationType', 'verify')->call('useAssistantResult')->call('prepareIntakeOutcome')->assertSee('Complete the chosen investigation type');
        foreach (['requirements', 'reassess', 'verify', 'custom'] as $type) {
            $typedContext = array_merge($case->input['context'], ['investigation_type' => $type]);
            $typed = $service->prepareAssistance('intake', $typedContext, 'codex', 'Investigate '.$type);
            $typedResult = $result;
            $typedResult['report']['checks'][0]['image'] = '';
            $typedResult['report']['classification'] = 'Not reproduced';
            $typedResult['report']['checks'][0]['status'] = 'Pass';
            if ($type === 'verify') {
                unset($typedResult['report']['classification']);
                $typedResult['report']['mode'] = 'acceptance';
            }
            $service->receive($typed, $typedResult);
            $this->assertSame($type !== 'verify', $service->intakeReady($typed->fresh()), $type);
            $this->assertSame($type, $typed->input['context']['investigation_type']);
        }
        try {
            $service->prepareAssistance('intake', array_merge($case->input['context'], ['text' => str_repeat('Long body ', 4000)]), 'openai', 'Plan only');
            $this->fail('API wording must retain its smaller context budget');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('32 KB', $exception->getMessage());
        }
        $blockedCase = $service->prepareAssistance('intake', $case->input['context'], 'codex', 'Save blocked findings without inventing public wording');
        $blocked = $result;
        $blocked['content'] = '';
        $blocked['report']['classification'] = 'Blocked';
        $blocked['report']['recommended_action'] = 'none';
        $blocked['report']['checks'][0] = array_merge($blocked['report']['checks'][0], ['status' => 'Not verified', 'actual' => 'Not checked', 'evidence' => 'The synthetic test had no browser access.', 'url' => '', 'steps' => [], 'image' => '']);
        $service->receive($blockedCase, $blocked);
        $this->assertSame('ready', $blockedCase->fresh()->state);
        $this->assertSame('', $blockedCase->fresh()->result['content']);
        $this->assertFalse($service->intakeReady($blockedCase->fresh()));
        $emptyWordingCase = $service->prepareAssistance('intake', $case->input['context'], 'codex', 'Keep observed checks while the owner writes the ticket');
        $emptyWording = $result;
        $emptyWording['content'] = '';
        $emptyWording['report']['checks'][0]['image'] = '';
        $service->receive($emptyWordingCase, $emptyWording);
        $panel->call('openAssistantResult', $emptyWordingCase->id)->call('useAssistantResult')->assertSet('intakeEditing', true)->assertSet('intakePublicText', '')->call('prepareIntakeOutcome')->assertHasErrors('intakePublicText')->assertSet('intakeEditing', true);
        $panel->call('openAssistantResult', $emptyWordingCase->id)->assertSet('intakeEditing', false)->call('recoverDraft', ['kind' => 'assistance', 'assistance' => $emptyWordingCase->id], ['intakePublicText' => ''])->assertSet('intakeEditing', true);
        $apiCase = $service->prepareAssistance('intake', $case->input['context'], 'openai', 'Plan only');
        try {
            $service->receive($apiCase, $result);
            $this->fail('API wording cannot claim tool verification');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $service->receive($apiCase, array_diff_key($result, ['report' => true]));
        $this->assertFalse($service->intakeReady($apiCase->fresh()));
        $this->assertStringContainsString('no browser', $service->instructions($apiCase));
        $targetContext = array_merge($case->input['context'], ['target' => ['id' => $ticket->id, 'identifier' => $ticket->identifier, 'summary' => $ticket->summary, 'version' => $ticket->version, 'baseline' => $issue]]);
        $targetCase = $service->prepareAssistance('intake', $targetContext, 'codex', 'Reproduce before reopening');
        $contextJson = json_encode($service->context($targetCase));
        $this->assertStringNotContainsString('private-signed-access', $contextJson);
        $this->assertStringNotContainsString('private-deleted-content', $contextJson);
        $textResult = $result;
        $textResult['report']['checks'][0]['image'] = '';
        $service->receive($targetCase, $textResult);
        $panel->call('openAssistantResult', $targetCase->id)->call('useAssistantResult')->call('prepareIntakeOutcome')->assertHasNoErrors();
        $reply = Proposal::where('data->intake_review_id', $targetCase->id)->firstOrFail();
        $this->assertSame('comment', $reply->kind);
        $this->assertSame('s-confirmed', $reply->data['status_change']['value']['id']);
        $this->assertNotEmpty(QaReport::where('ticket_id', $ticket->id)->where('report->intake_review_id', $targetCase->id)->first());
        $panel->call('prepareIntakeOutcome');
        $this->assertSame(1, Proposal::where('data->intake_review_id', $targetCase->id)->count());
        $ticket->update(['version' => 'newer-version']);
        $panel->call('prepareIntakeOutcome')->assertSee('The existing ticket changed');
        $this->assertSame($ticketsBefore, Ticket::count());

        $rejected = Proposal::create(['kind' => 'create', 'state' => 'draft', 'data' => ['intake_review_id' => $apiCase->id, 'summary' => 'Unsafe automatic publication', 'description' => 'Not verified', 'duplicates_reviewed' => true]]);
        try {
            app(Proposals::class)->apply($rejected);
            $this->fail('Unverified case must not publish');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('incomplete', $exception->getMessage());
        }
        $this->assertSame('draft', $rejected->fresh()->state);
        $this->assertNull($rejected->fresh()->result);
        Workspace::put('agent_status', ['mode' => 'service', 'authenticated' => true, 'heartbeat' => now()->toIso8601String(), 'skills' => ['qa-ticket']]);
        $freshCase = $service->prepareAssistance('intake', $case->input['context'], 'codex', 'Observe this source again', parent: $case);
        $local = Livewire::test(Desk::class, ['section' => 'qa'])->call('openAssistantResult', $freshCase->id)->call('runAssistant', 'dashboard')->assertDispatched('desk-saved', fn ($event, $data) => in_array('intakeInvestigationType', $data['models'], true));
        $run = AgentRun::where('ai_review_id', $freshCase->id)->firstOrFail();
        $this->assertSame('investigation', $run->purpose);
        $this->assertNull($run->qa_report_id);
        $this->assertStringContainsString('source_id', $run->prompt);
        $this->assertStringContainsString('/local-agent/reviews/'.$freshCase->id.'/result', $run->prompt);
        $this->assertStringContainsString('token_file', $run->prompt);
        $run->update(['state' => 'waiting', 'pending_request' => ['id' => 'local-check', 'method' => 'item/commandExecution/requestApproval', 'params' => []]]);
        Livewire::test(AgentPanel::class, ['reviewId' => $freshCase->id])->assertSee('Dashboard investigation')->call('answerRequest', true, 'local-check');
        $this->assertSame('accept', $run->fresh()->response['result']['decision']);
        $run->update(['state' => 'running', 'pending_request' => null]);
        $service->receive($freshCase, $textResult);
        $this->postJson('/local-agent/runs/'.$run->id.'/event', ['state' => 'completed', 'result' => 'Product Desk updated; preview the saved evidence.'], $headers)->assertOk();
        $this->assertSame('completed', $run->fresh()->state);
        $this->assertSame('ready', $freshCase->fresh()->state);
        $this->assertSame($case->id, $freshCase->input['parent_id']);

        $legacyMail = MailMessage::create(['remote_id' => 'legacy-draft-mail', 'thread_id' => 'legacy-draft-thread', 'subject' => 'Gmail draft documents', 'sender' => 'reporter@example.test', 'body' => 'Check the attached document.', 'selected' => true, 'attachments' => [['id' => 'legacy-document', 'name' => 'legacy.pdf', 'mime' => 'application/pdf']], 'received_at' => now()]);
        Livewire::test(Desk::class, ['section' => 'email'])->call('createDraft', $legacyMail->id)->call('saveRequestDraft')->assertHasNoErrors();
        $legacyDraft = Proposal::where('mail_message_id', $legacyMail->id)->firstOrFail();
        $legacySource = DB::table('intake_sources')->where('id', $legacyDraft->intake_source_id)->first();
        $this->assertSame($legacyMail->id, json_decode($legacySource->attachments, true)[0]['mail_message_id']);
        DB::table('intake_sources')->where('id', $legacySource->id)->update(['attachments' => json_encode($legacyMail->attachments)]);
        $client = new Client;
        $client->setHttpClient(new \GuzzleHttp\Client(['handler' => new MockHandler(array_map(fn () => new Response(200, ['Content-Type' => 'application/json'], json_encode(['data' => rtrim(strtr(base64_encode('%PDF-1.4 Legacy document'), '+/', '-_'), '=')])), range(1, 2)))]));
        $legacyGmail = Mockery::mock(Gmail::class)->makePartial();
        $legacyGmail->shouldReceive('service')->twice()->andReturn(new \Google\Service\Gmail($client));
        $this->app->instance(Gmail::class, $legacyGmail);
        $this->get(route('intake.attachment', [$legacySource->id, 0]))->assertOk()->assertContent('%PDF-1.4 Legacy document');
        Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $legacyDraft->id)->set('intakeInvestigationType', 'requirements')->call('startIntakeInvestigation', $legacyDraft->id)->assertHasNoErrors();
        $legacyCase = AiReview::where('input->context->proposal_id', $legacyDraft->id)->firstOrFail();
        $this->get('/local-agent/reviews/'.$legacyCase->id.'/source/attachments/0', $headers)->assertOk()->assertContent('%PDF-1.4 Legacy document');

        $gmail = Mockery::mock(Gmail::class)->makePartial();
        $gmail->shouldReceive('service')->twice()->andThrow(new \RuntimeException('Synthetic Gmail failure'));
        $this->app->instance(Gmail::class, $gmail);
        $sourceMail->update(['attachments' => [['id' => 'future-document', 'name' => 'future.pdf', 'mime' => 'application/pdf']]]);
        $sourceId = (string) Str::uuid();
        DB::table('intake_sources')->insert(['id' => $sourceId, 'subject' => 'Gmail source', 'sender' => 'reporter@example.test', 'reference' => 'Gmail future intake', 'text' => 'Preserve the source on download failure.', 'attachments' => json_encode([['id' => 'future-document', 'mail_message_id' => $sourceMail->id, 'name' => 'future.pdf', 'mime' => 'application/pdf']]), 'created_at' => now()]);
        $gmailCase = $service->prepareAssistance('intake', array_merge($case->input['context'], ['source_id' => $sourceId]), 'codex', 'Investigate a connected source');
        $this->getJson('/local-agent/reviews/'.$gmailCase->id.'/source/attachments/0', $headers)->assertStatus(502)->assertJsonPath('message', 'Attachment download failed. Reconnect Gmail and retry; cached evidence was retained.');
        $this->assertDatabaseHas('intake_sources', ['id' => $sourceId, 'text' => 'Preserve the source on download failure.']);
        $this->from(route('workspace.assistance', ['reference' => $gmailCase->id]))->get(route('intake.attachment', [$sourceId, 0]))->assertRedirect(route('workspace.assistance', ['reference' => $gmailCase->id]))->assertSessionHas('integration_error');
        $this->get(route('workspace.assistance', ['reference' => $gmailCase->id]))->assertOk()->assertSee('Attachment download failed. Reconnect Gmail and retry; cached evidence was retained.');

        $dependencyRows = [];
        foreach (range(1, 25) as $number) {
            $comments = [
                ['id' => 'dep-old-'.$number, 'text' => 'Max, please confirm the access policy.', 'created' => now()->subDays(2)->getTimestampMs(), 'author' => ['id' => 'requester', 'fullName' => 'Requester']],
                ['id' => 'dep-new-'.$number, 'text' => $number === 3 ? 'The decision is confirmed; Pamela will provide the remaining file.' : 'The access decision is still needed from Maximilian.', 'created' => now()->subDay()->getTimestampMs(), 'author' => ['id' => 'max-account', 'fullName' => 'Maximilian Bildau', 'login' => 'maximilian.bildau1', 'email' => 'maximilian@example.test']],
                ['id' => 'dep-deleted-'.$number, 'text' => 'Deleted dependency evidence', 'deleted' => true, 'created' => now()->getTimestampMs(), 'author' => ['id' => 'deleted-person', 'fullName' => 'Deleted-only person']],
            ];
            $dependencyRows[] = ['remote_id' => 'dependency-'.$number, 'identifier' => 'REQ-DEP-'.$number, 'summary' => 'Dependency case '.$number, 'status' => ['Examination', 'Examination_02', 'Examination_03', 'On Hold', 'On Hold_02'][($number - 1) % 5], 'priority' => 'Normal', 'description' => '<html><head><style>.max-width { width: 100%; }</style></head><body><p>Full access policy description.</p><p>Preserve this final paragraph.</p><a href="mailto:maximilian@example.test">Contact</a></body></html>', 'comments' => json_encode(array_reverse($comments)), 'payload' => '{}', 'version' => 'dependency-version-'.$number, 'source_created_at' => now(), 'source_updated_at' => now(), 'synced_at' => now()];
        }
        Ticket::insert($dependencyRows);
        Ticket::where('identifier', 'REQ-DEP-1')->update(['reporter' => json_encode(['id' => 'max-account', 'fullName' => 'Maximilian Bildau']), 'assignee' => json_encode(['login' => 'login-only-developer'])]);
        $personDesk = Livewire::test(Desk::class, ['section' => 'qa'])->call('beginInvestigations', 'person')
            ->assertSet('investigationView', 'person')->assertSet('includeReminded', true)
            ->assertViewHas('dependencyPeople', fn ($people) => $people->filter(fn ($person) => str_contains($person, 'maximilian'))->values()->all() === ['Maximilian Bildau / maximilian.bildau1 / maximilian@example.test'] && $people->contains('login-only-developer') && ! $people->contains('Deleted-only person'))
            ->set('search', 'Dependency case')->call('openAssistant', 'dependencies')->assertHasErrors('dependencyPerson')
            ->set('dependencyPerson', 'Max / Maximilian Bildau / maximilian.bildau1')->call('openAssistant', 'dependencies')->assertHasNoErrors()
            ->assertSet('assistantProvider', 'codex')->assertSee('Person dependency investigation');
        $context = $personDesk->get('assistantContext');
        $this->assertCount(25, $context['tickets']);
        $this->assertCount(5, array_unique(array_column($context['tickets'], 'status')));
        $this->assertStringContainsString('Preserve this final paragraph.', $context['tickets'][0]['description']);
        $this->assertStringNotContainsString('max-width', $context['tickets'][0]['description']);
        $this->assertStringContainsString('mailto:maximilian@example.test', $context['tickets'][0]['description']);
        $this->assertCount(2, $context['tickets'][0]['comments']);
        $this->assertSame('dep-old-1', $context['tickets'][0]['comments'][0]['id']);
        $this->assertSame('maximilian.bildau1', $context['tickets'][0]['comments'][1]['author']['login']);
        $personDesk->call('runAssistant')->assertHasNoErrors()->assertDispatched('open-codex');
        $personReview = AiReview::findOrFail($personDesk->get('assistantReviewId'));
        $personDesk->call('runAssistant');
        $this->assertSame($personReview->id, $personDesk->get('assistantReviewId'));
        $this->assertStringContainsString('Read later replies', $service->instructions($personReview));
        $dependencyResult = ['summary' => 'Two current dependencies and one historical connection.', 'dependencies' => []];
        foreach ($context['tickets'] as $index => $snapshot) {
            $dependencyResult['dependencies'][] = ['ticket' => $snapshot['identifier'], 'classification' => ['waiting', 'paused', 'mentioned'][$index] ?? 'none', 'needed' => $index === 2 ? 'Max already answered; the remaining file is needed from Pamela.' : ($index < 2 ? 'Confirm the access policy.' : 'No established dependency.'), 'quote' => $index < 3 ? $snapshot['comments'][1]['text'] : '', 'comment_id' => $index < 3 ? $snapshot['comments'][1]['id'] : ''];
        }
        $proposalsBefore = Proposal::count();
        $invalid = $dependencyResult;
        array_pop($invalid['dependencies']);
        $this->postJson('/local-agent/reviews/'.$personReview->id.'/result', $invalid, $headers)->assertUnprocessable();
        $invalid = $dependencyResult;
        $invalid['dependencies'][24]['ticket'] = $invalid['dependencies'][0]['ticket'];
        $this->postJson('/local-agent/reviews/'.$personReview->id.'/result', $invalid, $headers)->assertUnprocessable();
        $invalid = $dependencyResult;
        $invalid['dependencies'][0]['ticket'] = 'REQ-NOT-IN-SCOPE';
        $this->postJson('/local-agent/reviews/'.$personReview->id.'/result', $invalid, $headers)->assertUnprocessable();
        $invalid = $dependencyResult;
        $invalid['dependencies'][0]['quote'] = 'Invented evidence';
        $this->postJson('/local-agent/reviews/'.$personReview->id.'/result', $invalid, $headers)->assertUnprocessable();
        $invalid = $dependencyResult;
        $invalid['dependencies'][0]['quote'] = 'Deleted dependency evidence';
        $invalid['dependencies'][0]['comment_id'] = 'dep-deleted-1';
        $this->postJson('/local-agent/reviews/'.$personReview->id.'/result', $invalid, $headers)->assertUnprocessable();
        $invalid = $dependencyResult;
        $invalid['dependencies'][0]['comment_id'] = 'dep-new-2';
        $this->postJson('/local-agent/reviews/'.$personReview->id.'/result', $invalid, $headers)->assertUnprocessable();
        $this->assertSame('failed', $personReview->fresh()->state);
        $this->assertNull($personReview->fresh()->result);
        $this->postJson('/local-agent/reviews/'.$personReview->id.'/result', $dependencyResult, $headers)->assertOk()->assertJsonPath('published', false);
        $this->postJson('/local-agent/reviews/'.$personReview->id.'/result', $dependencyResult, $headers)->assertOk();
        $this->assertCount(25, $personReview->fresh()->result['dependencies']);
        $personDesk->call('openAssistantResult', $personReview->id)->assertSee('Current dependencies and holds')->assertSee('Historical involvement or mentions only')->assertSee('remaining file is needed from Pamela')->assertDontSee('Load draft for review');
        Ticket::where('identifier', 'REQ-DEP-1')->update(['version' => 'changed-after-investigation']);
        $personDesk->call('$refresh')->assertSee('This ticket changed since the investigation.');
        $this->assertSame($proposalsBefore, Proposal::count());
        Livewire::test(Desk::class, ['section' => 'qa'])->set('investigationSource', 'people')->assertSee('Open combined list')->assertSee($personReview->input['context']['person'])
            ->set('investigationSearch', 'no person matches')->assertViewHas('personInvestigations', fn ($rows) => $rows->total() === 0)
            ->set('investigationSearch', $personReview->input['context']['person'])->assertViewHas('personInvestigations', fn ($rows) => $rows->total() === 1)
            ->set('investigationSource', 'tickets')->assertDontSee('Open combined list')->assertViewHas('personInvestigations', fn ($rows) => $rows->isEmpty());
        $this->get('/assistance/'.$personReview->id)->assertOk()->assertSee('Person dependency investigation');
        try {
            $service->prepareAssistance('dependencies', $context, 'openai', 'Find dependencies on Max');
            $this->fail('A person investigation must use the conversation investigation path.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

    }
}
