<?php

namespace Tests\Feature;

use App\Exceptions\ReminderBlocked;
use App\Jobs\SyncWorkspace;
use App\Livewire\Desk;
use App\Livewire\LanguageSwitcher;
use App\Models\AiReview;
use App\Models\Integration;
use App\Models\Proposal;
use App\Models\QaReport;
use App\Models\ReminderRule;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AiReviews;
use App\Services\Handoffs;
use App\Services\Proposals;
use App\Services\Reminders;
use App\Services\Workspace;
use App\Services\YouTrack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\ComponentSlot;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_workspace_pages_secrets_and_snapshot_review_are_local_and_persistent(): void
    {
        Http::preventStrayRequests();
        $this->get('/dashboard')->assertRedirect('/login');
        $this->withHeader('X-Livewire', 'true')->get('/dashboard')->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
        $this->flushHeaders();
        $owner = User::factory()->create();
        $this->actingAs($owner);
        Integration::create(['name' => 'youtrack', 'secrets' => ['token' => 'test-secret-never-render'], 'settings' => ['tags' => [], 'fields' => []]]);
        $ticket = Ticket::create([
            'remote_id' => '2-1', 'identifier' => 'REQ-1', 'summary' => 'Synthetic product request',
            'status' => 'Pending', 'priority' => 'Normal', 'payload' => ['customFields' => [['name' => 'Request type', 'value' => ['name' => 'Issue request']], ['name' => 'Area(s)', 'value' => [['name' => 'TP']]]], 'attachments' => [['id' => 'att-1', 'name' => 'evidence.png', 'mimeType' => 'image/png', 'url' => '/api/files/file-1?sign=synthetic', 'size' => 31589], ['id' => 'att-2', 'name' => 'evidence.png', 'mimeType' => 'image/png', 'url' => '/api/files/file-2?sign=synthetic', 'size' => 31589]]], 'assignee' => ['id' => 'dev-1', 'fullName' => 'Synthetic Developer'], 'version' => str_repeat('a', 64),
            'source_created_at' => now(), 'source_updated_at' => now(), 'synced_at' => now(),
            'description' => "**Strong requirement**\n\n- One item\n\n<script>alert('untrusted')</script>\n\n![Evidence](evidence.png)", 'reporter' => ['id' => '1-1', 'fullName' => 'Synthetic Reporter'],
            'tags' => [['id' => 'blue', 'name' => 'Awaiting response', 'color' => ['background' => '#3366cc']], ['id' => 'invalid-color', 'name' => 'Invalid color', 'color' => ['background' => 'url(https://example.test/tracking)']]],
        ]);
        $largeCase = AiReview::create(['provider' => 'codex', 'state' => 'ready', 'input' => ['purpose' => 'intake', 'model' => 'test', 'context' => ['investigate' => true, 'title' => 'Large saved case', 'investigation_type' => 'reproduce', 'requester' => 'Synthetic reporter', 'text' => str_repeat('Large private source. ', 10000)]], 'result' => ['summary' => 'Keep list rows lightweight', 'content' => str_repeat('Private finding. ', 10000)]]);
        $lightList = Livewire::test(Desk::class, ['section' => 'qa']);
        $lightList->assertViewHas('readyAiResults', fn ($rows) => strlen(json_encode($rows->first()->input)) < 1000)
            ->set('investigationSource', 'email')->assertViewHas('emailInvestigations', fn ($rows) => strlen(json_encode($rows->first()->input)) < 1000 && $rows->first()->result === null);
        $lightList->assertViewHas('investigationCounts', fn ($counts) => $counts['email'] === 1)
            ->set('investigationSearch', 'no email case matches')->assertViewHas('emailInvestigations', fn ($rows) => $rows->total() === 0)
            ->set('investigationSearch', 'Large saved')->assertViewHas('emailInvestigations', fn ($rows) => $rows->total() === 1)
            ->set('investigationSource', 'tickets')->assertViewHas('emailInvestigations', fn ($rows) => $rows->isEmpty());
        $largeCase->delete();
        Livewire::test(Desk::class)->assertSee('aria-label="Find a ticket"', false)->assertViewHas('statusPipeline', fn ($rows) => $rows->count() === 1 && $rows->first()->status === 'Pending' && (int) $rows->first()->total === 1)
            ->set('view', 'day')->assertViewHas('statusPipeline', fn ($rows) => $rows->isEmpty());
        Livewire::test(Desk::class, ['section' => 'reminders'])->set('shortcutSearch', 'req-1')
            ->assertViewHas('shortcutTickets', fn ($rows) => $rows->isEmpty())
            ->set('showShortcuts', true)->assertViewHas('shortcutTickets', fn ($rows) => $rows->pluck('identifier')->all() === ['REQ-1'])
            ->set('shortcutSearch', 'product request')->assertViewHas('shortcutTickets', fn ($rows) => $rows->count() === 1)
            ->set('shortcutSearch', 'x')->assertViewHas('shortcutTickets', fn ($rows) => $rows->isEmpty());
        foreach (['/dashboard', '/desk/tickets', '/desk/email', '/desk/reviews', '/desk/reminders', '/desk/qa', '/desk/reports', '/desk/activity', '/desk/settings', '/desk/actions'] as $url) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get($url)->assertOk()->assertDontSee('test-secret-never-render');
            if (in_array($url, ['/desk/email', '/desk/reviews', '/desk/reminders', '/desk/qa', '/desk/activity', '/desk/settings'], true)) {
                $this->assertEmpty(array_filter(DB::getQueryLog(), fn ($query) => str_starts_with($query['query'], 'select count(*) as aggregate from "tickets"')), 'Unrelated pages must not recalculate ticket queue counts.');
                $this->assertEmpty(array_filter(DB::getQueryLog(), fn ($query) => str_starts_with($query['query'], 'select "identifier" from "tickets" where "tickets"."id" =')), 'List navigation must reuse prefetched ticket identifiers.');
            }
            DB::disableQueryLog();
        }
        foreach (['/tickets/REQ-1', '/tickets/REQ-1/conversation', '/tickets/REQ-1/manage', '/tickets/REQ-1/qa', '/tickets/REQ-1/reminders', '/tickets/REQ-1/reminder', '/reminders/new', '/requests/new'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('test-secret-never-render');
        }
        $destination = Livewire::test(Desk::class, ['section' => 'tickets'])->set('search', 'Synthetic product')->set('queue', 'review');
        $this->assertSame($destination->instance()->workspaceUrl('ticket', $ticket->id, 'reminders'), $destination->instance()->workspaceUrl('ticket', $ticket->identifier, 'reminders'));
        $destination->call('openTicket', $ticket->id)->assertSee('data-workspace-url="'.e($destination->instance()->workspaceUrl('ticket', $ticket->identifier, 'reminders')).'"', false);
        $destination->assertDontSee('wire:click="visitWorkspace', false);
        Livewire::test(Desk::class, ['section' => 'reminders'])->assertViewHas('queueTickets', null)->assertViewHas('filterOptions', []);
        Livewire::test(Desk::class, ['section' => 'actions'])->set('aiTab', 'suggestions')->assertViewHas('queueTickets', null)->assertViewHas('counts', fn ($counts) => array_key_exists('closure', $counts))->assertViewHas('filterOptions', fn ($options) => isset($options['status']));
        $this->assertDatabaseCount('qa_reports', 0);
        $this->assertDatabaseCount('reminder_rules', 0);
        $this->get('/tickets/NO-SUCH-TICKET')->assertNotFound();
        $discussion = Livewire::test(Desk::class)->call('openTicket', $ticket->id, 'manage')->call('prepareDiscussion')->assertHasErrors(['discussionName', 'discussionQuestion'])
            ->set('discussionName', 'Business manager')->set('discussionQuestion', 'Do we still need this screen?')->call('prepareDiscussion')->assertHasNoErrors()
            ->set('discussionEmail', 'invalid-address')->call('prepareDiscussion')->assertHasErrors('discussionEmail')
            ->set('discussionEmail', 'manager@example.test')->call('prepareDiscussion')->assertHasNoErrors()->assertDispatched('desk-saved');
        $this->assertStringContainsString('Do we still need this screen?', $ticket->fresh()->impact['discussion']['brief']);
        $discussion->call('openTicket', $ticket->id, 'manage')->assertSet('discussionEmail', 'manager@example.test')->assertSet('discussionQuestion', 'Do we still need this screen?');
        $discussion->call('reassessTicket')->assertHasNoErrors()->assertDispatched('desk-workspace-open');
        $this->assertStringContainsString('Reuse an existing example', QaReport::where('ticket_id', $ticket->id)->latest('id')->first()->report['question']);
        QaReport::where('ticket_id', $ticket->id)->delete();
        $other = $ticket->replicate();
        $other->fill(['remote_id' => '2-2', 'identifier' => 'REQ-2', 'summary' => 'Foreign reporter feature', 'reporter' => ['id' => 'reporter-2', 'fullName' => 'Other Reporter'], 'assignee' => null, 'payload' => ['customFields' => [['name' => 'Request type', 'value' => ['name' => 'Feature request']], ['name' => 'Area(s)', 'value' => [['name' => 'CSP']]]]]])->save();
        $closed = $other->replicate();
        $closed->fill(['remote_id' => '2-3', 'identifier' => 'REQ-3', 'summary' => 'Resolved historical request', 'resolved' => true])->save();
        Livewire::test(Desk::class, ['section' => 'settings'])->set('showShortcuts', true)->set('shortcutSearch', 'REQ-3')->assertViewHas('shortcutTickets', fn ($rows) => $rows->first()?->resolved === true);
        Livewire::test(Desk::class)->set('filters', ['area' => ['include' => ['CSP']]])->assertViewHas('statusPipeline', fn ($rows) => $rows->sum('total') === 1);
        $other->update(['status' => 'Confirmed']);
        Livewire::test(Desk::class)->set('queue', 'review')->assertViewHas('statusPipeline', fn ($rows) => $rows->sum('total') === 2 && (int) $rows->firstWhere('status', 'Confirmed')->unassigned === 1)
            ->call('filterStatus', 'Confirmed')->assertSet('queue', 'all')->assertSet('status', 'Confirmed')
            ->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1)->assertViewHas('statusPipeline', fn ($rows) => $rows->sum('total') === 2);
        $other->update(['status' => 'Pending']);
        Livewire::test(Desk::class, ['section' => 'tickets'])->set('search', 'no such ticket wording')->assertSee('Clear filters')->assertDontSee('View connection settings')
            ->call('resetFilters')->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 2);
        $filters = Livewire::test(Desk::class, ['section' => 'tickets'])->set('assigneeFilter', 'dev-1')->set('reporterFilter', '1-1')->set('typeFilter', 'Issue request')->set('areaFilter', 'TP')->assertSee('Synthetic product request')->assertDontSee('Foreign reporter feature');
        $filters->set('areaFilter', 'CSP')->assertDontSee('Synthetic product request')->call('resetFilters')->assertSee('Foreign reporter feature')->assertDontSee('Resolved historical request')->set('includeClosed', true)->assertSee('Resolved historical request');
        $filters->set('assigneeFilter', 'unassigned')->set('reporterFilter', 'reporter-2')->set('typeFilter', 'Feature request')->set('areaFilter', 'CSP')->set('viewName', 'CSP features')->call('saveView')->assertDispatched('desk-saved', models: ['viewName'])->call('resetFilters')->call('loadView', 'CSP features')->assertSet('assigneeFilter', 'unassigned')->assertSet('reporterFilter', 'reporter-2')->assertSet('typeFilter', 'Feature request')->assertSet('areaFilter', 'CSP')->assertSet('includeClosed', true)->assertSee('Resolved historical request')->assertDontSee('Synthetic product request');
        $savedFilter = Workspace::preference('saved_views')['CSP features'];
        $this->assertSame('CSP', $savedFilter['areaFilter']);
        $this->assertTrue($savedFilter['includeClosed']);
        Livewire::test(Desk::class, ['section' => 'tickets'])->assertSee('Save filter')->call('loadView', 'CSP features')
            ->assertSet('areaFilter', 'CSP')->assertSet('reporterFilter', 'reporter-2')->assertSet('includeClosed', true)
            ->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 2);
        Workspace::put('codex_workspace_path', '/Users/test/BildauDigital');
        $link = app(Handoffs::class)->codexLink($ticket);
        parse_str(parse_url($link, PHP_URL_QUERY), $parameters);
        $this->assertSame('/Users/test/BildauDigital', $parameters['path']);
        $this->assertStringContainsString('$qa-ticket', $parameters['prompt']);
        $this->assertStringContainsString('Stop before code changes', $parameters['prompt']);
        $this->get('/desk/qa')->assertSee('wire:click="beginInvestigations"', false)->assertSee('New investigation');
        $this->get('/desk/reminders')->assertSee('New email reminder')->assertDontSee('Enable / resume');
        $stored = DB::table('integrations')->value('secrets');
        $this->assertStringNotContainsString('test-secret-never-render', $stored);
        $this->assertArrayNotHasKey('secrets', Integration::first()->toArray());
        $desk = Livewire::test(Desk::class)->call('openTicket', $ticket->id)->assertSee('<strong>Strong requirement</strong>', false)->assertDontSee('<script>alert', false)->assertSee('Investigate ticket')->assertSee('Open in YouTrack')->assertDontSee('<h3>Description</h3>', false)->assertSee('No accessible comments yet.')->assertSee('Ticket details')->assertSee('Reported by')->assertDontSee('Who owes the next step?')->assertDontSee('Save change to Drafts')->assertSee('2 files with this name')->assertSee('/attachments/att-2', false)
            ->set('ticketTab', 'conversation')->assertSee('No accessible comments yet.')->assertSee('2 files with this name')->set('ticketTab', 'overview')->assertSee('loading="lazy"', false);
        $this->assertSame(2, substr_count($desk->html(), '<img'), 'The original inline evidence remains in the description, with one grouped preview in the complete attachment strip.');
        $tagDocument = new \DOMDocument;
        @$tagDocument->loadHTML($desk->html());
        $tagDots = (new \DOMXPath($tagDocument))->query('//*[contains(concat(" ",normalize-space(@class)," ")," ticket-header-tags ")]//i');
        $this->assertSame(['background:#3366cc', 'background:#64748b'], array_map(fn ($dot) => $dot->getAttribute('style'), iterator_to_array($tagDots)));
        $standupTicket = Livewire::test(Desk::class, ['workspace' => 'ticket', 'reference' => $ticket->identifier])->set('queue', 'standup');
        $this->assertSame(route('dashboard', ['queue' => 'standup']), $standupTicket->instance()->workspaceUrl());
        $standupTicket->call('closeWorkspace', true)->assertDispatched('desk-workspace-back', fn ($name, $parameters) => $parameters['single'] && $parameters['fallback'] === route('dashboard', ['queue' => 'standup']));
        $desk->set('ticketTab', 'manage')->assertSee('Who owes the next step?')->assertSee('Add or open my ticket reminder')->assertSee('Save change to Drafts')->set('ticketTab', 'overview');
        $integration = Integration::findOrFail('youtrack');
        $integration->update(['settings' => array_merge($integration->settings, ['tags' => [['id' => 'green', 'name' => 'Processing can continue - review done'], ['id' => 'blue', 'name' => 'Awaiting response']]])]);
        $proposalCount = Proposal::count();
        $desk->call('openTicket', $ticket->id, 'manage')->set('proposedField', 'Tags')->set('proposedTagOperation', 'add')->set('proposedValue', 'green')->call('propose')->assertHasNoErrors();
        $tagDraft = Proposal::latest('id')->first();
        $this->assertSame('tag', $tagDraft?->kind);
        $this->assertSame('green', $tagDraft->data['tag_id']);
        $this->assertSame('add', $tagDraft->data['operation']);
        $this->assertSame($ticket->payload, array_diff_key($tagDraft->baseline, ['comments' => true]));
        $this->assertSame($proposalCount + 1, Proposal::count());
        $desk->call('propose')->assertSee('This change is already prepared or the ticket already has this value.');
        $this->assertSame($proposalCount + 1, Proposal::count());
        $desk->set('proposedValue', 'unknown')->call('propose')->assertHasErrors('proposedValue');
        $desk->set('proposedValue', 'blue')->call('propose')->assertSee('This change is already prepared or the ticket already has this value.');
        $desk->set('proposedTagOperation', 'remove')->assertSet('proposedValue', '')->set('proposedValue', 'blue')->call('propose')->assertHasNoErrors();
        $this->assertSame('remove', Proposal::latest('id')->first()->data['operation']);
        $this->assertSame('blue', $ticket->fresh()->tags[0]['id']);
        $desk->call('openTicket', $ticket->id)->assertSet('proposedValue', '')->assertSet('proposedTagOperation', 'add');
        $desk->call('recoverDraft', ['kind' => 'ticket', 'ticket' => $ticket->id, 'tab' => 'manage'], ['proposedField' => 'Tags', 'proposedTagOperation' => 'remove', 'proposedValue' => 'blue'])->assertSet('proposedValue', 'blue')->assertSet('proposedTagOperation', 'remove');
        Workspace::put('tag_mapping', ['blue' => 'blue', 'green' => 'green', 'confirmed' => true]);
        Livewire::test(Desk::class)->call('openTicket', $ticket->id, 'manage')->set('proposedValue', 'green')->assertDontSee('This ticket has the other review label.')->call('propose')->assertHasNoErrors();
        Workspace::put('tag_mapping', []);
        Proposal::where('ticket_id', $ticket->id)->where('kind', 'tag')->delete();
        $ticket->update(['status' => 'Confirmed', 'comments' => [['id' => 'progress-1', 'text' => 'Work is in progress.', 'created' => now()->getTimestampMs(), 'author' => ['fullName' => 'Synthetic Developer']]]]);
        $desk->call('openTicket', $ticket->id)->assertSee('Read latest reply')->assertDontSee('Investigate ticket');
        $legacyHtml = '<html xmlns:o="urn:schemas-microsoft-com:office:office"><head><style>.MsoNormal{color:white}</style><script>alert("unsafe")</script></head><body><p class="MsoNormal" style="color:white">Imported Word request</p><p>The expected height is <b>900</b>.</p><p><img src="![](evidence.png)" onerror="alert(1)"></p><iframe src="https://example.test/unsafe"></iframe></body></html>';
        $legacyView = Blade::render('<x-markdown :content="$content" :ticket="$ticket"/>', ['content' => $legacyHtml, 'ticket' => $ticket]);
        $this->assertStringContainsString('Imported Word request', $legacyView);
        $this->assertStringContainsString('900', $legacyView);
        $this->assertStringContainsString('/tickets/'.$ticket->id.'/attachments/att-1', $legacyView);
        $this->assertStringNotContainsString('onerror=', $legacyView);
        $this->assertStringNotContainsString('<script', $legacyView);
        $this->assertStringNotContainsString('<style', $legacyView);
        $this->assertStringNotContainsString('<iframe', $legacyView);
        $originalDescription = $ticket->description;
        $ticket->update(['description' => 'see comment', 'comments' => [['id' => 'first-context', 'created' => now()->subDays(5)->getTimestampMs(), 'text' => '**Actual original request** with a [source](https://example.test/request).', 'author' => ['fullName' => 'Original Reporter']], ['id' => 'later-context', 'created' => now()->subDays(2)->getTimestampMs(), 'text' => 'Later reply', 'author' => ['fullName' => 'Developer']]]]);
        $desk->call('openTicket', $ticket->id)->assertSee('The source points to its conversation.')->assertSee('<strong>Actual original request</strong>', false)
            ->set('conversationSearch', 'no matches')->call('showFirstComment')->assertSet('conversationSearch', '')->assertSet('conversationOrder', 'oldest')->assertSet('ticketTab', 'conversation');
        $this->assertSame('see comment', $ticket->fresh()->description);
        $ticket->update(['description' => $originalDescription]);
        Livewire::test(Desk::class)->call('recoverDraft', ['kind' => 'ticket', 'ticket' => $ticket->id, 'tab' => 'manage', 'recoveryId' => 'ticket:'.$ticket->id], ['notes' => 'Recovered private notes', 'nextActor' => 'Developer'])->assertSet('notes', 'Recovered private notes')->assertSet('nextActor', 'Developer')->assertSee('Draft recovered.');
        $this->assertNull($ticket->fresh()->notes, 'Recovery must not save or publish before explicit submission.');
        Livewire::test(Desk::class)->call('recoverDraft', ['kind' => 'page'], ['youtrackToken' => 'forbidden'])->assertStatus(422);
        Livewire::test(Desk::class)->call('recoverDraft', ['kind' => 'reminder', 'ticket' => $ticket->id], ['manualToName' => 'Recovered Name', 'manualVerified' => true])->assertStatus(422);
        $ticket->update(['status' => 'Pending', 'comments' => []]);
        $desk->call('openTicket', $ticket->id);
        $ticket->update(['version' => str_repeat('b', 64)]);
        $desk->call('reviewTicket');
        $this->assertSame(str_repeat('a', 64), $ticket->fresh()->reviewed_version);
        $this->assertSame('Pending', $ticket->fresh()->status);
        $this->assertSame(1, Ticket::queue('replies')->count());
        $desk->set('notes', 'Owner-only local context')->set('draft', 'Unpublished reply')
            ->set('nextActor', 'Reporter')->set('actionEvidence', 'Explicit clarification requested in source comment')
            ->call('saveLocal')->assertHasNoErrors();
        $this->assertSame('Owner-only local context', $ticket->fresh()->notes);
        $this->assertSame('Unpublished reply', $ticket->fresh()->draft);
        $desk->set('viewName', 'My waiting work')->set('queue', 'reporter')->call('saveView')->set('queue', 'all')->call('loadView', 'My waiting work')->assertSet('queue', 'reporter');
        Livewire::test(Desk::class)->call('openTicket', $ticket->id)->assertSet('notes', 'Owner-only local context');
        $this->get('/integrations/gmail/callback?state=invalid&code=untrusted')->assertRedirect(route('desk', 'settings'));
        Http::fake([
            'bildaudigital.youtrack.cloud/api/issues/2-1/attachments/att-1*' => Http::response(['id' => 'att-1', 'name' => 'evidence.png', 'url' => '/api/files/file-1?sign=synthetic', 'mimeType' => 'image/png']),
            'bildaudigital.youtrack.cloud/api/files/file-1*' => Http::response('synthetic-image-bytes', 200, ['Content-Type' => 'image/png']),
        ]);
        $this->get(route('ticket.attachment', [$ticket->id, 'att-1']))->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent('synthetic-image-bytes');
        $upload = Livewire::test(Desk::class)->set('pastedImage', UploadedFile::fake()->image('pasted.png', 20, 20))->call('storeImage')->assertHasNoErrors();
        $image = DB::table('draft_images')->first();
        $this->get(route('media.image', $image->id))->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($image->content);
        $preview = Blade::render('<x-markdown :content="$content"/>', ['content' => '![Pasted](/media/'.$image->id.')']);
        $this->assertStringContainsString('/media/'.$image->id, $preview);
        $this->assertStringContainsString('<img', $preview);
        $formatted = Blade::render('<x-markdown :content="$content"/>', ['content' => "## Evidence\n\n**Important** [Ticket](https://example.test/REQ-1)\n\nhttps://example.test/record\n\n- [ ] Reproduce\n\n> Expected behavior\n\n`record_id`\n\n[Unsafe](javascript:alert(1)) <script>alert(1)</script>"]);
        foreach (['<h2>', '<strong>Important</strong>', 'href="https://example.test/REQ-1"', 'href="https://example.test/record"', 'type="checkbox"', '<blockquote>', '<code>record_id</code>', 'noopener noreferrer'] as $markup) {
            $this->assertStringContainsString($markup, $formatted);
        }
        $this->assertStringNotContainsString('href="javascript:', $formatted);
        $this->assertStringNotContainsString('<script', $formatted);
        $upload->set('pastedImage', UploadedFile::fake()->createWithContent('unsafe.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->call('storeImage')->assertHasErrors('pastedImage');
        $this->assertDatabaseCount('draft_images', 1);
        $rows = [];
        foreach (range(1, 22) as $number) {
            $rows[] = ['remote_id' => 'pagination-'.$number, 'identifier' => 'REQ-PAGE-'.$number, 'summary' => 'Pagination ticket '.$number,
                'status' => $number <= 2 ? 'Waiting for review' : ($number === 3 ? 'IT verification' : 'Pending'),
                'payload' => '{}', 'version' => str_repeat('c', 64), 'source_created_at' => now()->subDays(50 - $number), 'source_updated_at' => now()->subDays(50 - $number), 'synced_at' => now()];
        }
        DB::table('tickets')->insert($rows);
        $pages = Livewire::test(Desk::class, ['section' => 'tickets'])->assertSet('sort', 'attention')
            ->assertViewHas('queueTickets', fn ($items) => $items->pluck('identifier')->take(3)->all() === ['REQ-PAGE-2', 'REQ-PAGE-1', 'REQ-PAGE-3'])
            ->assertSee('class="desk-pagination"', false)->assertSee('wire:click="gotoPage(2, \'page\')"', false);
        $firstPage = $pages->viewData('queueTickets')->pluck('id')->all();
        $pages->call('nextPage', 'page')->assertSet('paginators.page', 2)
            ->assertViewHas('queueTickets', fn ($items) => $items->count() === 4 && ! array_intersect($firstPage, $items->pluck('id')->all()));
        $pages->call('$refresh')->assertSet('paginators.page', 2)->call('previousPage', 'page')->assertSet('paginators.page', 1)
            ->assertViewHas('queueTickets', fn ($items) => $items->pluck('id')->all() === $firstPage);
        $pages->call('gotoPage', 2, 'page')->set('status', 'Waiting for review')->assertSet('paginators.page', 1)
            ->assertViewHas('queueTickets', fn ($items) => $items->total() === 2);
        $pages->call('resetFilters')->set('sort', 'updated')->assertViewHas('queueTickets', fn ($items) => $items->first()->status === 'Pending');
        $pages->call('resetFilters')->assertSet('sort', 'attention');
        $review = Ticket::where('identifier', 'REQ-PAGE-2')->first();
        $this->assertTrue(Ticket::queue('review')->whereKey($review->id)->exists());
        $this->assertTrue(Ticket::queue('unreviewed')->whereKey($review->id)->exists());
        $pages->call('openTicket', $review->id)->call('reviewTicket');
        $this->assertFalse(Ticket::queue('unreviewed')->whereKey($review->id)->exists());
        $this->assertTrue(Ticket::queue('review')->whereKey($review->id)->exists());
        $this->assertSame('Waiting for review', $review->fresh()->status);
        $this->travelTo(now()->startOfSecond());
        $followups = [];
        foreach (range(1, 7) as $number) {
            $comments = match ($number) {
                1 => [
                    ['id' => 'recent-deleted', 'created' => now()->getTimestampMs(), 'deleted' => true, 'text' => 'Removed'],
                    ['id' => 'request', 'created' => now()->subDays(5)->getTimestampMs(), 'updated' => now()->getTimestampMs(), 'text' => 'Please check this result.', 'author' => ['id' => 'dev-followup', 'fullName' => 'Developer Followup']],
                    ['id' => 'older', 'created' => now()->subDays(8)->getTimestampMs(), 'text' => 'Original details', 'author' => ['id' => 'reporter-followup']],
                ],
                2 => [['id' => 'boundary', 'created' => now()->subDays(3)->getTimestampMs(), 'text' => 'Review request', 'author' => ['id' => 'dev-followup']]],
                3, 7 => [['id' => 'reply', 'created' => now()->subDays($number === 3 ? 2 : 1)->getTimestampMs(), 'text' => 'Recent response', 'author' => ['id' => 'reporter-followup']]],
                default => [],
            };
            $followups[] = ['remote_id' => 'followup-'.$number, 'identifier' => 'REQ-FOLLOWUP-'.$number, 'summary' => 'Follow-up candidate '.$number,
                'payload' => '{}', 'version' => str_repeat('d', 64), 'comments' => json_encode($comments), 'resolved' => $number === 6,
                'status' => $number === 4 ? 'IT verification' : 'Waiting for review',
                'tags' => json_encode([['id' => $number === 4 ? 'different-tag' : 'waiting-tag', 'name' => 'Awaiting feedback']]),
                'reporter' => json_encode(['id' => 'reporter-followup', 'fullName' => 'Reporter Familyname', 'email' => 'reporter-followup@example.test']),
                'activities' => $number === 4 ? json_encode([['field' => ['name' => 'Status'], 'timestamp' => now()->subWeekdays(12)->getTimestampMs(), 'added' => [['name' => 'IT verification']]]]) : null,
                'source_created_at' => now()->subDays($number === 5 ? 1 : 10), 'source_updated_at' => now(), 'synced_at' => now()];
        }
        DB::table('tickets')->insert($followups);
        $followup = Livewire::test(Desk::class, ['section' => 'tickets'])->set('queue', 'followup')->assertSet('followupDays', 3)->assertSee('Prepare reminder')->assertSee('No replies yet');
        $this->assertSame(['REQ-FOLLOWUP-1', 'REQ-FOLLOWUP-2', 'REQ-FOLLOWUP-4'], Ticket::queue('followup')->where('identifier', 'like', 'REQ-FOLLOWUP-%')->orderBy('identifier')->pluck('identifier')->all());
        $followup->set('includeClosed', true)->set('tagFilter', 'waiting-tag')->assertViewHas('queueTickets', fn ($items) => $items->total() === 2)
            ->assertSee('Developer Followup')->assertSee('5 days')->set('status', 'IT verification')->assertViewHas('queueTickets', fn ($items) => $items->isEmpty());
        $followup->set('tagFilter', 'different-tag')->assertViewHas('queueTickets', fn ($items) => $items->total() === 1 && $items->first()->identifier === 'REQ-FOLLOWUP-4');
        $followup->call('resetFilters')->assertSet('queue', 'followup')->set('tagFilter', 'waiting-tag')->set('followupDays', 5)->assertViewHas('queueTickets', fn ($items) => $items->total() === 1)
            ->set('viewName', 'Five-day reporter follow-ups')->call('saveView')->call('resetFilters')->call('loadView', 'Five-day reporter follow-ups')->assertSet('followupDays', 5)->assertSet('tagFilter', 'waiting-tag')->assertSet('queue', 'followup');
        $followup->call('gotoPage', 2, 'page')->set('followupDays', 2)->assertSet('paginators.page', 1)->assertViewHas('queueTickets', fn ($items) => $items->total() === 3);
        $followup->set('followupDays', 0)->assertHasErrors('followupDays')->call('resetFilters')->assertHasNoErrors()->assertSet('followupDays', 3);
        $target = Ticket::where('identifier', 'REQ-FOLLOWUP-1')->first();
        $followup->call('openEmailReminder', $target->id)->assertSet('showEmailReminder', true)->assertSet('manualTicketId', (string) $target->id)->assertSet('manualToEmail', 'reporter-followup@example.test')->assertSee('I sent this email');
        $this->assertDatabaseCount('reminder_rules', 0);
        $this->assertDatabaseCount('deliveries', 0);
        $work = Livewire::test(Desk::class, ['section' => 'tickets'])->call('openTicket', $target->id, 'qa')->assertSet('ticketTab', 'qa')
            ->set('investigationTitle', 'Accessory workflow investigation')->set('question', 'Which invoice behavior needs clarification?')->set('pastedReport', '**Working finding:** confirm the invoice trigger.')
            ->call('savePastedReport')->assertHasNoErrors()->assertSee('Investigation saved locally');
        $savedId = $work->get('investigationId');
        $this->assertSame(1, QaReport::where('ticket_id', $target->id)->count());
        $work->call('closeTicket')->call('openTicket', $target->id, 'qa')->assertSet('investigationId', $savedId)->assertSet('pastedReport', '**Working finding:** confirm the invoice trigger.')
            ->set('pastedReport', 'Updated finding: ask for one example invoice.')->call('savePastedReport')->assertHasNoErrors();
        $this->assertSame(1, QaReport::where('ticket_id', $target->id)->count());
        $this->assertSame('Updated finding: ask for one example invoice.', QaReport::find($savedId)->report['text']);
        $work->call('openTicket', $other->id, 'qa')->assertSet('pastedReport', '')->call('openInvestigation', $savedId)->assertSet('ticketId', $target->id)->assertSet('question', 'Which invoice behavior needs clarification?');
        $work->call('newInvestigation')->assertSet('investigationId', null)->set('investigationTitle', 'Second investigation')->set('question', 'Reproduce the cancellation case.')
            ->call('investigateWithCodex')->assertDispatched('open-codex', fn ($name, $parameters) => str_starts_with($parameters['url'], 'codex://new?') && str_contains(rawurldecode($parameters['url']), 'Reproduce the cancellation case.'));
        $this->assertSame(2, QaReport::where('ticket_id', $target->id)->count());
        Livewire::test(Desk::class, ['section' => 'qa'])->assertSee('Accessory workflow investigation')->set('investigationSearch', 'no matching phrase')->assertDontSee('Accessory workflow investigation')
            ->set('investigationSearch', 'Accessory workflow')->assertSee('Accessory workflow investigation')->call('openInvestigation', $savedId)->assertSet('ticketTab', 'qa')->assertSet('investigationId', $savedId);
        $work->set('ticketTab', 'overview')->set('nextActor', 'Product manager')->set('actionEvidence', '')->set('notes', str_repeat('x', 30001))->call('saveLocal')->assertHasErrors('notes');
        $this->assertSame(1, substr_count($work->html(), 'class="banner warning feedback-banner"'));
        $this->assertSame(1, substr_count($work->html(), 'class="banner error feedback-banner"'));
        $work->assertSee('Check these details')->assertSee('Action not completed');
        $this->assertStringContainsString('drawer-feedback', $work->html());
        $work->set('notes', 'Private notes')->set('actionEvidence', 'Clarify the invoice trigger with the reporter.')->call('saveLocal')->assertHasNoErrors()->assertSee('saved locally')->call('dismissFeedback')->assertSet('notice', '')
            ->call('togglePriorityReview')->assertSee('Flagged for priority review.')->call('togglePriorityReview')->assertSee('Priority review flag removed.');
        $this->assertFalse(Ticket::queue('mine')->whereKey($target->id)->exists());
        $this->assertSame('Reporter', $target->fresh()->next_actor);
        $work->set('proposedComment', '')->call('proposeComment')->assertHasErrors('proposedComment')->set('proposedComment', 'Please clarify the invoice trigger.')->call('proposeComment')->assertHasNoErrors()->assertSee('Comment prepared in Drafts');
        $this->assertSame('comment', Proposal::latest('id')->first()->kind);
        $work->call('createDraft')->set('requestSummary', 'X')->set('requester', '')->call('saveRequestDraft')->assertHasErrors(['requestSummary', 'requester']);
        $this->assertSame(1, substr_count($work->html(), 'class="banner warning feedback-banner"'));
        $work->assertSee('Check these details');
        $work->set('requestSummary', 'Synthetic invoice requirement')->set('requester', 'Synthetic Requester')->set('requestDescription', 'Expected behavior and acceptance criteria.')->call('saveRequestDraft')->assertHasNoErrors()->assertSet('showDraft', false);
        $this->assertSame('create', Proposal::latest('id')->first()->kind);
        $proposal = Proposal::latest('id')->first();
        $duplicates = \Mockery::mock(Proposals::class);
        $duplicates->shouldReceive('duplicates')->once()->with('Synthetic invoice requirement')->andReturn([['idReadable' => 'REQ-DUPLICATE', 'summary' => 'Related synthetic requirement']]);
        $this->app->instance(Proposals::class, $duplicates);
        $drafts = Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $proposal->id)->call('searchDuplicates')->assertSee('REQ-DUPLICATE')
            ->set('duplicatesReviewed', true)->call('saveProposal')->assertHasNoErrors();
        $this->assertTrue($proposal->fresh()->data['duplicates_reviewed']);
        $drafts->set('proposalSummary', 'Different title invalidates duplicate review')->assertSet('duplicatesReviewed', false)->call('saveProposal');
        $this->assertFalse($proposal->fresh()->data['duplicates_reviewed']);
        $drafts->call('closeReader')->assertSet('proposalId', null);
        $sourceId = $proposal->intake_source_id;
        $work->call('createDraft')->set('eml', UploadedFile::fake()->create('unsaved.eml', 1, 'message/rfc822'))->set('requestSummary', 'Discard this unsaved request')->set('requestDescription', 'Unsaved body')->set('requester', 'Original person')->set('requestParts', [['title' => 'Part one', 'description' => 'Unsaved split body', 'selected' => true]])
            ->call('discardRequestDraft')->assertSet('showDraft', false)->assertSet('requestSummary', '')->assertSet('requestDescription', '')->assertSet('requestParts', [])->assertSet('requestPriority', 'Normal')->assertSet('eml', null)->assertDispatched('desk-saved');
        $this->assertDatabaseHas('proposals', ['id' => $proposal->id]);
        $drafts->call('openProposal', $proposal->id)->call('deleteProposal', $proposal->id)->assertSet('proposalId', null)->assertSet('proposalText', '')->assertSee('Draft deleted.')->assertDispatched('desk-saved');
        $this->assertDatabaseMissing('proposals', ['id' => $proposal->id]);
        $this->assertDatabaseHas('intake_sources', ['id' => $sourceId]);
        $drafts->call('deleteProposal', $proposal->id)->assertSee('This draft is no longer available.')->call('openProposal', $proposal->id)->assertSet('proposalId', null)->assertSee('This draft is no longer available.');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Deleted local draft')->count());
        $states = ['failed', 'conflict', 'applying', 'uncertain', 'applied', 'linked', 'draft'];
        Proposal::insert(array_map(fn ($state) => ['ticket_id' => $ticket->id, 'kind' => 'comment', 'state' => $state, 'data' => json_encode(['text' => 'State guard '.$state]), 'created_at' => now(), 'updated_at' => now()], $states));
        $guarded = Proposal::where('kind', 'comment')->where('data->text', 'like', 'State guard %')->get()->keyBy('state');
        $drafts->call('openProposal', $guarded['draft']->id)->set('proposalText', 'Preserve another selected draft');
        foreach ($states as $state) {
            $id = $guarded[$state]->id;
            $drafts->call('deleteProposal', $id);
            if (in_array($state, Proposal::DELETABLE_STATES, true)) {
                $this->assertDatabaseMissing('proposals', ['id' => $id]);
                if ($state !== 'draft') {
                    $drafts->assertSet('proposalText', 'Preserve another selected draft');
                }
            } else {
                $this->assertDatabaseHas('proposals', ['id' => $id, 'state' => $state]);
                $drafts->assertSee('Only unpublished drafts can be deleted.');
            }
        }
        $drafts->call('openProposal', $guarded['applied']->id)->assertDontSee('wire:click="deleteProposal('.$guarded['applied']->id.')"', false);
        $this->assertSame(4, DB::table('action_events')->where('action', 'Deleted local draft')->count());
        $this->assertSame(3, DB::table('action_events')->where('action', 'Deleted local draft')->where('subject', $ticket->identifier)->count());
        $this->assertDatabaseHas('intake_sources', ['id' => $sourceId]);

        $settings = Livewire::test(Desk::class, ['section' => 'settings'])->set('codexWorkspacePath', 'relative-folder')->call('saveCodexWorkspace')->assertHasErrors('codexWorkspacePath')
            ->set('codexWorkspacePath', '/Users/test/New workspace')->call('saveCodexWorkspace')->assertHasNoErrors();
        $this->assertSame('/Users/test/New workspace', Workspace::preference('codex_workspace_path'));
        $settings->call('saveMapping')->assertHasErrors(['greenTag', 'blueTag', 'tagsConfirmed']);
        $connection = Integration::find('youtrack');
        $connection->update(['settings' => array_merge($connection->settings, ['tags' => [['id' => 'tag-green', 'name' => 'Developer feedback'], ['id' => 'tag-blue', 'name' => 'Reporter feedback']]])]);
        $settings->set('greenTag', 'tag-green')->set('blueTag', 'tag-blue')->set('tagsConfirmed', true)->call('saveMapping')->assertHasNoErrors();
        $this->assertSame('tag-blue', Workspace::preference('tag_mapping')['blue']);
        $selectDom = new \DOMDocument;
        @$selectDom->loadHTML($settings->html());
        $selectXpath = new \DOMXPath($selectDom);
        $picker = $selectXpath->query('//div[contains(@class,"searchable-select")][.//select[@id="select-greentag"]]')->item(0);
        $this->assertNotNull($picker);
        $this->assertTrue($picker->hasAttribute('wire:ignore'));
        $this->assertStringContainsString("entangle('greenTag')", $picker->getAttribute('x-data'));
        $this->assertStringNotContainsString("entangle('greenTag').live", $picker->getAttribute('x-data'));
        $pickerKey = $picker->getAttribute('wire:key');
        $connection->update(['settings' => array_merge($connection->settings, ['tags' => [['id' => 'tag-green', 'name' => 'Renamed feedback']]])]);
        $settings->call('$refresh');
        $this->assertStringNotContainsString($pickerKey, $settings->html());
        $filters->set('showFilter', true)->set('filterField', 'tag')->assertSee('Apply filter');
        $api = \Mockery::mock(YouTrack::class);
        $api->shouldReceive('discover')->once()->andThrow(new \RuntimeException('Synthetic denied access'));
        $this->app->instance(YouTrack::class, $api);
        $settings->call('verifyYouTrack')->assertSee('YouTrack discovery failed');
        $this->assertTrue(Ticket::whereKey($target->id)->exists());
        $workingApi = \Mockery::mock(YouTrack::class);
        $workingApi->shouldReceive('discover')->once()->andReturnNull();
        $this->app->instance(YouTrack::class, $workingApi);
        $settings->set('youtrackToken', 'synthetic-replacement-token')->call('saveYouTrack')->assertSet('youtrackToken', '')->assertSee('YouTrack MCP verified');
        $this->assertStringNotContainsString('synthetic-replacement-token', $settings->html());
        Livewire::test(Desk::class, ['section' => 'tickets'])->call('exportSummary')->assertFileDownloaded('bildau-selected-summary.csv');
        Livewire::test(Desk::class, ['section' => 'reports'])->set('period', 7)->call('exportReport')->assertFileDownloaded('bildau-review-summary.json');
        Queue::fake();
        Livewire::test(Desk::class)->call('refreshSources')->assertSee('Refresh queued');
        Queue::assertPushed(SyncWorkspace::class);
        $german = json_decode(file_get_contents(lang_path('de.json')), true);
        $english = json_decode(file_get_contents(lang_path('en.json')), true);
        $this->assertSame(array_keys($english), array_keys($german));
        foreach (['/dashboard', '/desk/tickets', '/desk/email', '/desk/reviews', '/desk/reminders', '/desk/qa', '/desk/reports', '/desk/activity', '/desk/settings', '/desk/actions'] as $url) {
            $response = $this->withSession(['locale' => 'de'])->get($url)->assertOk()->assertSee('lang="de"', false)->assertSee('Einstellungen');
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            $untranslated = [];
            foreach ($xpath->query('//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::code)] | //@placeholder | //@aria-label | //@title') as $node) {
                $text = trim($node->nodeValue);
                if (isset($german[$text]) && $german[$text] !== $text) {
                    $untranslated[] = $text;
                }
            }
            $this->assertSame([], array_unique($untranslated), $url.' has untranslated interface text');
        }
        Livewire::test(Desk::class, ['section' => 'tickets'])->call('openTicket', $target->id, 'qa')->assertSee('Titel der Untersuchung')->assertSee('Ergebnisse');
        request()->headers->set('Referer', 'http://localhost/desk/qa?investigationView=start');
        $currentPageLanguage = new LanguageSwitcher;
        $currentPageLanguage->mount();
        $currentPageLanguage->locale = 'de';
        $currentPageLanguage->updatedLocale();
        $this->assertSame('/desk/qa?investigationView=start', $currentPageLanguage->returnUrl);
        request()->headers->remove('Referer');
        $switcher = Livewire::test(LanguageSwitcher::class)->set('locale', 'de')->assertRedirect();
        $this->assertSame('de', Workspace::preference('locale'));
        $switcher->set('locale', 'fr')->assertHasErrors('locale')->set('locale', 'en')->assertHasNoErrors();
        $this->assertSame('en', Workspace::preference('locale'));
        $this->withSession(['locale' => 'en'])->get('/dashboard')->assertOk()->assertSee('lang="en"', false);
        Livewire::test(Desk::class)->call('logout')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->withSession(['locale' => 'de'])->get('/login')->assertOk()->assertSee('Willkommen bei Product Desk')->assertSee('Passwort')->assertSee('@submit.prevent', false);

        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');

        $this->actingAs($owner);
        $matrix = [];
        $importer = new YouTrack;
        foreach (['existing', 'new'] as $generation) {
            foreach (Ticket::STATUS_ACTORS as $status => $actor) {
                $key = count($matrix) + 1;
                $issue = ['id' => 'workflow-'.$key, 'idReadable' => 'REQ-WORKFLOW-'.$key, 'summary' => 'Workflow matrix '.$key, 'description' => 'Ready for the next step.', 'created' => now()->subDays(10)->getTimestampMs(), 'updated' => now()->subDays(4)->getTimestampMs(), 'resolved' => null,
                    'reporter' => ['id' => 'workflow-reporter', 'fullName' => 'Workflow Reporter', 'email' => 'reporter@example.test'],
                    'tags' => $generation === 'existing' ? array_map(fn ($name, $id) => ['id' => $id, 'name' => $name], array_values(Ticket::REVIEW_LABELS), ['blue', 'green', 'peer']) : [],
                    'comments' => [['id' => 'workflow-comment', 'text' => 'Please take the next step.', 'created' => now()->subDays(4)->getTimestampMs(), 'author' => ['id' => 'workflow-manager']]],
                    'customFields' => [['id' => 'workflow-status', 'name' => 'Status', '$type' => 'StateIssueCustomField', 'value' => ['id' => $status, 'name' => $status]], ['id' => 'workflow-assignee', 'name' => 'Assignee', '$type' => 'SingleUserIssueCustomField', 'value' => ['id' => 'workflow-dev', 'fullName' => 'Workflow Developer', 'email' => 'dev@example.test']]], 'attachments' => []];
                if ($generation === 'existing') {
                    DB::table('tickets')->insert(['remote_id' => $issue['id'], 'identifier' => $issue['idReadable'], 'summary' => $issue['summary'], 'status' => $status, 'next_actor' => $actor === 'Reporter' ? 'Developer' : 'Reporter', 'tags' => json_encode($issue['tags']), 'payload' => json_encode($issue), 'comments' => json_encode($issue['comments']), 'version' => YouTrack::version($issue), 'notes' => 'Preserve private context', 'synced_at' => now(), 'source_created_at' => now()->subDays(10), 'source_updated_at' => now()->subDays(4)]);
                    $old = Ticket::where('remote_id', $issue['id'])->firstOrFail();
                    $this->assertSame($actor, $old->next_actor, 'Old stored ownership cannot override status before refresh.');
                    $this->assertTrue(Ticket::whereKey($old->id)->actor([$actor])->exists());
                }
                $importer->importSnapshots([$issue]);
                $record = Ticket::where('remote_id', $issue['id'])->firstOrFail();
                $matrix[$record->identifier] = $issue;
                $this->assertSame($actor, $record->next_actor);
                $this->assertSame($actor, $record->getRawOriginal('next_actor'));
                $workspace = Livewire::test(Desk::class, ['workspace' => 'ticket', 'reference' => $record->identifier])->set('nextActor', $actor === 'Reporter' ? 'Developer' : 'Reporter')->assertSet('nextActor', $actor)
                    ->call('recoverDraft', ['kind' => 'ticket', 'ticket' => $record->id, 'tab' => 'manage'], ['nextActor' => $actor === 'Reporter' ? 'Developer' : 'Reporter', 'notes' => 'Unsaved recovery context'])->assertSet('nextActor', $actor)->assertSet('notes', 'Unsaved recovery context');
                $this->assertSame($generation === 'existing' ? 'Preserve private context' : null, $record->fresh()->notes, 'Recovery keeps text but does not save or restore obsolete ownership.');
                if ($generation === 'existing' && $status === 'Confirmed') {
                    $workspace->call('recoverDraft', ['kind' => 'reminder', 'ticket' => $record->id, 'recipientRole' => 'reporter'], ['manualBody' => 'Keep this unsent reporter question.'])->assertSet('manualRecipientRole', 'reporter')->assertSet('manualToName', 'Workflow Reporter')->assertSet('manualBody', 'Keep this unsent reporter question.');
                    $workspace->call('openTicket', $record->id, 'manage')->set('actionEvidence', '')->set('notes', 'Preserve private context')->call('saveLocal')->assertHasNoErrors()->assertSet('nextActor', 'Developer');
                }
                $this->assertSame($issue['tags'], $record->tags);
                $this->assertSame($status === 'Waiting for review', Ticket::whereKey($record->id)->queue('review')->exists());
                $this->assertSame($status === 'Waiting for review', Ticket::whereKey($record->id)->queue('reporter')->exists());
                $this->assertSame($status === 'IT verification', Ticket::whereKey($record->id)->queue('qa')->exists());
                $this->assertSame(in_array($status, ['Confirmed', 'Being handled']), Ticket::whereKey($record->id)->queue('development')->exists());
                $this->assertSame(! in_array($status, ['Waiting for review', 'IT verification']), Ticket::whereKey($record->id)->standup()->exists());
                if ($status === 'IT verification') {
                    $record->update(['activities' => [['field' => ['name' => 'Status'], 'timestamp' => now()->subWeekdays(6)->getTimestampMs(), 'added' => [['name' => 'IT verification']]]]]);
                    $this->assertTrue(Ticket::whereKey($record->id)->standup()->exists());
                }
                if ($status === 'Confirmed') {
                    $this->assertSame('Who will take the next step, what work remains, and by when?', $record->standupHint()['question'], 'New and historical Confirmed tickets do not need a prior review or a green tag.');
                }
                $this->assertSame(match ($status) {
                    'Confirmed' => 'Ready for development', 'Being handled' => 'Check progress and blockers', 'IT verification' => 'Review internal testing', default => 'Check reporter feedback'
                }, $record->suggestedAction()['label']);
                $this->assertSame($status === 'Waiting for review', $record->reminderRoleAllowed('reporter'));
                $this->assertSame($status !== 'Waiting for review', $record->reminderRoleAllowed('assignee'));
                $this->assertFalse(Ticket::whereKey($record->id)->queue('mine')->exists());
                $this->assertFalse(Ticket::whereKey($record->id)->queue('unclear')->exists());
                $this->assertNull($record->reviewed_version, 'Workflow classification does not create QA or acceptance evidence.');
                if ($generation === 'existing') {
                    $this->assertSame('Preserve private context', $record->notes);
                }
            }
        }
        $scope = Ticket::where('identifier', 'like', 'REQ-WORKFLOW-%');
        $this->assertSame(2, (clone $scope)->queue('review')->count());
        $this->assertSame(2, (clone $scope)->queue('qa')->count());
        $this->assertSame(4, (clone $scope)->queue('development')->count());
        $this->assertSame(4, (clone $scope)->reviewLabel(['both'])->count(), 'Optional tag filters still apply independently of status.');
        DB::table('tickets')->where('identifier', 'like', 'REQ-WORKFLOW-%')->update(['next_actor' => 'Unclear']);
        $manualOwner = Ticket::where('status', 'Pending')->firstOrFail();
        $manualOwner->update(['next_actor' => 'Product manager']);
        Ticket::refreshWorkflow();
        $this->assertSame('Product manager', $manualOwner->fresh()->getRawOriginal('next_actor'));
        $manualOwner->update(['next_actor' => 'Reporter']);
        Livewire::test(Desk::class, ['workspace' => 'ticket', 'reference' => $manualOwner->identifier])->set('actionEvidence', '')->call('saveLocal')->assertHasErrors('actionEvidence');
        $this->assertTrue(Ticket::whereKey($manualOwner->id)->queue('reporter', 3, true)->exists(), 'Unrelated explicit clarification ownership outside the four phases is retained.');
        $this->assertSame(2, (clone $scope)->where('next_actor', 'Reporter')->count());
        $this->assertSame(6, (clone $scope)->where('next_actor', 'Developer')->count());
        $workflowApi = \Mockery::mock(YouTrack::class)->makePartial();
        $workflowApi->shouldReceive('fresh')->andReturnUsing(fn ($identifier) => $matrix[$identifier]);
        $workflowApi->shouldNotReceive('request');
        $this->app->instance(YouTrack::class, $workflowApi);
        $ids = (clone $scope)->pluck('id')->all();
        foreach (['reporter', 'assignee'] as $role) {
            $rows = app(Reminders::class)->previewBulk($ids, $role, 3, '{name}: {ticket} {url}');
            $this->assertCount($role === 'reporter' ? 2 : 6, array_filter($rows, fn ($row) => $row['eligible']));
            foreach ($rows as $row) {
                if (! $row['eligible']) {
                    $this->assertStringContainsString('REMINDER_WORKFLOW_OWNER_CHANGED', $row['reason']);
                }
            }
        }
        foreach ($matrix as $identifier => $issue) {
            $record = Ticket::where('identifier', $identifier)->firstOrFail();
            foreach (['reporter', 'assignee'] as $role) {
                $person = $role === 'reporter' ? $record->reporter : $record->assignee;
                $rule = ReminderRule::create(['ticket_id' => $record->id, 'request_id' => 'manual:workflow-'.$role, 'recipient_role' => $role, 'recipient_id' => $person['id'], 'recipient_name' => $person['fullName'], 'recipient_email' => $person['email'], 'identity_verified' => true, 'evidence' => 'Synthetic question.', 'requested_at' => now(), 'due_at' => now()->addDays(3), 'channels' => ['manual_email'], 'template' => 'Synthetic message.', 'status' => 'scheduled']);
                try {
                    app(Reminders::class)->checkBeforeSending($rule);
                    $this->assertTrue($record->reminderRoleAllowed($role));
                } catch (ReminderBlocked $exception) {
                    $this->assertFalse($record->reminderRoleAllowed($role));
                    $this->assertSame('workflow_owner_changed', $exception->reasonCode);
                    $this->assertSame('review', $rule->fresh()->status);
                }
            }
        }
        Livewire::withQueryParams(['aiTab' => 'labels', 'tagFilter' => 'blue'])->test(Desk::class, ['section' => 'actions'])->assertSet('tagFilter', 'blue')->assertViewHas('queueTickets', fn ($rows) => $rows->filter(fn ($row) => str_starts_with($row->identifier, 'REQ-WORKFLOW-'))->count() === 4);
        $this->assertStringContainsString(Ticket::WORKFLOW, app(AiReviews::class)->instructions());
        $this->assertStringContainsString(Ticket::WORKFLOW, app(AiReviews::class)->instructions(new AiReview(['input' => ['purpose' => 'filters']])));
        Ticket::where('identifier', 'REQ-WORKFLOW-1')->firstOrFail()->replicate()->fill(['identifier' => 'REQ-WORKFLOW-10', 'remote_id' => 'workflow-10'])->save();
        Livewire::withQueryParams(['aiTab' => 'labels', 'search' => 'id:REQ-WORKFLOW-1'])->test(Desk::class, ['section' => 'actions'])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1 && $rows->first()->identifier === 'REQ-WORKFLOW-1')
            ->set('search', 'REQ-WORKFLOW-1')->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 2);
        Proposal::insert(array_map(fn ($state) => ['kind' => $state === 'conflict' ? 'update' : 'comment', 'state' => $state, 'ticket_id' => $manualOwner->id, 'baseline' => '{}', 'data' => json_encode($state === 'applied' ? ['text' => '**Daily UX draft applied** with a [readable link](https://example.test/details).'] : ($state === 'draft' ? ['text' => '![Daily UX draft evidence](https://example.test/proof.png)'] : ['display' => 'Daily UX draft '.$state])), 'created_at' => now(), 'updated_at' => now()], ['applied', 'draft', 'conflict']));
        $draftList = Livewire::test(Desk::class, ['section' => 'reviews'])->set('draftSearch', 'Daily UX draft');
        $draftList->assertViewHas('proposals', fn ($rows) => $rows->pluck('state')->all() === ['conflict', 'draft', 'applied'])
            ->assertSee('Daily UX draft applied with a readable link.')->assertDontSee('**Daily UX draft applied**')
            ->set('draftStates', ['draft'])->assertViewHas('proposals', fn ($rows) => $rows->total() === 1)->assertSee(__('Saved proposal'))->assertDontSee('![Daily UX draft evidence]')
            ->set('draftStates', ['applied', 'conflict'])->assertViewHas('proposals', fn ($rows) => $rows->total() === 2)
            ->set('draftSearch', 'no matching local draft')->assertViewHas('proposals', fn ($rows) => $rows->total() === 0)
            ->set('draftSearch', 'Daily UX draft')->set('draftStates', [])->assertViewHas('proposals', fn ($rows) => $rows->total() === 3);
        $this->assertStringNotContainsString('role="button"', (string) view('components.copy-text', ['value' => '', 'label' => 'Contact', 'attributes' => new ComponentAttributeBag, 'slot' => new ComponentSlot]));

    }
}
