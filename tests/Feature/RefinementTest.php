<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeTickets;
use App\Livewire\AgentPanel;
use App\Livewire\DailyJournal;
use App\Livewire\Desk;
use App\Models\AgentRun;
use App\Models\AiReview;
use App\Models\Integration;
use App\Models\Proposal;
use App\Models\QaReport;
use App\Models\ReminderRule;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AiReviews;
use App\Services\Handoffs;
use App\Services\Reports;
use App\Services\Workspace;
use App\Services\YouTrack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class RefinementTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_evidence_filters_models_automatic_limits_and_paired_agent_lifecycle_are_local_and_durable(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $this->travelTo(now()->setDate(2026, 11, 10)->setTime(21, 59));
        $fields = [['id' => 'project-status', 'field' => ['name' => 'Status'], 'bundle' => ['values' => [['id' => 'pending', 'name' => 'Pending'], ['id' => 'review', 'name' => 'Waiting for review']]]]];
        Integration::create(['name' => 'youtrack', 'status' => 'connected', 'settings' => ['schema' => ['properties' => ['Status' => ['enum' => ['Pending', 'Waiting for review']]]], 'fields' => $fields, 'tags' => [['id' => 'followup', 'name' => 'Awaiting reporter']]]]);
        $tickets = collect();
        foreach (range(1, 3) as $number) {
            $issue = ['id' => '2-'.$number, 'idReadable' => 'REQ-'.$number, 'summary' => 'Synthetic requirement '.$number, 'description' => 'This requirement has evidence for the expected workflow.', 'created' => now()->subDays(6)->getTimestampMs(), 'updated' => now()->getTimestampMs(), 'resolved' => null, 'comments' => [['id' => 'comment-'.$number, 'text' => 'Visible conversation needle', 'created' => now()->subDays(5)->getTimestampMs(), 'author' => ['id' => 'dev']]], 'customFields' => [['id' => 'issue-status', 'name' => 'Status', '$type' => 'StateIssueCustomField', 'value' => ['id' => 'pending', 'name' => 'Pending']]]];
            $tickets->push(Ticket::create(['remote_id' => $issue['id'], 'identifier' => $issue['idReadable'], 'summary' => $issue['summary'], 'description' => $issue['description'], 'status' => $number === 1 ? 'Waiting for review' : 'Pending', 'priority' => 'Normal', 'payload' => $issue, 'comments' => $issue['comments'], 'version' => YouTrack::version($issue), 'source_created_at' => now()->subDays(6), 'source_updated_at' => now(), 'synced_at' => now()]));
        }
        $ticket = $tickets->first();
        $desk = Livewire::test(Desk::class, ['section' => 'tickets'])->set('search', 'conversation needle')->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 3)
            ->set('filters', ['status' => ['include' => ['Pending', 'Waiting for review'], 'exclude' => ['Pending']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1)
            ->set('filters', ['created' => ['after' => '2026-99-99']])->assertHasNoErrors()->call('resetFilters');
        $desk->set('filters', ['activity' => ['exclude' => ['reviewed']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 3)->set('filters', ['assignee' => ['exclude' => ['unrelated-person']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 3)->call('resetFilters');
        $desk->set('filterField', 'status')->set('filterValues', ['Pending'])->call('addFilter')->assertHasNoErrors()->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 2);
        $desk->set('viewName', 'My queue')->call('saveView')->call('pinShortcut', 'view:My queue')->call('moveShortcut', 'view:My queue', -1);
        $this->assertContains('view:My queue', Workspace::preference('pinned_shortcuts'));
        $this->assertSame(['queue:review', 'view:My queue', 'go:day', 'queue:followup'], Workspace::preference('pinned_shortcuts'));
        $desk->set('viewName', 'Renamed queue')->call('renameView', 'My queue')->call('resetFilters')->call('loadView', 'Renamed queue')->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 2);
        $this->assertContains('view:Renamed queue', Workspace::preference('pinned_shortcuts'));
        $this->assertNotContains('view:My queue', Workspace::preference('pinned_shortcuts'));
        $desk->call('deleteView', 'Renamed queue')->call('removeFilter', 'status')->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 3);
        $this->assertNotContains('view:Renamed queue', Workspace::preference('pinned_shortcuts'));
        $this->assertSame([], Workspace::preference('saved_views'));
        $desk->set('aiTicketIds', [$ticket->id])->set('aiActionIds', [123])->set('filterValues', ['Pending'])->set('filterBoundary', '10')->call('resetFilters')->assertSet('aiTicketIds', [])->assertSet('aiActionIds', [])->assertSet('filterValues', [])->assertSet('filterBoundary', '')->assertSet('showAiBulk', false);
        $provider = \Mockery::mock(YouTrack::class);
        $provider->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $provider->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $provider->shouldReceive('mcp')->once()->with('get_saved_issue_searches', ['offset' => 0, 'limit' => 100])->andReturn([['name' => 'Provider review', 'query' => 'Status: {Waiting for review}']]);
        $provider->shouldReceive('pages')->once()->with('issues', ['query' => 'project: REQ (Status: {Waiting for review})', 'fields' => 'id,idReadable'])->andReturn([['id' => $ticket->remote_id, 'idReadable' => $ticket->identifier]]);
        $this->app->instance(YouTrack::class, $provider);
        $desk->call('loadYouTrackFavorites')->call('useYouTrackFavorite', 'Provider review')->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1);
        $desk->set('liveQuery', 'Status: Pending')->assertSet('liveSearchKey', null)->assertViewHas('liveSearch', fn ($result) => $result === null);
        $unavailableSearch = \Mockery::mock(YouTrack::class);
        $unavailableSearch->shouldReceive('pages')->once()->andThrow(new \RuntimeException('Synthetic search unavailable'));
        $this->app->instance(YouTrack::class, $unavailableSearch);
        $desk->set('searchSource', 'local')->set('aiTicketIds', [$ticket->id])->set('aiActionIds', [123])->call('useYouTrackFavorite', 'Provider review')->assertSet('searchSource', 'live')->assertSet('aiTicketIds', [])->assertSet('aiActionIds', [])->assertSet('liveSearchKey', null)->assertSet('showAiBulk', false)->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 0)->assertSee('SEARCH_FAILED');
        $this->app->forgetInstance(YouTrack::class);
        $desk->call('resetFilters');
        $shortcut = 'ticket:'.$ticket->id;
        $desk->assertViewHas('suggestedShortcuts', fn ($items) => isset($items[$shortcut]))->call('dismissShortcut', $shortcut)->assertViewHas('suggestedShortcuts', fn ($items) => ! isset($items[$shortcut]));
        $ticket->update(['next_actor' => 'Product manager', 'action_evidence' => 'Clarify the recorded requirement.']);
        $desk->call('$refresh')->assertViewHas('suggestedShortcuts', fn ($items) => ! isset($items[$shortcut]))->call('pinShortcut', $shortcut)->call('unpinShortcut', $shortcut);
        $this->assertNotContains($shortcut, Workspace::preference('pinned_shortcuts'));
        $desk->call('openTicket', $ticket->id)->call('reviewTicket')->call('reviewTicket');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Reviewed activity')->count());
        $desk->set('notes', 'Private evidence')->call('saveLocal')->call('saveLocal');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Saved ticket notes')->count());
        $desk->set('investigationTitle', 'Saved local question')->set('question', 'What can be verified locally?')->set('pastedReport', 'A factual finding')->call('savePastedReport')->call('savePastedReport');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Saved investigation')->count());
        $report = QaReport::findOrFail($desk->get('investigationId'));
        $context = app(Handoffs::class)->prepare($ticket, 'intake', 'Question', $report);
        $this->assertStringContainsString('A factual finding', $context);
        $this->assertStringContainsString('Visible conversation needle', $context);
        Livewire::test(DailyJournal::class)->call('recoverDraft', ['kind' => 'day', 'day' => '2026-11-09'], ['summary' => 'Recovered daily summary', 'priorities' => 'Next local check'])->assertSet('day', '2026-11-09')->assertSet('summary', 'Recovered daily summary')->assertSet('priorities', 'Next local check')->assertSee('Draft recovered.');
        Livewire::test(DailyJournal::class)->call('recoverDraft', ['kind' => 'entry', 'day' => '2026-11-10'], ['title' => 'Recovered meeting', 'notes' => 'Unfinished outside work'])->assertSet('showEntry', true)->assertSet('title', 'Recovered meeting');
        Livewire::test(DailyJournal::class)->call('recoverDraft', ['kind' => 'day', 'day' => '2026-11-10'], ['apiKey' => 'forbidden'])->assertStatus(422);
        $daily = Livewire::test(DailyJournal::class)->call('newEntry')->set('title', 'Client clarification')->set('notes', 'Outside work')->set('outcome', 'blocked')->call('saveEntry')->assertHasNoErrors();
        $entry = DB::table('daily_entries')->first();
        $daily->call('editEntry', $entry->id)->set('outcome', 'done')->call('saveEntry')->call('editEntry', $entry->id)->call('saveEntry');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Resolved blocker')->count());
        Workspace::record('Published update', 'REQ-1', 'Uncertain');
        Workspace::record('Published update', 'REQ-1', 'Remote accepted');
        Workspace::record('System synchronization', 'REQ-2', 'Refreshed', [], 'system-test');
        DB::table('action_events')->where('event_key', 'system-test')->update(['actor' => 'Local scheduler']);
        $facts = app(Reports::class)->day('2026-11-10');
        $this->assertSame(1, $facts['published']);
        $this->assertSame(1, $facts['tickets']->count());
        $this->assertSame(1, $facts['blockers_resolved']);
        $this->assertSame($facts['events']->count() + $facts['entries']->count(), $facts['week_total']);
        $this->assertSame($facts['week_total'], $facts['trend']->firstWhere('day', '2026-11-10')->total);
        $this->assertFalse($facts['events']->contains('actor', 'Local scheduler'));
        Workspace::record('Prepared stand-up agenda', '2026-11-10', 'Local only', [], 'standup:2026-11-10');
        $daily->call('$refresh')->assertSee('Workspace activity')->assertSee('Outside activities')->assertDontSee('No summary run yet.');
        $daily->call('generateSummary')->call('saveDay')->assertHasNoErrors();
        $this->assertStringContainsString('Uncertain', $daily->get('summary'));
        $discarded = Livewire::test(DailyJournal::class)->call('newEntry')->set('title', 'Disposable activity')->call('saveEntry');
        $discardedId = (int) DB::table('daily_entries')->max('id');
        $discarded->call('editEntry', $discardedId)->set('title', 'Discard unsaved title')->call('deleteEntry', $discardedId)
            ->assertSet('showEntry', false)->assertDispatched('desk-saved', fn ($name, $parameters) => $parameters['discardedId'] === 'entry:'.$discardedId && ! in_array('summary', $parameters['models'], true));
        $this->assertFalse(DB::table('daily_entries')->where('id', $discardedId)->exists());
        $observed = app(Reports::class)->day('2026-11-10');
        $snapshot = $observed['review']->latest;
        $observed['review']->update(['latest' => array_merge($snapshot, ['observed_at' => now()->addMinute()->toIso8601String()])]);
        $this->assertSame($observed['version'], app(Reports::class)->day('2026-11-10')['version']);
        $observed['review']->update(['latest' => array_merge($snapshot, ['review' => $snapshot['review'] + 1])]);
        $this->assertNotSame($observed['version'], app(Reports::class)->day('2026-11-10')['version']);
        $observed['review']->update(['latest' => $snapshot]);

        $daily->call('exportDay', 'md')->assertFileDownloaded('bildau-day-2026-11-10.md')->call('exportDay', 'csv')->assertFileDownloaded('bildau-day-2026-11-10.csv');
        $this->travel(2)->minutes();
        $this->assertSame(0, app(Reports::class)->day('2026-11-11')['events']->count());
        $this->assertNull(app(Reports::class)->day('2026-11-09')['review']);
        $settings = Integration::create(['name' => 'openai', 'secrets' => ['api_key' => 'synthetic-model-key'], 'settings' => ['model' => 'test-compatible', 'models' => [['id' => 'test-compatible', 'name' => 'Test compatible']], 'compatible_models' => ['test-compatible']]]);
        Workspace::put('smart_assistance', ['enabled' => false, 'provider' => 'openai', 'daily_limit' => 2]);
        app(AiReviews::class)->scheduleChanged();
        $this->assertDatabaseCount('ai_review_sources', 0);
        Workspace::put('smart_assistance', ['enabled' => true, 'provider' => 'openai', 'daily_limit' => 2]);
        app(AiReviews::class)->scheduleChanged();
        app(AiReviews::class)->scheduleChanged();
        $this->assertDatabaseCount('ai_review_sources', 2);
        Queue::assertPushed(AnalyzeTickets::class, 1);
        $review = AiReview::first();
        $this->assertSame('test-compatible', $review->input['model']);
        $settings->update(['settings' => array_merge($settings->settings, ['model' => 'changed-default'])]);
        $this->assertSame('test-compatible', $review->fresh()->input['model']);
        $review->update(['created_at' => now()->subDay()]);
        $this->assertFalse(app(AiReviews::class)->canStartAutomatic($review));
        $this->assertSame('superseded', $review->fresh()->state);
        $this->assertDatabaseCount('ai_review_sources', 0);
        $settings->update(['settings' => array_merge($settings->settings, ['model' => 'test-compatible'])]);
        app(AiReviews::class)->scheduleChanged();
        $currentReview = AiReview::where('state', 'prepared')->latest('id')->firstOrFail();
        $sourceCheck = \Mockery::mock(YouTrack::class);
        $sourceCheck->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $sourceCheck->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $changedSource = $currentReview->input['tickets'][0]['baseline'];
        $changedSource['description'] .= ' New source evidence.';
        $sourceCheck->shouldReceive('fresh')->once()->andReturn($changedSource);
        $this->app->instance(YouTrack::class, $sourceCheck);
        $this->assertFalse(app(AiReviews::class)->canStartAutomatic($currentReview));
        $this->assertSame('superseded', $currentReview->fresh()->state);
        $this->assertDatabaseCount('ai_review_sources', 0);
        $sourceCheck = \Mockery::mock(YouTrack::class);
        $sourceCheck->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $sourceCheck->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $sourceCheck->shouldReceive('fresh')->once()->andThrow(new \RuntimeException('Synthetic source denial'));
        $this->app->instance(YouTrack::class, $sourceCheck);
        app(AiReviews::class)->scheduleChanged();
        $sourceFailure = AiReview::where('state', 'prepared')->latest('id')->firstOrFail();
        $this->assertFalse(app(AiReviews::class)->canStartAutomatic($sourceFailure));
        $this->assertStringContainsString('AI_SOURCE_UNAVAILABLE', $sourceFailure->fresh()->error);
        $this->assertNotEmpty(Workspace::preference('smart_assistance')['paused_reason']);
        $this->assertDatabaseCount('ai_review_sources', 2);
        Workspace::put('smart_assistance', ['enabled' => false, 'provider' => 'openai', 'daily_limit' => 2]);
        $this->app->forgetInstance(YouTrack::class);
        $manual = app(AiReviews::class)->manual([$ticket->id], ['Status' => 'review'], 'Owner reviewed exact status');
        $this->assertSame(1, $manual);
        $this->assertSame(0, app(AiReviews::class)->manual([$ticket->id], ['Status' => 'review'], 'Owner reviewed exact status'));
        $proposal = Proposal::where('data->origin', 'manual-action')->firstOrFail();
        $this->assertSame('issue-status', $proposal->data['customFields'][0]['id']);
        $this->assertSame('review', $proposal->data['customFields'][0]['value']['id']);
        $this->assertSame(1, app(AiReviews::class)->manual([$ticket->id], [], 'Owner selected discovered tag', ['id' => 'followup', 'operation' => 'add']));
        $this->assertSame(0, app(AiReviews::class)->manual([$ticket->id], [], 'Identical tag draft is skipped', ['id' => 'followup', 'operation' => 'add']));
        $this->assertSame(0, app(AiReviews::class)->manual([$ticket->id], [], 'Absent tag cannot be removed', ['id' => 'followup', 'operation' => 'remove']));
        $tagProposal = Proposal::where('kind', 'tag')->firstOrFail();
        $this->assertSame('followup', $tagProposal->data['tag_id']);
        $this->assertSame('add', $tagProposal->data['operation']);

        $token = 'synthetic-companion-token';
        Workspace::put('local_agent_token_hash', hash('sha256', $token));
        $this->postJson('/local-agent/next')->assertUnauthorized()->assertJsonPath('code', 'AGENT_AUTH_REQUIRED');
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->postJson('/local-agent/next', [], array_merge($headers, ['Origin' => 'http://localhost']))->assertForbidden();
        $this->app['auth']->guard()->logout();
        $this->assertFalse(auth()->check());
        $nativeInput = ['reference' => '8cf79280-7626-4531-840d-652e286a04ee', 'ticket' => $ticket->identifier, 'purpose' => 'reassess', 'question' => 'Does this request still need work?', 'title' => 'Native Codex reassessment'];
        $this->postJson('/local-agent/investigations', $nativeInput)->assertUnauthorized();
        $this->postJson('/local-agent/investigations', $nativeInput, array_merge($headers, ['Origin' => 'http://localhost']))->assertForbidden();
        $this->post('/local-agent/investigations', array_merge($nativeInput, ['ticket' => 'REQ-MISSING']), $headers)->assertUnprocessable()->assertJsonValidationErrors('ticket');
        $registered = $this->postJson('/local-agent/investigations', $nativeInput, $headers)->assertOk()->assertJsonPath('published', false)->json();
        $this->postJson('/local-agent/investigations', $nativeInput, $headers)->assertJsonPath('id', $registered['id']);
        $this->postJson('/local-agent/investigations', array_merge($nativeInput, ['question' => 'Different question']), $headers)->assertConflict();
        $this->getJson('/local-agent/investigations/'.$registered['id'].'/context')->assertUnauthorized();
        $this->getJson('/local-agent/investigations/'.$registered['id'].'/context', $headers)->assertOk()->assertJsonPath('report.question', $nativeInput['question']);
        $eventCount = DB::table('action_events')->count();
        $returned = $this->postJson('/local-agent/investigations/'.$registered['id'].'/findings', ['text' => 'The reported screen still needs a focused check. No runtime acceptance claimed.'], $headers)->assertOk()->assertJsonPath('published', false)->json();
        $this->postJson('/local-agent/investigations/'.$registered['id'].'/findings', ['text' => 'The reported screen still needs a focused check. No runtime acceptance claimed.'], $headers)->assertJsonPath('id', $returned['id']);
        $this->assertSame($eventCount + 1, DB::table('action_events')->count());
        $this->assertDatabaseHas('action_events', ['event_key' => 'qa-findings:'.$returned['id'], 'actor' => $owner->email, 'subject' => $ticket->identifier, 'result' => 'Not verified']);
        $this->actingAs($owner);
        $nativeDay = app(Reports::class)->day(now()->timezone('Africa/Kigali')->toDateString());
        $this->assertTrue($nativeDay['events']->contains('event_key', 'qa-findings:'.$returned['id']));
        $this->assertStringContainsString('Saved investigation findings', app(Reports::class)->dailySummary($nativeDay));
        $this->assertStringContainsString('The reported screen still needs a focused check.', app(Reports::class)->dailySummary($nativeDay));
        $this->assertSame(1, QaReport::where('report->external_reference', $nativeInput['reference'])->count());
        $this->assertSame('Not verified', QaReport::findOrFail($returned['id'])->verdict);
        $factsBeforeWording = app(Reports::class)->day(now()->timezone('Africa/Kigali')->toDateString())['version'];
        $dailyWording = app(AiReviews::class)->prepareAssistance('daily', ['day' => now()->timezone('Africa/Kigali')->toDateString(), 'facts' => 'Saved day facts', 'text' => ''], 'codex', 'Improve only the existing facts.');
        app(AiReviews::class)->receive($dailyWording, ['summary' => 'Factual wording', 'content' => 'Keep the same recorded work.', 'filters' => [], 'parts' => []]);
        $this->assertSame($factsBeforeWording, app(Reports::class)->day(now()->timezone('Africa/Kigali')->toDateString())['version'], 'Generating wording must not change its own factual input and trigger another paid summary.');

        $this->postJson('/local-agent/heartbeat', ['mode' => 'service', 'authenticated' => true, 'models' => [['id' => 'codex-test', 'name' => 'Codex test']], 'skills' => ['qa-ticket'], 'workspace' => '/tmp/test-workspace', 'dashboard_path' => '/tmp/test-dashboard'], $headers)->assertOk();
        Workspace::put('codex_workspace_path', '/tmp/test-workspace');
        Workspace::put('codex_model', 'codex-test');
        Workspace::put('smart_assistance', ['enabled' => true, 'provider' => 'codex', 'daily_limit' => 2]);
        $staleAutomatic = AiReview::create(['provider' => 'codex', 'input' => array_merge($sourceFailure->input, ['automatic' => true, 'model' => 'codex-test']), 'created_at' => now()->subDay()]);
        $staleRun = app(Handoffs::class)->queue('ticket_analysis', 'Synthetic stale input', reviewId: $staleAutomatic->id);
        $this->postJson('/local-agent/next', [], $headers)->assertOk()->assertJsonPath('run', null);
        $this->assertSame('superseded', $staleAutomatic->fresh()->state);
        $this->assertSame('cancelled', $staleRun->fresh()->state);
        Workspace::put('smart_assistance', ['enabled' => false, 'provider' => 'codex', 'daily_limit' => 2]);

        $run = app(Handoffs::class)->queue('investigation', 'Test prompt', reportId: $report->id);
        $this->assertSame($run->id, app(Handoffs::class)->queue('investigation', 'Test prompt', reportId: $report->id)->id);
        $this->postJson('/local-agent/next', [], $headers)->assertOk()->assertJsonPath('run.id', $run->id);
        $this->postJson('/local-agent/next', [], $headers)->assertJsonPath('run', null);
        $this->postJson('/local-agent/runs/'.$run->id.'/event', ['state' => 'waiting', 'thread_id' => 'thread-test', 'turn_id' => 'turn-test', 'pending_request' => ['id' => 41, 'method' => 'item/tool/requestUserInput', 'params' => ['questions' => [['id' => 'q1', 'question' => 'Which local role?', 'options' => []]]]]], $headers)->assertOk();
        $panel = Livewire::test(AgentPanel::class, ['reportId' => $report->id])->set('answers.0', 'Local owner')->call('answerRequest', true, '41')->assertHasNoErrors();
        $this->postJson('/local-agent/runs/'.$run->id.'/control', [], $headers)->assertJsonPath('response.result.answers.q1.answers.0', 'Local owner');
        $this->postJson('/local-agent/runs/'.$run->id.'/acknowledge', ['request_id' => 40], $headers)->assertConflict();
        $this->postJson('/local-agent/runs/'.$run->id.'/acknowledge', ['request_id' => 41], $headers)->assertOk();
        $callback = $this->postJson('/local-agent/investigations/'.$report->id.'/findings', ['run_id' => $run->id, 'text' => 'Detailed callback findings', 'suggested_reply' => 'Review these findings.'], $headers)->assertOk()->assertJsonPath('published', false)->json();
        $this->postJson('/local-agent/runs/'.$run->id.'/event', ['state' => 'completed', 'result' => 'Saved model findings'], $headers)->assertOk();
        $panel->call('saveFindings')->call('saveFindings');
        $this->assertSame(1, QaReport::where('report->agent_run_id', $run->id)->count());
        $this->assertSame($callback['id'], QaReport::where('report->agent_run_id', $run->id)->value('id'));
        $repeat = app(Handoffs::class)->queue('investigation', 'Repeat the runtime verification.', reportId: $report->id);
        $repeat->update(['state' => 'completed', 'result' => $run->fresh()->result]);
        $repeatedFindings = app(Handoffs::class)->saveFindings($report, $repeat->result, run: $repeat);
        $this->assertNotSame(QaReport::where('report->agent_run_id', $run->id)->value('id'), $repeatedFindings->id);
        $this->assertSame($repeat->model, $repeatedFindings->report['model']);
        $this->postJson('/local-agent/runs/'.$run->id.'/event', ['state' => 'running'], $headers)->assertConflict();
        $cancel = app(Handoffs::class)->queue('investigation', 'Cancellation test', reportId: $report->id);
        $this->postJson('/local-agent/next', [], $headers)->assertOk();
        Livewire::test(AgentPanel::class, ['reportId' => $report->id])->call('cancelRun');
        $this->postJson('/local-agent/runs/'.$cancel->id.'/event', ['state' => 'running'], $headers)->assertConflict()->assertJsonPath('cancel', true);
        $this->postJson('/local-agent/runs/'.$cancel->id.'/event', ['state' => 'cancelled'], $headers)->assertOk();
        $this->assertSame('cancelled', $cancel->fresh()->state);
        $queuedStop = app(Handoffs::class)->queue('investigation', 'Never start this cancelled fixture.', reportId: $report->id);
        Livewire::test(AgentPanel::class, ['reportId' => $report->id])->call('cancelRun')->assertSee('Queued run cancelled. It never started.');
        $this->assertSame('cancelled', $queuedStop->fresh()->state);
        $this->postJson('/local-agent/next', [], $headers)->assertJsonPath('run', null);
        Workspace::put('agent_status', ['mode' => 'service', 'heartbeat' => now()->subMinutes(5)->toIso8601String()]);
        $cancel->update(['state' => 'running']);
        $panel = Livewire::test(AgentPanel::class, ['reportId' => $report->id])->set('selectedRun', $cancel->id)->call('reconcileStoppedRun');
        $this->assertSame('interrupted', $cancel->fresh()->state);
        $panel->call('resumeRun')->assertSee('companion');
        Workspace::put('agent_status', ['mode' => 'service', 'authenticated' => true, 'skills' => ['qa-ticket'], 'heartbeat' => now()->toIso8601String()]);
        $panel->call('resumeRun')->assertHasNoErrors();
        $retry = AgentRun::findOrFail($panel->get('runId'));
        $this->assertSame($cancel->prompt, $retry->prompt);
        $this->assertNull($retry->thread_id);
        $retry->update(['state' => 'cancelled']);
        $cancel->update(['thread_id' => 'saved-thread-checkpoint']);
        $panel->set('selectedRun', $cancel->id)->call('resumeRun')->assertHasNoErrors();
        $continuation = AgentRun::findOrFail($panel->get('runId'));
        $this->assertSame('saved-thread-checkpoint', $continuation->thread_id);
        $this->assertStringStartsWith('Continue the saved task', $continuation->prompt);
        AgentRun::where('state', 'queued')->update(['state' => 'cancelled']);
        $originalSummary = $daily->get('summary');
        $daily->call('improveSummary', 'codex')->assertDispatched('open-codex');
        $daily->call('improveSummary', 'dashboard')->assertHasNoErrors()->assertSet('summary', $originalSummary);
        $summaryRun = AgentRun::where('purpose', 'daily_summary')->firstOrFail();
        $this->assertSame('codex-test', $summaryRun->model);
        $summaryRun->update(['state' => 'completed', 'result' => 'Factual wording to review.']);
        $daily->call('useAgentSummary', $summaryRun->id)->assertSet('summary', 'Factual wording to review.')->call('saveDay');
        Http::assertNothingSent();
        Http::fake(['api.openai.com/v1/responses' => Http::sequence()->push(['error' => 'synthetic failure'], 503)->push(['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => 'Reviewed factual wording.']]]]])]);
        $daily->set('aiProvider', 'openai')->set('aiModel', 'test-compatible')->call('improveSummary', 'openai')->assertSet('summary', 'Factual wording to review.')->assertSee('AI_SUMMARY_HTTP_503')->call('improveSummary', 'openai')->assertSet('summary', 'Reviewed factual wording.');
        $daily->call('improveSummary', 'openai')->assertSee('Reused the saved AI wording')->assertSet('summary', 'Reviewed factual wording.');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['model'] === 'test-compatible' && $request['store'] === false && $request['max_output_tokens'] === 2500);
        $daily->call('deleteEntry', $entry->id);
        $this->assertDatabaseMissing('daily_entries', ['id' => $entry->id]);
        foreach (['reminders' => ['reminder', 'reminder-view'], 'actions' => ['queue', 'view', 'preset', 'tag-view', 'ai-action'], 'qa' => ['investigation', 'queue', 'investigation-start', 'batch'], 'reviews' => ['proposal', 'new'], 'settings' => ['settings-action']] as $section => $kinds) {
            Livewire::test(Desk::class, ['section' => $section])->assertViewHas('shortcutCatalog', fn ($catalog) => array_diff(array_column($catalog, 'kind'), $kinds) === []);
        }
        Livewire::test(Desk::class, ['section' => 'reminders'])->call('runShortcut', 'reminder-view:sent_today')->assertSet('reminderFilter', 'sent_today')->assertSet('showShortcuts', false);
        Livewire::test(Desk::class, ['section' => 'actions'])->call('runShortcut', 'queue:review')->assertSet('section', 'actions')->assertSet('queue', 'review')->assertSet('aiTab', 'analyze');
        Livewire::test(Desk::class)->call('openTicket', $ticket->id)->assertViewHas('shortcutCatalog', fn ($catalog) => isset($catalog['current:qa']) && ! isset($catalog['queue:review']))
            ->set('notes', 'Preserve unsubmitted notes')->call('runShortcut', 'current:qa')->assertDispatched('desk-workspace-open', url: route('workspace.ticket', ['reference' => $ticket->identifier, 'tab' => 'qa']))->assertSet('notes', 'Preserve unsubmitted notes');
        $bulk = Livewire::test(Desk::class, ['section' => 'actions'])->call('showActionTickets')->set('includeReminded', true)->set('search', 'REQ-2')->set('aiTicketIds', [$tickets[1]->id, $tickets[2]->id])->call('openBulkInvestigations')->assertHasErrors('aiTicketIds')
            ->set('search', '')->set('aiTicketIds', [$tickets[1]->id, $tickets[2]->id])->call('openBulkInvestigations')->assertHasNoErrors()->assertSet('showBulkInvestigations', true)
            ->set('bulkInvestigationQuestion', 'Verify the exact local requirements without publication.')->call('saveBulkInvestigations')->assertHasNoErrors();
        $outcomes = $bulk->get('bulkInvestigationResults');
        $this->assertCount(2, $outcomes);
        $reportIds = array_column($outcomes, 'report');
        $notesBefore = QaReport::whereIn('id', $reportIds)->pluck('report', 'id')->all();
        QaReport::create(['ticket_id' => $tickets[1]->id, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => ['title' => 'Immutable unstructured findings', 'question' => 'Do not resume as working notes', 'callback_hash' => 'synthetic-immutable', 'parent_investigation_id' => $reportIds[0]]]);
        $runCount = AgentRun::whereIn('qa_report_id', $reportIds)->count();
        Livewire::test(Desk::class, ['section' => 'actions'])->set('includeReminded', true)->call('recoverDraft', ['kind' => 'bulk-investigations', 'tickets' => [$tickets[1]->id, $tickets[2]->id], 'question' => 'Recovered batch question', 'model' => 'codex-test'])
            ->assertSet('showBulkInvestigations', true)->assertSet('bulkInvestigationQuestion', 'Recovered batch question')->assertSet('bulkInvestigationModel', 'codex-test');

        $frozenTime = now();
        $this->travelBack();
        $batchLock = Cache::lock('bulk-investigations:'.$owner->id, 10);
        try {
            $this->assertTrue($batchLock->get());
            $bulk->call('saveBulkInvestigations')->assertSee('INVESTIGATION_BATCH_BUSY');
        } finally {
            $batchLock->release();
            $this->travelTo($frozenTime);
        }
        $bulk->call('saveBulkInvestigations')->assertHasNoErrors();
        $this->assertSame($reportIds, array_column($bulk->get('bulkInvestigationResults'), 'report'));
        $this->assertSame($runCount, AgentRun::whereIn('qa_report_id', $reportIds)->count());
        Workspace::put('agent_status', ['mode' => 'service', 'authenticated' => true, 'heartbeat' => now()->toIso8601String(), 'skills' => ['qa-ticket']]);
        Workspace::put('codex_models', [['id' => 'codex-test', 'name' => 'Codex test']]);
        Workspace::put('codex_workspace_path', '/tmp/synthetic-bulk-workspace');
        $bulk->set('bulkInvestigationModel', 'codex-test')->call('saveBulkInvestigations', true)->assertHasNoErrors();
        $this->assertSame($runCount + 2, AgentRun::whereIn('qa_report_id', $reportIds)->count());
        $bulk->call('saveBulkInvestigations', true)->assertHasNoErrors();
        $this->assertSame($runCount + 2, AgentRun::whereIn('qa_report_id', $reportIds)->count());
        $this->assertSame($notesBefore, QaReport::whereIn('id', $reportIds)->pluck('report', 'id')->all());
        AgentRun::whereIn('qa_report_id', $reportIds)->update(['state' => 'cancelled']);
        Workspace::put('agent_status', []);
        $bulk->call('saveBulkInvestigations', true)->assertHasNoErrors()->assertSee('Saved; run not started')->assertSee('AGENT_UNAVAILABLE');
        $this->assertSame($runCount + 2, AgentRun::whereIn('qa_report_id', $reportIds)->count());
        $bulk->call('openInvestigation', $reportIds[0])->assertSet('showBulkInvestigations', false)->assertSet('investigationId', $reportIds[0]);
        $tickets[1]->update(['status' => 'On Hold']);
        $tickets[2]->update(['status' => 'Examination']);
        $newBatch = Livewire::test(Desk::class, ['section' => 'qa'])->call('beginInvestigations')->assertSet('investigationView', 'start')->assertSet('bulkInvestigationStart', 'new')
            ->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 2)->call('selectAiTickets', 5)->call('openBulkInvestigations')->call('saveBulkInvestigations')->assertHasNoErrors();
        $newIds = array_column($newBatch->get('bulkInvestigationResults'), 'report');
        $this->assertCount(2, $newIds);
        $this->assertSame([], array_intersect($reportIds, $newIds));
        $newBatch->call('saveBulkInvestigations')->assertHasNoErrors();
        $this->assertSame($newIds, array_column($newBatch->get('bulkInvestigationResults'), 'report'));
        $batchId = $newBatch->get('bulkInvestigationBatchId');
        Livewire::test(Desk::class, ['section' => 'qa'])->call('beginInvestigations')->call('recoverDraft', ['kind' => 'bulk-investigations', 'tickets' => $tickets->only([1, 2])->pluck('id')->all(), 'batch' => $batchId, 'purpose' => 'reassess', 'start' => 'new', 'question' => $newBatch->get('bulkInvestigationQuestion')])
            ->assertSet('bulkInvestigationBatchId', $batchId)->assertSet('bulkInvestigationPurpose', 'reassess')->call('saveBulkInvestigations')->assertHasNoErrors()->assertSet('bulkInvestigationResults', fn ($rows) => array_column($rows, 'report') === $newIds);
        $this->assertSame($notesBefore, QaReport::whereIn('id', $reportIds)->pluck('report', 'id')->all());
        $newBatch->call('openInvestigation', $newIds[0])->set('investigationTitle', 'Reassessment notes')->set('pastedReport', 'Evidence still needed')->call('savePastedReport')->assertHasNoErrors();
        $this->assertSame('reassess', QaReport::findOrFail($newIds[0])->report['purpose']);
        $this->assertNotEmpty(QaReport::findOrFail($newIds[0])->report['batch_id']);
        Livewire::withQueryParams(['investigationView' => 'start', 'filters' => ['status' => ['include' => ['On Hold', 'Examination']]]])->test(Desk::class, ['section' => 'qa'])
            ->assertSet('bulkInvestigationStart', 'new')->assertSet('bulkInvestigationPurpose', 'reassess')->assertSet('bulkInvestigationQuestion', fn ($question) => str_starts_with($question, 'Check if this ticket still needs work'));
        Livewire::withQueryParams([]);
        Http::assertSentCount(2);
        $this->withSession(['locale' => 'de']);
        app()->setLocale('de');
        Livewire::test(DailyJournal::class)->call('newEntry')->set('title', '')->call('saveEntry')->assertHasErrors('title')->assertSee('Aktivitätstitel ist erforderlich.');
        $this->withSession(['locale' => 'en']);
        app()->setLocale('en');

        $profileRows = [];
        $profileRules = [];
        $profileProposals = [];
        $profileInvestigations = [];
        $profileCount = 5000;
        $prototype = $ticket->getAttributes();
        $profilePayload = $ticket->payload;
        foreach (range(1, $profileCount) as $number) {
            $id = 5000 + $number;
            $payload = array_merge($profilePayload, ['id' => '2-profile-'.$number, 'idReadable' => 'REQ-PROFILE-'.$number, 'summary' => 'Profile request '.$number]);
            $profileRows[] = array_merge($prototype, ['id' => $id, 'remote_id' => $payload['id'], 'identifier' => $payload['idReadable'], 'summary' => $payload['summary'], 'payload' => json_encode($payload), 'resolved' => false, 'source_updated_at' => now(), 'synced_at' => now(), 'version' => YouTrack::version($payload)]);
            $profileRules[] = ['ticket_id' => $id, 'request_id' => 'manual:profile-'.$number, 'evidence' => 'Profile source', 'requested_at' => now()->subDays(2), 'due_at' => now()->addDay(), 'sent_at' => now()->subDay(), 'channels' => json_encode(['manual_email']), 'status' => 'waiting', 'recipient_id' => 'profile-reporter', 'recipient_email' => 'profile@example.test', 'template' => 'Profile message', 'created_at' => now(), 'updated_at' => now()];
            $profileProposals[] = ['ticket_id' => $id, 'kind' => 'update', 'state' => 'draft', 'baseline' => json_encode($payload), 'data' => json_encode(['origin' => 'manual-action', 'field' => 'Status', 'previous' => 'Pending', 'suggested' => 'Confirmed', 'reason' => 'Synthetic volume proposal', 'confidence' => 'manual']), 'created_at' => now(), 'updated_at' => now()];
            $profileInvestigations[] = ['ticket_id' => $id, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => json_encode(['title' => 'Saved volume investigation', 'question' => 'Check existing local evidence', 'text' => 'Synthetic saved finding']), 'created_at' => now(), 'updated_at' => now()];
            if ($number % 100 === 0 || $number === $profileCount) {
                DB::table('tickets')->insert($profileRows);
                DB::table('reminder_rules')->insert($profileRules);
                DB::table('proposals')->insert($profileProposals);
                DB::table('qa_reports')->insert($profileInvestigations);
                $profileRows = $profileRules = $profileProposals = $profileInvestigations = [];
            }
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $startMemory = memory_get_usage(true);
        memory_reset_peak_usage();
        $start = hrtime(true);
        $listing = Livewire::test(Desk::class, ['section' => 'tickets']);
        $queries = DB::getQueryLog();
        $profile = ['tickets' => Ticket::count(), 'reminders' => DB::table('reminder_rules')->count(), 'ticket_render_ms' => round((hrtime(true) - $start) / 1e6, 2), 'query_count' => count($queries), 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2), 'incremental_peak_mb' => round((memory_get_peak_usage(true) - $startMemory) / 1048576, 2)];
        $countQuery = collect($queries)->first(fn ($query) => str_contains($query['query'], 'select count(*)') && str_contains($query['query'], 'reminder_rules'));
        $profile['reminder_lookup_plan'] = array_column(DB::select('EXPLAIN QUERY PLAN '.$countQuery['query'], $countQuery['bindings']), 'detail');
        DB::disableQueryLog();
        DB::flushQueryLog();
        $dailyProfile = Livewire::test(DailyJournal::class, ['day' => '2026-11-09']);
        $profile['closed_entry_ticket_choices'] = $dailyProfile->viewData('entryTickets')->count();
        $listing->call('openEmailReminder', $ticket->id);
        $profile['known_reminder_ticket_choices'] = $listing->viewData('reminderTickets')->count();
        $profile['screens'] = [];
        foreach (['dashboard', 'actions', 'reminders', 'qa', 'my-day', 'activity-editor'] as $section) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $startMemory = memory_get_usage(true);
            memory_reset_peak_usage();
            $start = hrtime(true);
            $screen = in_array($section, ['my-day', 'activity-editor'], true) ? Livewire::test(DailyJournal::class, ['day' => '2026-11-09']) : Livewire::test(Desk::class, ['section' => $section]);
            if ($section === 'activity-editor') {
                $screen->call('newEntry');
            }
            $profile['screens'][$section] = ['render_ms' => round((hrtime(true) - $start) / 1e6, 2), 'queries' => count(DB::getQueryLog()), 'incremental_peak_mb' => round((memory_get_peak_usage(true) - $startMemory) / 1048576, 2)];
            DB::disableQueryLog();
            DB::flushQueryLog();
            $this->assertLessThanOrEqual(100, $profile['screens'][$section]['queries'], $section.' query budget');
            $this->assertLessThanOrEqual(32, $profile['screens'][$section]['incremental_peak_mb'], $section.' memory budget');
            match ($section) {
                'dashboard' => $screen->assertViewHas('queueTickets', fn ($rows) => $rows->count() <= 8),
                'actions' => $screen->assertViewHas('aiActions', fn ($rows) => $rows->count() === 20 && $rows->total() >= $profileCount),
                'reminders' => $screen->assertViewHas('manualRules', fn ($rows) => $rows->count() === 20 && $rows->total() >= $profileCount),
                'qa' => $screen->assertViewHas('qaReports', fn ($rows) => $rows->count() === 20 && $rows->total() >= $profileCount),
                'my-day' => $screen->assertViewHas('entryTickets', fn ($rows) => $rows->isEmpty()),
                'activity-editor' => $screen->assertViewHas('entryTickets', fn ($rows) => $rows->count() === $profile['tickets']),
            };
        }
        $directory = storage_path('framework/testing/audit-remaining-local');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        file_put_contents($directory.'/performance.json', json_encode($profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        $listing->assertViewHas('queueTickets', fn ($rows) => $rows->count() <= 20 && $rows->total() >= $profileCount);
        $dailyProfile->assertViewHas('entryTickets', fn ($rows) => $rows->isEmpty())->call('newEntry')->assertViewHas('entryTickets', fn ($rows) => $rows->count() === $profile['tickets']);
        $listing->assertViewHas('reminderTickets', fn ($rows) => $rows->isEmpty());
        $this->assertLessThanOrEqual(100, $profile['query_count']);
        $this->assertLessThanOrEqual(32, $profile['incremental_peak_mb']);
        $this->assertStringContainsString('SEARCH r USING INDEX', implode(' ', $profile['reminder_lookup_plan']));
        $this->assertStringContainsString('SEARCH d USING INDEX', implode(' ', $profile['reminder_lookup_plan']));

        $expectedQaProblems = QaReport::whereIn('verdict', ['Blocked', 'Fail', 'Local Blocked', 'Local Fail'])->count() + 3;
        QaReport::insert(array_map(fn ($verdict) => ['ticket_id' => $ticket->id, 'mode' => 'analysis', 'verdict' => $verdict, 'report' => json_encode(['title' => 'Synthetic report count', 'text' => 'Local test evidence.']), 'created_at' => now(), 'updated_at' => now()], ['Local Fail', 'Local Blocked', 'Fail', 'Local Pass']));
        $reported = Livewire::test(Desk::class, ['section' => 'reports']);
        $this->assertStringContainsString('<p>'.__('QA blockers and failures').'</p><div class="stat-value">'.$expectedQaProblems.'</div>', $reported->html());

        DB::table('tickets')->whereBetween('id', [5001, 5000 + $profileCount])->delete();
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(10, 0));
        $matrixRows = [];
        $matrixRules = [];
        $matrixReporters = [['id' => 'matrix-ra', 'fullName' => '', 'login' => 'reporter.a'], ['id' => 'matrix-rb', 'fullName' => 'Reporter B']];
        $matrixDevs = [['id' => 'matrix-da', 'fullName' => '', 'email' => 'developer.a@example.test'], ['id' => 'matrix-db', 'fullName' => 'Developer B']];
        $matrixTags = array_map(fn ($name, $key) => ['id' => 'matrix-'.$key, 'name' => $name], Ticket::REVIEW_LABELS, array_keys(Ticket::REVIEW_LABELS));
        foreach (range(0, 5) as $offset) {
            $id = 8001 + $offset;
            $reporter = [$matrixReporters[0], $matrixReporters[1], array_merge($matrixReporters[0], ['fullName' => 'Old reporter label']), $matrixReporters[1], ['id' => 'matrix-re'], null][$offset];
            $assignee = [$matrixDevs[0], null, $matrixDevs[1], $matrixDevs[0], $matrixDevs[1], null][$offset];
            $created = [now()->subDays(6)->timezone('Africa/Kigali')->startOfDay()->utc(), now()->subDays(5), now()->subDays(7)->timezone('Africa/Kigali')->endOfDay()->utc(), now()->subDays(40), now()->subDays(3), now()->subDays(3)][$offset];
            $updated = [now()->timezone('Africa/Kigali')->startOfDay()->utc(), now()->timezone('Africa/Kigali')->endOfDay()->utc(), now()->subDay()->timezone('Africa/Kigali')->endOfDay()->utc(), now()->subDays(2), now()->subDays(3), now()][$offset];
            $author = [$matrixReporters[0], $matrixDevs[0], $matrixDevs[1], null, null, $matrixDevs[0]][$offset];
            $comments = $author ? [['id' => 'matrix-last-'.$offset, 'created' => now()->subDays([3, 2, 4, 0, 0, 1][$offset])->getTimestampMs(), 'text' => 'Visible matrix message', 'author' => $author]] : [];
            if ($offset === 1) {
                $comments[] = ['id' => 'matrix-old', 'created' => now()->subDays(10)->getTimestampMs(), 'text' => 'Previous name', 'author' => array_merge($matrixReporters[0], ['fullName' => 'Old reporter label'])];
            }
            if (in_array($offset, [0, 4], true)) {
                $comments[] = ['id' => 'matrix-deleted', 'created' => now()->getTimestampMs(), 'text' => 'Deleted text', 'deleted' => true, 'author' => ['id' => 'deleted-author', 'fullName' => 'Deleted author']];
            }
            $customFields = [
                ['name' => 'Request type', 'value' => [['name' => 'Issue request'], ['name' => 'Feature request'], [['name' => 'Issue request']], ['name' => 'Support request'], ['name' => 'Feature request'], null][$offset]],
                ['name' => 'Area(s)', 'value' => [[['name' => 'TP']], [['name' => 'TP'], ['name' => 'CSP']], null, [['name' => 'WTM']], ['name' => 'TP'], []][$offset]],
                ['name' => 'Environment', 'value' => [['name' => 'Prod'], ['name' => 'Staging'], [['name' => 'Prod']], ['name' => 'Staging'], null, null][$offset]],
            ];
            $tags = [[$matrixTags[0]], [$matrixTags[1]], [$matrixTags[2]], [], [$matrixTags[0], $matrixTags[1]], []][$offset];
            $payload = ['id' => 'matrix-'.$id, 'idReadable' => 'REQ-MATRIX-'.$id, 'summary' => 'filter-audit-'.$id, 'created' => $created->getTimestampMs(), 'updated' => $updated->getTimestampMs(), 'customFields' => $customFields];
            $matrixRows[] = ['id' => $id, 'remote_id' => $payload['id'], 'identifier' => $payload['idReadable'], 'summary' => $payload['summary'], 'description' => 'Matrix source', 'status' => ['Waiting for review', 'Pending', 'Examination', 'Done', 'On Hold', 'Pending'][$offset], 'priority' => ['Major', 'Normal', 'Minor', 'Normal', 'Normal', null][$offset], 'next_actor' => ['Developer', 'Product manager', 'Reporter', 'Nobody', 'Unclear', 'Unclear'][$offset], 'resolved' => $offset === 3, 'reporter' => json_encode($reporter), 'assignee' => json_encode($assignee), 'tags' => json_encode($tags), 'comments' => json_encode($comments), 'payload' => json_encode($payload), 'version' => 'matrix-version', 'reviewed_version' => in_array($offset, [0, 2], true) ? 'matrix-version' : null, 'source_created_at' => $created, 'source_updated_at' => $updated, 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now()];
            $matrixRules[] = ['id' => 9001 + $offset, 'ticket_id' => $id, 'request_id' => 'manual:matrix-'.$id, 'evidence' => 'Synthetic matrix', 'requested_at' => now()->subDays(10), 'due_at' => $offset === 0 ? now()->subHour() : now()->addDays(3), 'sent_at' => $offset === 5 ? null : now()->subDays([4, 2, 3, 5, 1, 0][$offset]), 'channels' => json_encode(['manual_email']), 'status' => ['waiting', 'review', 'completed', 'stopped', 'replied', 'scheduled'][$offset], 'recipient_role' => $offset % 2 ? 'assignee' : 'reporter', 'recipient_id' => 'matrix-recipient', 'recipient_name' => 'Matrix recipient '.$offset, 'recipient_email' => 'matrix'.$offset.'@example.test', 'subject' => 'REQ-MATRIX-'.$id, 'template' => 'Synthetic reminder', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('tickets')->insert($matrixRows);
        DB::table('reminder_rules')->insert($matrixRules);
        $this->app->instance('product-desk.reporter-names', ['matrix-ra' => 'Correct Reporter A']);
        $matrix = Livewire::test(Desk::class, ['section' => 'tickets'])->set('search', 'filter-audit-')->set('includeClosed', true)->set('includeReminded', true)->set('queue', 'all');
        $catalog = $matrix->viewData('filterOptions');
        foreach (['status' => 'Examination', 'priority' => 'Minor', 'type' => 'Support request', 'area' => 'WTM', 'environment' => 'Prod', 'reminder' => 'completed'] as $field => $value) {
            $this->assertContains($value, array_column($catalog[$field]['values'], 'id'), $field);
        }
        $this->assertSame('Correct Reporter A', collect($catalog['reporter']['values'])->firstWhere('id', 'matrix-ra')['name']);
        $this->assertSame('Correct Reporter A', collect($catalog['lastReplyAuthor']['values'])->firstWhere('id', 'matrix-ra')['name']);
        $this->assertSame('developer.a@example.test', collect($catalog['assignee']['values'])->firstWhere('id', 'matrix-da')['name']);
        $this->assertSame('matrix-re', collect($catalog['reporter']['values'])->firstWhere('id', 'matrix-re')['name']);
        foreach (['reporter', 'assignee', 'lastReplyAuthor'] as $field) {
            $ids = array_column($catalog[$field]['values'], 'id');
            $this->assertCount(count(array_unique($ids)), $ids, $field);
            $this->assertNotContains('deleted-author', $ids);
        }
        $matrix->set('typeFilter', 'Issue request');
        $this->assertSame([8001, 8003], $matrix->viewData('queueTickets')->pluck('id')->sort()->values()->all(), 'Bookmarked type filters match scalar and array values.');
        $matrix->set('typeFilter', '')->set('areaFilter', 'TP');
        $this->assertSame([8001, 8002, 8005], $matrix->viewData('queueTickets')->pluck('id')->sort()->values()->all(), 'Bookmarked area filters match scalar and array values.');
        $matrix->set('filters', ['area' => ['exclude' => ['TP']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 0)
            ->set('areaFilter', '')->set('filters', []);
        foreach (['attention' => [1, 2, 6, 3, 4, 5], 'updated' => [2, 6, 1, 3, 4, 5], 'oldest' => [4, 3, 1, 2, 6, 5], 'title' => [1, 2, 3, 4, 5, 6]] as $order => $ids) {
            $matrix->set('sort', $order);
            $this->assertSame(array_map(fn ($offset) => 8000 + $offset, $ids), $matrix->viewData('queueTickets')->pluck('id')->all(), $order);
        }
        $cases = [
            ['status', ['include' => ['Waiting for review', 'Examination']], [1, 3]], ['status', ['exclude' => ['Pending']], [1, 3, 4, 5]],
            ['priority', ['include' => ['Major', 'Minor']], [1, 3]], ['priority', ['exclude' => ['Normal']], [1, 3, 6]],
            ['type', ['include' => ['Issue request']], [1, 3]], ['type', ['exclude' => ['Feature request']], [1, 3, 4, 6]],
            ['area', ['include' => ['TP']], [1, 2, 5]], ['area', ['exclude' => ['TP']], [3, 4, 6]],
            ['environment', ['include' => ['Prod']], [1, 3]], ['environment', ['exclude' => ['Prod']], [2, 4, 5, 6]],
            ['actor', ['include' => ['Developer']], []], ['actor', ['exclude' => ['Unclear']], [1, 2, 3, 4]],
            ['resolved', ['include' => ['resolved']], [4]], ['resolved', ['exclude' => ['resolved']], [1, 2, 3, 5, 6]],
            ['activity', ['include' => ['reviewed']], [1, 3]], ['activity', ['include' => ['unreviewed']], [2, 4, 5, 6]],
            ['reviewLabel', ['include' => ['blue']], [1]], ['reviewLabel', ['include' => ['green']], [2]], ['reviewLabel', ['include' => ['both']], [5]], ['reviewLabel', ['include' => ['peer']], [3]], ['reviewLabel', ['include' => ['missing']], [3, 4, 6]],
            ['assignee', ['include' => ['matrix-da']], [1, 4]], ['assignee', ['include' => ['unassigned']], [2, 6]], ['assignee', ['exclude' => ['unassigned']], [1, 3, 4, 5]],
            ['reporter', ['include' => ['matrix-ra']], [1, 3]], ['reporter', ['exclude' => ['matrix-ra']], [2, 4, 5, 6]],
            ['lastReplyAuthor', ['include' => ['matrix-da']], [2, 6]], ['lastReplyAuthor', ['exclude' => ['matrix-da']], [1, 3, 4, 5]],
            ['lastReplyRole', ['include' => ['reporter']], [1]], ['lastReplyRole', ['include' => ['assignee']], [3]], ['lastReplyRole', ['include' => ['other']], [2, 6]], ['lastReplyRole', ['include' => ['none']], [4, 5]],
            ['tag', ['include' => ['matrix-blue', 'matrix-peer']], [1, 3, 5]], ['tag', ['exclude' => ['matrix-blue']], [2, 3, 4, 6]],
            ['reminder', ['include' => ['completed']], [3]], ['reminder', ['exclude' => ['completed']], [1, 2, 4, 5, 6]],
            ['reminderActivity', ['include' => ['waiting']], [5]], ['reminderActivity', ['include' => ['new']], [1, 2, 3, 4]], ['reminderActivity', ['include' => ['never']], [6]],
            ['reminderAge', ['after' => '3'], [1, 3, 4, 6]], ['reminderAge', ['before' => '3'], [2, 3, 5]],
            ['replyAge', ['after' => '3'], [1, 3, 4, 5]], ['replyAge', ['before' => '3'], [1, 2, 5, 6]],
            ['created', ['after' => '2026-11-05'], [1, 2, 5, 6]], ['created', ['before' => '2026-11-04'], [3, 4]],
            ['updated', ['after' => '2026-11-11'], [1, 2, 6]], ['updated', ['before' => '2026-11-10'], [3, 4, 5]],
        ];
        foreach ($cases as [$field, $condition, $expected]) {
            $matrix->set('filters', [$field => $condition]);
            $this->assertSame(array_map(fn ($offset) => 8000 + $offset, $expected), $matrix->viewData('queueTickets')->getCollection()->pluck('id')->sort()->values()->all(), $field.' '.json_encode($condition));
        }
        DB::table('deliveries')->insert(['reminder_rule_id' => 9001, 'cycle' => 1, 'channel' => 'email', 'status' => 'accepted', 'delivered_at' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now()]);
        $matrix->set('filters', ['reminderAge' => ['before' => '3']]);
        $this->assertSame([8001, 8002, 8003, 8005], $matrix->viewData('queueTickets')->pluck('id')->sort()->values()->all());
        $matrix->set('filters', ['status' => ['include' => ['Waiting for review', 'Examination']], 'priority' => ['include' => ['Major']], 'tag' => ['exclude' => ['matrix-peer']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1 && $rows->first()->id === 8001);
        $matrix->set('filterField', 'status')->set('filterValues', ['Pending'])->set('filterBoundary', '10')->set('filterOperator', 'exclude')->set('filterField', 'reporter')->assertSet('filterValues', [])->assertSet('filterBoundary', '')->assertSet('filterOperator', 'include');
        $matrix->set('filterValues', ['Pending'])->call('addFilter')->assertHasErrors('filterValues.0');
        $matrix->set('filterValues', ['matrix-ra'])->call('addFilter')->assertHasNoErrors()->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1);
        $matrix->set('filterField', 'replyAge')->assertSet('filterOperator', 'after')->set('filterBoundary', '-1')->call('addFilter')->assertHasErrors('filterBoundary');
        $matrix->set('filterBoundary', '3')->call('addFilter')->assertHasNoErrors()->call('removeFilter', 'replyAge')->assertSet('filterBoundary', '');
        foreach (['dashboard', 'actions', 'qa'] as $section) {
            $shared = Livewire::withQueryParams(['queue' => 'all', 'includeReminded' => true, 'filters' => ['reporter' => ['include' => ['matrix-ra']]]])->test(Desk::class, ['section' => $section]);
            if ($section === 'actions') {
                $shared->set('aiTab', 'analyze');
            } elseif ($section === 'qa') {
                $shared->set('investigationView', 'start');
            }
            $shared->set('search', 'filter-audit-')->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 2);
        }
        Livewire::withQueryParams([]);
        $matrix->set('aiTicketIds', [8001])->set('aiActionIds', [1])->set('showAiBulk', true)->set('aiBulkConfirmed', true)->set('paginators.page', 2)->set('paginators.actionsPage', 2)->set('followupDays', 5)
            ->assertSet('aiTicketIds', [])->assertSet('aiActionIds', [])->assertSet('showAiBulk', false)->assertSet('aiBulkConfirmed', false)->assertSet('paginators.page', 1)->assertSet('paginators.actionsPage', 1);
        $matrix->set('aiTicketIds', [8001])->set('followupDays', 0)->assertHasErrors('followupDays')->assertSet('aiTicketIds', [])->set('followupDays', 5)->assertHasNoErrors();
        $matrixState = $matrix->instance();
        $matrixState->reviewLabelPreview = [['identifier' => 'REQ-MATRIX-8001']];
        $matrixState->removeFilter('status');
        $this->assertSame([], $matrixState->reviewLabelPreview);
        $actionRows = [];
        $states = ['draft', 'applied', 'conflict', 'failed', 'uncertain', 'applying', 'dismissed'];
        foreach ($states as $offset => $state) {
            $actionRows[] = ['id' => 9501 + $offset, 'ticket_id' => 8001 + ($offset % 6), 'kind' => 'fields', 'state' => $state, 'baseline' => $matrixRows[$offset % 6]['payload'], 'data' => json_encode(['origin' => $offset % 2 ? 'ai-review' : 'manual-action', 'field' => ['Status', 'Priority', 'Assignee', 'Tags'][$offset % 4], 'confidence' => ['manual', 'high', 'medium', 'low'][$offset % 4], 'previous' => 'Before', 'suggested' => 'Matrix new '.$offset, 'quote' => 'Synthetic source', 'reason' => 'Synthetic matrix reason']), 'created_at' => $offset === 0 ? now()->timezone('Africa/Kigali')->startOfDay()->utc() : now()->subDay()->timezone('Africa/Kigali')->endOfDay()->utc(), 'updated_at' => now()];
        }
        DB::table('proposals')->insert($actionRows);
        $actions = Livewire::test(Desk::class, ['section' => 'actions'])->call('resetFilters')->set('aiTab', 'suggestions')->set('search', 'filter-audit-')->set('includeClosed', true)->set('includeReminded', true)->set('aiStateFilter', '');
        foreach ($states as $offset => $state) {
            $actions->set('aiStateFilter', $state)->assertViewHas('aiActions', fn ($rows) => $rows->total() === 1 && $rows->first()->id === 9501 + $offset);
        }
        $actions->set('aiStateFilter', '');
        foreach (['Status' => [9501, 9505], 'Priority' => [9502, 9506], 'Assignee' => [9503, 9507], 'Tags' => [9504]] as $field => $ids) {
            $actions->set('aiFieldFilter', $field);
            $this->assertSame($ids, $actions->viewData('aiActions')->pluck('id')->sort()->values()->all(), $field);
        }
        $actions->set('aiFieldFilter', '');
        foreach (['manual' => [9501, 9505], 'high' => [9502, 9506], 'medium' => [9503, 9507], 'low' => [9504]] as $confidence => $ids) {
            $actions->set('aiConfidence', $confidence);
            $this->assertSame($ids, $actions->viewData('aiActions')->pluck('id')->sort()->values()->all(), $confidence);
        }
        $actions->set('aiConfidence', '')->set('aiOrigin', 'ai-review')->assertViewHas('aiActions', fn ($rows) => $rows->total() === 3)
            ->set('aiOrigin', 'manual-action')->assertViewHas('aiActions', fn ($rows) => $rows->total() === 4)
            ->set('aiOrigin', '')->set('aiSuggestedValue', 'new 0')->assertViewHas('aiActions', fn ($rows) => $rows->total() === 1 && $rows->first()->id === 9501)
            ->set('aiSuggestedValue', '')->set('aiCreatedAfter', '2026-11-11')->set('aiCreatedBefore', '2026-11-11')->assertViewHas('aiActions', fn ($rows) => $rows->total() === 1 && $rows->first()->id === 9501)
            ->set('aiActionIds', [9501])->set('paginators.actionsPage', 2)->set('aiFieldFilter', 'Priority')->assertSet('aiActionIds', [])->assertSet('paginators.actionsPage', 1)->assertViewHas('aiActions', fn ($rows) => $rows->total() === 0);
        DB::table('reminder_rules')->where('id', 9002)->update(['sent_at' => now()->subHour(), 'reason' => ReminderRule::REPLY_REASONS['reporter_comment']]);
        DB::table('reminder_rules')->insert(array_merge($matrixRules[0], ['id' => 9007, 'request_id' => 'manual:matrix-change', 'status' => 'review', 'reason' => 'Source identity changed', 'sent_at' => now()->subHour()]));
        $reminders = Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderSearch', 'REQ-MATRIX-');
        foreach (['active' => [9001, 9002, 9006, 9007], 'unsent' => [9006], 'due' => [9001], 'review' => [9002, 9007], 'replies' => [9002], 'changes' => [9007], 'sent_today' => [9002, 9007], 'history' => [9003, 9004, 9005], 'all' => range(9001, 9007)] as $view => $ids) {
            $reminders->set('reminderFilter', $view);
            $this->assertSame($ids, $reminders->viewData('manualRules')->pluck('id')->sort()->values()->all(), $view);
        }
        foreach (['reporter' => [9001, 9003, 9005, 9007], 'assignee' => [9002, 9004, 9006], 'me' => [9001, 9002, 9007]] as $audience => $ids) {
            $reminders->set('reminderAudience', $audience);
            $this->assertSame($ids, $reminders->viewData('manualRules')->pluck('id')->sort()->values()->all(), $audience);
        }
        $reminders->set('reminderAudience', '')->set('reminderSearch', 'matrix5@example.test')->assertViewHas('manualRules', fn ($rows) => $rows->total() === 1 && $rows->first()->id === 9006)
            ->set('paginators.remindersPage', 2)->set('reminderSearch', 'nonexistent-matrix')->assertSet('paginators.remindersPage', 1)->assertViewHas('manualRules', fn ($rows) => $rows->total() === 0);
        QaReport::insert([
            ['id' => 9701, 'ticket_id' => 8001, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => json_encode(['title' => 'Matrix investigation A', 'text' => 'Need local evidence', 'batch_id' => 'matrix-batch']), 'created_at' => now(), 'updated_at' => now()],
            ['id' => 9702, 'ticket_id' => 8002, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => json_encode(['title' => 'Matrix investigation B', 'text' => 'Different findings', 'batch_id' => 'other-batch']), 'created_at' => now(), 'updated_at' => now()],
        ]);
        Livewire::test(Desk::class, ['section' => 'qa'])->set('investigationSearch', 'Matrix investigation')->assertViewHas('qaReports', fn ($rows) => $rows->total() === 2)
            ->set('investigationBatch', 'matrix-batch')->assertViewHas('qaReports', fn ($rows) => $rows->total() === 1 && $rows->first()->id === 9701)
            ->set('investigationSearch', 'Different findings')->assertViewHas('qaReports', fn ($rows) => $rows->total() === 0)
            ->set('paginators.investigationsPage', 2)->set('investigationBatch', '')->assertSet('paginators.investigationsPage', 1)->assertViewHas('qaReports', fn ($rows) => $rows->total() === 1 && $rows->first()->id === 9702);

    }
}
