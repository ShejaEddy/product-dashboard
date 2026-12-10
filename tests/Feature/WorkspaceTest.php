<?php

namespace Tests\Feature;

use App\Exceptions\ReminderBlocked;
use App\Jobs\RunReminderSchedule;
use App\Jobs\SyncWorkspace;
use App\Livewire\Desk;
use App\Livewire\ReminderSchedules;
use App\Models\Integration;
use App\Models\MailMessage;
use App\Models\PersonalReminder;
use App\Models\Proposal;
use App\Models\QaReport;
use App\Models\ReminderRule;
use App\Models\ReminderSchedule;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AiReviews;
use App\Services\Gmail;
use App\Services\Handoffs;
use App\Services\Proposals;
use App\Services\Reminders;
use App\Services\Reports;
use App\Services\Standups;
use App\Services\Workspace;
use App\Services\YouTrack;
use Google\Client;
use Google\Service\Gmail as GoogleGmail;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class WorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function issue(int $number = 1): array
    {
        return [
            'id' => '2-'.$number, 'idReadable' => 'REQ-'.$number, 'summary' => 'Synthetic request '.$number,
            'description' => 'Expected behavior and synthetic record 101.', 'created' => now()->subDays(12)->getTimestampMs(),
            'updated' => now()->getTimestampMs(), 'resolved' => null,
            'reporter' => ['id' => '1-1', 'login' => 'reporter', 'fullName' => 'Synthetic Reporter', 'email' => 'reporter@example.test'],
            'customFields' => [
                ['id' => 'f-status', 'name' => 'Status', '$type' => 'StateIssueCustomField', 'value' => ['id' => 's-pending', 'name' => 'Pending']],
                ['id' => 'f-priority', 'name' => 'Priority', '$type' => 'SingleEnumIssueCustomField', 'value' => ['id' => 'p-normal', 'name' => 'Normal']],
            ],
            'tags' => [['id' => 'tag-blue', 'name' => 'Awaiting feedback', 'color' => ['background' => '#3366cc', 'foreground' => '#ffffff']]],
            'attachments' => [], 'links' => [],
        ];
    }

    private function ticket(array $issue): Ticket
    {
        return Ticket::create([
            'remote_id' => $issue['id'], 'identifier' => $issue['idReadable'], 'summary' => $issue['summary'], 'description' => $issue['description'],
            'status' => 'Pending', 'priority' => 'Normal', 'reporter' => $issue['reporter'], 'tags' => $issue['tags'],
            'payload' => $issue, 'comments' => $issue['comments'] ?? [], 'version' => YouTrack::version($issue),
            'source_created_at' => Carbon::createFromTimestampMs($issue['created']),
            'source_updated_at' => Carbon::createFromTimestampMs($issue['updated']), 'synced_at' => now(),
        ]);
    }

    public function test_filtered_bulk_reminders_and_developer_standup_preserve_truthful_local_outcomes(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        $this->travelTo(Carbon::parse('2026-11-10 07:00:00 UTC'));
        $continue = ['id' => '7-39', 'name' => 'Processing can continue - review done'];
        $peer = ['id' => '7-46', 'name' => 'Review by peers required'];
        Integration::create(['name' => 'youtrack', 'status' => 'connected', 'synced_at' => now(), 'settings' => ['tags' => [$continue, $peer]]]);
        $issues = $tickets = [];
        foreach (range(1, 10) as $number) {
            $issue = $this->issue($number);
            $developer = ['id' => '1-2', 'fullName' => 'Synthetic Developer', 'email' => 'developer@example.test'];
            $issue['customFields'][] = ['name' => 'Assignee', 'value' => $developer];
            $issue['comments'] = [['id' => 'reply-'.$number, 'text' => 'Please review the result.', 'created' => now()->subDays(5)->getTimestampMs(), 'author' => $number === 2 ? $issue['reporter'] : $developer]];
            $issue['tags'] = [$number % 2 ? $continue : $peer];
            if ($number === 6) {
                $issue['resolved'] = now()->getTimestampMs();
            }
            if ($number === 7) {
                $issue['reporter']['email'] = '';
            }
            $issues[$issue['idReadable']] = $issue;
            $tickets[$number] = $this->ticket($issue);
            $tickets[$number]->update(['assignee' => $developer, 'resolved' => $number === 6]);
        }
        $source = Mockery::mock(YouTrack::class);
        $source->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $source->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $source->shouldReceive('fresh')->andReturnUsing(function ($id) use (&$issues) {
            return $issues[$id];
        });
        $this->app->instance(YouTrack::class, $source);
        $service = app(Reminders::class);
        $template = "{name},\n\nPlease review {ticket} {title}\n{url}\nEddy";
        $old = ReminderRule::create(['ticket_id' => $tickets[3]->id, 'request_id' => 'manual:old', 'recipient_id' => '1-1', 'recipient_name' => 'Synthetic Reporter', 'recipient_email' => 'reporter@example.test', 'identity_verified' => true, 'subject' => 'REQ-3', 'template' => 'Old message', 'evidence' => 'Synthetic recorded reminder', 'requested_at' => now()->subDays(10), 'due_at' => now()->subDay(), 'sent_at' => now()->subDays(4), 'status' => 'waiting', 'channels' => ['manual_email']]);
        $recent = $old->replicate();
        $recent->fill(['ticket_id' => $tickets[4]->id, 'request_id' => 'manual:recent', 'sent_at' => now()->subDay()])->save();
        $uncertain = $old->replicate();
        $uncertain->fill(['ticket_id' => $tickets[5]->id, 'request_id' => 'manual:uncertain', 'sent_at' => null])->save();
        DB::table('deliveries')->insert(['reminder_rule_id' => $uncertain->id, 'cycle' => 1, 'channel' => 'gmail', 'status' => 'uncertain', 'created_at' => now(), 'updated_at' => now()]);
        $issues['REQ-8']['description'] .= ' Changed after sync.';
        $preview = $service->previewBulk(array_map(fn ($ticket) => $ticket->id, $tickets), 'reporter', 3, $template);
        $this->assertTrue($preview[$tickets[1]->id]['eligible']);
        $this->assertTrue($preview[$tickets[3]->id]['eligible']);
        foreach ([2, 4, 5, 6, 7, 8] as $number) {
            $this->assertFalse($preview[$tickets[$number]->id]['eligible']);
            $this->assertNotEmpty($preview[$tickets[$number]->id]['reason']);
            $this->assertStringNotContainsString('errors.', $preview[$tickets[$number]->id]['reason']);
        }
        $prepared = $service->prepareBulk(array_intersect_key($preview, array_flip([$tickets[1]->id, $tickets[3]->id])), 'reporter', 3, $template);
        $this->assertSame('stopped', $old->fresh()->status);
        $rule = ReminderRule::findOrFail($prepared[$tickets[1]->id]['rule_id']);
        $this->assertNull($rule->sent_at);
        $this->assertSame('2026-11-13 09:00', $rule->due_at->timezone('Africa/Kigali')->format('Y-m-d H:i'));
        $again = $service->prepareBulk([$tickets[1]->id => $prepared[$tickets[1]->id]], 'reporter', 3, $template.' Changed template');
        $this->assertSame($rule->id, $again[$tickets[1]->id]['rule_id']);
        $this->assertSame($rule->template, $again[$tickets[1]->id]['message']);
        $this->assertSame(1, DB::table('action_events')->where('event_key', 'reminder-prepared:'.$rule->id)->count());
        $desk = Livewire::test(Desk::class, ['section' => 'actions'])->set('aiTicketIds', [$tickets[1]->id])->call('openBulkReminders')->call('previewBulkReminders')
            ->set('bulkVerified', true)->call('prepareBulkReminders')->assertHasNoErrors()->assertSet('bulkVerified', false)
            ->call('sendBulkReminders', $tickets[1]->id)->assertSet('bulkReminderPreview.'.$tickets[1]->id.'.result', 'prepared')
            ->call('remindBulkTomorrow', $tickets[1]->id)->assertHasNoErrors();
        $this->assertSame('2026-11-11 09:00', $rule->fresh()->due_at->timezone('Africa/Kigali')->format('Y-m-d H:i'));
        $this->assertNull($rule->fresh()->sent_at);
        $desk->call('recordBulkManualSent', $tickets[1]->id)->assertSet('bulkReminderPreview.'.$tickets[1]->id.'.result', 'manual');
        $this->assertSame('waiting', $rule->fresh()->status);
        $this->assertSame(1, DB::table('deliveries')->where('reminder_rule_id', $rule->id)->where('status', 'manual')->count());
        try {
            $service->recordManualSent($rule);
            $this->fail('Repeated manual confirmation must not duplicate activity.');
        } catch (ReminderBlocked $exception) {
            $this->assertSame('already_dispatched', $exception->reasonCode);
        }
        $this->assertSame(1, DB::table('action_events')->where('event_key', 'manual-email:'.$rule->id)->count());
        $this->assertSame(1, app(Reports::class)->day('2026-11-10')['manual_sent']);
        Livewire::test(Desk::class)->call('recoverDraft', ['kind' => 'reminder', 'reminder' => $rule->id], ['manualBody' => 'Stale unsent text'])->assertSet('manualBody', $rule->fresh()->template)->assertSee('Recorded sending and publication history cannot be replaced');
        $this->assertFalse(Ticket::whereKey($tickets[1]->id)->queue('all')->exists());
        $this->assertFalse(Ticket::whereKey($tickets[1]->id)->queue('standup')->exists());
        $this->assertTrue(Ticket::whereKey($tickets[1]->id)->reminderActivity('waiting')->exists());
        foreach (['tickets', 'dashboard', 'actions'] as $section) {
            $listing = Livewire::test(Desk::class, ['section' => $section])->call('showActionTickets');
            $withoutReminded = $listing->viewData('queueTickets')->total();
            $listing->set('includeReminded', true)->assertViewHas('queueTickets', fn ($rows) => $rows->total() === $withoutReminded + 1 && $rows->perPage() === ($section === 'dashboard' ? 8 : 20));
            $includedIds = [];
            $pages = $listing->viewData('queueTickets')->lastPage();
            foreach (range(1, $pages) as $page) {
                $listing->call('setPage', $page);
                $includedIds = array_merge($includedIds, $listing->viewData('queueTickets')->pluck('id')->all());
            }
            $this->assertSame($withoutReminded + 1, count(array_unique($includedIds)));
            $this->assertSame(1, count(array_filter($includedIds, fn ($id) => $id === $tickets[1]->id)));
        }
        Livewire::test(Desk::class, ['section' => 'tickets'])->set('filters', ['reminderActivity' => ['include' => ['waiting']]])->assertViewHas('queueTickets', fn ($rows) => $rows->pluck('id')->all() === [$tickets[1]->id]);
        $tickets[1]->update(['notes' => 'A private edit', 'synced_at' => now()]);
        $this->travel(7)->days();
        $this->assertFalse(Ticket::whereKey($tickets[1]->id)->queue('all')->exists(), 'Time, local writes and repeated syncs do not reset a confirmed reminder.');
        $blocked = $service->previewBulk([$tickets[1]->id], 'reporter', 3, $template);
        $this->assertFalse($blocked[$tickets[1]->id]['eligible']);
        $this->assertStringContainsString('[REMINDER_NO_NEW_ACTIVITY]', $blocked[$tickets[1]->id]['reason']);
        $duplicate = $rule->replicate();
        $duplicate->fill(['request_id' => 'manual:new-idle-attempt', 'sent_at' => null, 'status' => 'scheduled', 'created_at' => now(), 'requested_at' => now()])->save();
        try {
            $service->checkBeforeSending($duplicate);
            $this->fail('Direct preflight must reject idle reminders after the cooldown too.');
        } catch (ReminderBlocked $exception) {
            $this->assertSame('no_new_activity', $exception->reasonCode);
        }
        $duplicate->delete();
        $this->travel(-7)->days();
        $updated = $issues['REQ-1'];
        $updated['comments'][] = ['id' => 'new-evidence', 'created' => now()->addSecond()->getTimestampMs(), 'text' => 'A new developer update', 'author' => ['id' => '1-2']];
        $tickets[1]->update(['comments' => $updated['comments']]);
        $this->assertTrue(Ticket::whereKey($tickets[1]->id)->queue('all')->exists());
        $this->assertTrue(Ticket::whereKey($tickets[1]->id)->reminderActivity('new')->exists());
        $updated['comments'][1]['deleted'] = true;
        $tickets[1]->update(['comments' => $updated['comments']]);
        $this->assertFalse(Ticket::whereKey($tickets[1]->id)->queue('all')->exists());
        $tickets[1]->update(['comments' => $issues['REQ-1']['comments']]);

        Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderFilter', 'sent_today')->assertViewHas('manualRules', fn ($rows) => $rows->total() === 1)->assertViewHas('emailCounts', fn ($counts) => (int) $counts->sent_today === 1);
        $devPreview = $service->previewBulk([$tickets[2]->id, $tickets[9]->id], 'assignee', 3, $template);
        $this->assertTrue($devPreview[$tickets[2]->id]['eligible']);
        $this->assertFalse($devPreview[$tickets[9]->id]['eligible']);
        $dev = $service->prepareBulk([$tickets[2]->id => $devPreview[$tickets[2]->id]], 'assignee', 3, $template);
        $devRule = ReminderRule::findOrFail($dev[$tickets[2]->id]['rule_id']);
        $this->assertSame('assignee', $devRule->recipient_role);
        $this->assertSame('developer@example.test', $devRule->recipient_email);
        $issues['REQ-2']['customFields'][2]['value']['email'] = '';
        try {
            $service->checkBeforeSending($devRule);
            $this->fail('Missing current developer email must block sending.');
        } catch (ReminderBlocked $exception) {
            $this->assertSame('recipient_missing', $exception->reasonCode);
        }
        $issues['REQ-2']['customFields'][2]['value']['email'] = 'developer@example.test';
        $issues['REQ-2']['customFields'][2]['value']['id'] = 'dev-reassigned';
        try {
            $service->checkBeforeSending($devRule);
            $this->fail('Changed developer must block sending.');
        } catch (ReminderBlocked $exception) {
            $this->assertSame('assignee_changed', $exception->reasonCode);
        }
        $issues['REQ-2']['customFields'][2]['value']['id'] = '1-2';
        $issues['REQ-2']['comments'][0]['updated'] = now()->addMinute()->getTimestampMs();
        try {
            $service->checkBeforeSending($devRule);
            $this->fail('An edited conversation must be reviewed before sending.');
        } catch (ReminderBlocked $exception) {
            $this->assertSame('conversation_changed', $exception->reasonCode);
        }
        unset($issues['REQ-2']['comments'][0]['updated']);
        $issues['REQ-2']['comments'][] = ['id' => 'new-dev-reply', 'text' => 'Here is the answer.', 'created' => now()->addMinute()->getTimestampMs(), 'author' => ['id' => '1-2']];
        try {
            $service->checkBeforeSending($devRule);
            $this->fail('Developer reply must block sending.');
        } catch (ReminderBlocked $exception) {
            $this->assertSame('assignee_replied', $exception->reasonCode);
        }
        foreach ($tickets as $number => $standupTicket) {
            $standupTicket->update(['status' => $number % 2 ? 'Confirmed' : 'IT verification', 'activities' => [['field' => ['name' => 'Status'], 'timestamp' => now()->subWeekdays(6)->getTimestampMs(), 'removed' => [['name' => 'IT verification']], 'added' => [['name' => $number % 2 ? 'Confirmed' : 'IT verification']]]]]);
        }
        $desk = Livewire::test(Desk::class, ['section' => 'tickets'])->set('includeReminded', true)->set('filters', ['lastReplyRole' => ['include' => ['reporter']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1)
            ->set('filters', ['lastReplyAuthor' => ['include' => ['1-2']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 8)
            ->set('filters', ['reminderAge' => ['after' => 3]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 7)
            ->set('filters', ['reminderAge' => ['before' => 3]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 2)
            ->call('openStandup')->assertViewHas('queueTickets', fn ($rows) => $rows->count() === 8)->set('includeReminded', true)->assertViewHas('queueTickets', fn ($rows) => $rows->count() === 9)->assertSet('standupIncludeDevelopment', true);
        $standupSettings = Workspace::preference('standup_view', []);
        Workspace::put('standup_view', ['tags' => [], 'include_development' => true, 'include_examination' => true, 'quiet_days' => 3]);
        $clock = now()->copy();
        $originalAgeTickets = [$tickets[1]->only(['summary', 'status', 'priority', 'assignee', 'activities', 'comments', 'source_created_at']), $tickets[2]->only(['summary', 'status', 'priority', 'assignee', 'activities', 'comments', 'source_created_at'])];
        $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Kigali'));
        $entry = fn ($date, $status = 'IT verification', $field = 'Status') => ['field' => ['name' => $field], 'timestamp' => Carbon::parse($date, 'Africa/Kigali')->getTimestampMs(), 'added' => [['name' => $status]]];
        $timed = $tickets[2];
        $timed->update(['status' => 'IT verification', 'priority' => 'Normal', 'assignee' => $developer, 'comments' => [['created' => now()->getTimestampMs(), 'text' => 'A progress update.', 'author' => $developer]]]);
        $timed->update(['activities' => [$entry('2026-11-12 10:00')], 'comments' => [['created' => now()->subHours(3)->getTimestampMs(), 'text' => 'The code is now in staging. The focused checks pass; the normal acceptance transfer is next.', 'author' => $developer]]]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'Recent healthy internal testing is normal progress, not a stand-up anomaly.');
        $timed->update(['comments' => [['created' => now()->subDays(4)->getTimestampMs(), 'text' => 'Earlier verification update.', 'author' => $developer]]]);
        foreach ([
            [[$entry('2026-11-12 10:00')], true],
            [[$entry('2026-11-13 00:00')], false],
            [[$entry('2026-11-13 10:00')], false],
            [[$entry('2026-11-16 10:00')], false],
            [[], false],
            [[$entry('2026-11-12 10:00'), $entry('2026-11-19 10:00')], false],
            [[$entry('2026-11-12 10:00'), $entry('2026-11-19 10:00', 'Major', 'Priority')], true],
            [[$entry('2026-11-12 10:00'), $entry('2027-01-01 10:00')], true],
            [[$entry('2026-11-12 10:00'), $entry('2026-11-19 10:00', 'Confirmed')], false],
        ] as [$activities, $expected]) {
            $timed->update(['activities' => $activities]);
            $this->assertSame($expected, Ticket::whereKey($timed->id)->standup()->exists());
        }
        foreach (['2026-11-12 10:00' => false, '2026-11-09 10:00' => false, '2026-11-06 10:00' => true, '2026-10-30 10:00' => true] as $entered => $expected) {
            $timed->update(['activities' => [$entry($entered)]]);
            $this->assertSame($expected, Ticket::whereKey($timed->id)->queue('followup', 3, true)->exists(), 'Needs follow-up shows IT verification only after two weeks of working days: '.$entered);
            $this->assertTrue(Ticket::whereKey($timed->id)->standup()->exists(), 'Quiet IT verification beyond five working days stays in stand-up.');
        }
        $timed->update(['comments' => [['id' => 'healthy', 'created' => now()->subHours(3)->getTimestampMs(), 'text' => 'Staging checks pass; acceptance transfer is next.', 'author' => $developer]]]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'Verification age alone cannot override a healthy recent update.');
        $hint = $timed->fresh()->standupHint();
        $this->assertTrue($hint['overdue_verification']);
        $this->assertSame(15, $hint['verification_days']);
        $this->assertStringContainsString('longer than the expected two weeks', $hint['attention']);
        $this->assertTrue(Ticket::whereKey($timed->id)->meetingState(['verification'], '2026-11-20')->exists());
        $timed->update(['activities' => [$entry('2026-11-09 10:00')]]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'Nine working days with a healthy update is still normal progress.');
        $this->assertFalse($timed->fresh()->standupHint()['overdue_verification']);
        $timed->update(['comments' => [['created' => now()->subDays(4)->getTimestampMs(), 'text' => 'Earlier verification update.', 'author' => $developer]]]);
        $timed->update(['activities' => [$entry('2026-11-13 10:00')]]);
        foreach (['2026-11-21 12:00' => false, '2026-11-22 12:00' => false, '2026-11-23 09:00' => true] as $date => $expected) {
            $this->travelTo(Carbon::parse($date, 'Africa/Kigali'));
            $this->assertSame($expected, Ticket::whereKey($timed->id)->standup()->exists());
        }
        $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Kigali'));
        $timed->update(['activities' => [$entry('2026-11-12 10:00')], 'assignee' => null]);
        foreach (['Normal' => false, 'Minor' => false, 'Major' => false, 'Critical' => true, 'Show-stopper' => true] as $priority => $expected) {
            $timed->update(['priority' => $priority]);
            $this->assertSame($expected, Ticket::whereKey($timed->id)->standup()->exists());
        }
        $timed->update(['status' => 'Being handled', 'assignee' => $developer, 'priority' => 'Normal', 'priority_review' => false, 'comments' => [], 'source_created_at' => now()->subMonth(), 'activities' => [$entry('2026-11-19 10:00', 'Being handled')]]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'Recent developer pickup is not stalled work merely because no comment was posted.');
        $timed->update(['activities' => [$entry('2026-11-16 10:00', 'Being handled')]]);
        $this->assertTrue(Ticket::whereKey($timed->id)->standup()->exists(), 'Quiet developer work beyond the selected interval still needs follow-up.');
        $timed->update(['activities' => [$entry('2026-11-19 10:00', 'Being handled')], 'comments' => [['id' => 'review-blocker', 'created' => now()->getTimestampMs(), 'text' => 'The PR review requests changes.', 'author' => $developer]]]);
        $this->assertTrue(Ticket::whereKey($timed->id)->standup()->exists(), 'A real review problem is independent of normal progress.');
        $timed->update(['priority' => 'Critical', 'comments' => []]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'Critical priority alone does not override a recent normal developer pickup.');
        $timed->update(['assignee' => null]);
        $this->assertTrue(Ticket::whereKey($timed->id)->standup()->exists(), 'Unassigned urgent work still needs an ownership decision.');
        $timed->update(['assignee' => $developer]);
        $timed->update(['activities' => [$entry('2026-11-16 10:00', 'Being handled')]]);
        $this->assertTrue(Ticket::whereKey($timed->id)->standup()->exists(), 'Urgent work without recent progress needs a decision.');
        $this->assertStringContainsString('Urgent issue', $timed->fresh()->standupHint()['attention']);
        $reporter = $timed->reporter;
        $timed->update(['status' => 'Confirmed', 'activities' => [$entry('2026-11-20 07:00', 'Confirmed')], 'comments' => [['id' => 'reopened', 'created' => now()->subHour()->getTimestampMs(), 'text' => 'The problem happens again today.', 'author' => $reporter]]]);
        $this->assertTrue(Ticket::whereKey($timed->id)->standup()->exists(), 'A reopened urgent issue without developer progress stays in.');
        $timed->update(['comments' => [...$timed->comments, ['id' => 'dev-progress', 'created' => now()->subMinutes(10)->getTimestampMs(), 'text' => 'Looking into the logs now.', 'author' => $developer]]]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'A recent developer reply is progress; urgency alone does not add a topic.');
        $timed->update(['status' => 'IT verification', 'activities' => [$entry('2026-11-12 10:00')], 'comments' => [['id' => 'healthy-critical', 'created' => now()->subHours(2)->getTimestampMs(), 'text' => 'Staging checks pass; the acceptance step is next.', 'author' => $reporter]]]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'Healthy internal testing is normal progress even for Critical work.');
        $timed->update(['priority' => 'Normal', 'status' => 'Waiting for review', 'activities' => [$entry('2026-11-18 10:00', 'Waiting for review')], 'comments' => [['id' => 'old-failure', 'created' => Carbon::parse('2026-11-16 09:00', 'Africa/Kigali')->getTimestampMs(), 'text' => 'I could not see any change. The error is still there.', 'author' => $reporter]]]);
        $this->assertNull($timed->fresh()->standupHint()['signal']);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'Feedback older than the latest status change is superseded routine reporter review.');
        $timed->update(['comments' => [['id' => 'new-failure', 'created' => now()->subHour()->getTimestampMs(), 'text' => 'I tested again. The error is still there.', 'author' => $reporter]]]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'Waiting for review stays reporter-owned even after failed feedback; review the next workflow step separately.');
        $this->assertSame('feedback', $timed->fresh()->standupHint()['signal']);
        $timed->update(['comments' => [['id' => 'question', 'created' => now()->subHour()->getTimestampMs(), 'text' => 'Should the export include last year?', 'author' => $reporter]]]);
        $this->assertFalse(Ticket::whereKey($timed->id)->standup()->exists(), 'An isolated question mark is not a failed review.');
        $timed->update(['status' => 'IT verification', 'activities' => [$entry('2026-11-12 10:00'), $entry('2026-11-13 10:00')], 'comments' => [['id' => 'old-move', 'created' => Carbon::parse('2026-11-12 09:00', 'Africa/Kigali')->getTimestampMs(), 'text' => 'I am setting this ticket back to Waiting for review.', 'author' => $developer]]]);
        $this->assertFalse($timed->fresh()->standupHint()['mismatch'], 'An older reply cannot contradict a later status change.');
        $timed->update(['comments' => [['id' => 'new-move', 'created' => now()->subHour()->getTimestampMs(), 'text' => 'I am setting this ticket back to Waiting for review.', 'author' => $developer]]]);
        $this->assertTrue($timed->fresh()->standupHint()['mismatch'], 'A reply newer than the status still flags a direct contradiction.');
        $timed->update(['status' => 'IT verification', 'priority' => 'Critical', 'assignee' => null, 'activities' => [$entry('2026-11-12 10:00')]]);
        $this->assertTrue(Ticket::whereKey($timed->id)->standup()->exists(), 'A recent reply does not settle missing ownership of urgent internal verification.');
        $tickets[1]->update(['summary' => 'Standup age sorting assigned', 'status' => 'Confirmed', 'priority' => 'Normal', 'assignee' => $developer]);
        $timed->update(['summary' => 'Standup age sorting unassigned', 'priority' => 'Critical']);
        Livewire::test(Desk::class, ['section' => 'tickets', 'queue' => 'standup', 'search' => 'Standup age sorting', 'includeReminded' => true])
            ->assertViewHas('queueTickets', fn ($rows) => $rows->pluck('id')->all() === [$tickets[1]->id, $timed->id]);
        $ageDay = '2026-12-10';
        app(Standups::class)->prepare($ageDay, [$tickets[1]->fresh(), $timed->fresh()], [$tickets[1]->id, $timed->id]);
        $this->assertSame($timed->id, app(Standups::class)->data($ageDay)['items']->last()->ticket_id);
        $this->assertStringNotContainsString('## Owner needed', app(Standups::class)->agenda($ageDay));
        $timed->update(['activities' => [$entry('2026-11-13 10:00')]]);
        $this->assertTrue(app(Standups::class)->data($ageDay)['items']->contains('ticket_id', $timed->id), 'An explicit discussion stays selected when automatic eligibility changes.');
        $this->assertDatabaseHas('standup_items', ['ticket_id' => $timed->id, 'outcome' => 'pending']);
        $timed->update(['status' => 'Confirmed', 'priority' => 'Normal']);
        $this->assertTrue(app(Standups::class)->data($ageDay)['items']->contains('ticket_id', $timed->id), 'An explicit discussion stays selected when automatic eligibility changes.');
        $ageMeetingId = DB::table('standup_meetings')->where('day', $ageDay)->value('id');
        DB::table('standup_meetings')->where('id', $ageMeetingId)->delete();
        DB::table('action_events')->where('event_key', 'like', 'standup-prepare:'.$ageMeetingId.':%')->delete();
        $tickets[1]->update($originalAgeTickets[0]);
        $timed->update($originalAgeTickets[1]);
        $this->travelTo($clock);
        foreach ([1, 2, 10] as $number) {
            $candidate = $tickets[$number];
            $original = $candidate->only(['tags', 'status', 'activities', 'comments', 'source_created_at', 'source_updated_at']);
            if ($number === 10) {
                $candidate->update(['tags' => [], 'status' => 'Being handled']);
            } elseif ($number === 2) {
                $candidate->update(['status' => 'Confirmed', 'activities' => $tickets[1]->activities]);
            }
            foreach ([$developer, $candidate->reporter, ['id' => 'colleague', 'fullName' => 'Another colleague']] as $author) {
                $candidate->update(['comments' => [['id' => 'recent', 'text' => 'An update has been provided.', 'created' => now()->subDay()->getTimestampMs(), 'author' => $author]]]);
                $this->assertFalse(Ticket::whereKey($candidate->id)->standup()->exists(), 'A recent reply must exclude every stand-up category, regardless of author.');
            }
            $oldReply = ['id' => 'boundary', 'text' => 'Earlier update.', 'created' => now()->subDays(3)->getTimestampMs(), 'author' => $developer];
            $candidate->update(['comments' => [$oldReply], 'source_updated_at' => now()]);
            $this->assertTrue(Ticket::whereKey($candidate->id)->standup()->exists(), 'The exact three-day boundary is eligible; a field update is not a reply.');
            $candidate->update(['comments' => [array_replace($oldReply, ['created' => now()->subDays(3)->addMinute()->getTimestampMs()])]]);
            $this->assertFalse(Ticket::whereKey($candidate->id)->standup()->exists());
            $candidate->update(['comments' => [$oldReply, ['id' => 'deleted-recent', 'created' => now()->getTimestampMs(), 'text' => 'Removed', 'deleted' => true]]]);
            $this->assertTrue(Ticket::whereKey($candidate->id)->standup()->exists());
            $candidate->update(['comments' => [], 'source_created_at' => now()->subDays(4)]);
            $this->assertTrue(Ticket::whereKey($candidate->id)->standup()->exists());
            $candidate->update(['source_created_at' => now()->subDay()]);
            $this->assertFalse(Ticket::whereKey($candidate->id)->standup()->exists());
            $candidate->update($original);
        }
        Workspace::put('standup_view', $standupSettings);
        $discussion = $tickets[1];
        $originalDiscussion = $discussion->only(['status', 'comments', 'resolved', 'version', 'next_actor', 'action_evidence', 'action_version']);
        foreach ([
            ['Waiting for review', $discussion->reporter, 'The error is still there after reimport.', 'feedback'],
            ['Waiting for review', ['id' => 'other-account', 'fullName' => 'Another colleague'], 'What exactly am I supposed to review here?', 'clarify'],
            ['Confirmed', $developer, "[Automatic Message] Changes were requested in the PR review.\n\nRequested changes:\n\n> **1. Missing attachment check**", 'changes'],
            ['IT verification', $developer, "[Automatic Message] The PR review requests changes.\n\nRequested changes:\n\n> **1. Missing attachment check**", 'changes'],
            ['Confirmed', $developer, str_repeat('Background context. ', 20).'Following our call, we agreed to simplify the scope.', 'scope'],
            ['Examination_02', $developer, 'Following our call, we agreed to simplify the scope.', 'scope'],
        ] as [$status, $author, $text, $signal]) {
            $discussion->update(['status' => $status, 'next_actor' => 'Developer', 'action_evidence' => 'Agree the remaining developer scope.', 'action_version' => $discussion->version, 'resolved' => false, 'comments' => [['id' => 'discussion', 'created' => (str_starts_with($text, '[Automatic Message]') ? now()->subDays(4) : now())->getTimestampMs(), 'text' => $text, 'author' => $author]]]);
            $this->assertSame($status !== 'Waiting for review', Ticket::whereKey($discussion->id)->standup()->exists());
            $projected = Ticket::whereKey($discussion->id)->select('tickets.*')->selectRaw(Ticket::standupSignalSql().' as standup_signal')->first();
            $projected->comments = array_map(fn ($reply) => array_replace($reply, ['text' => substr($reply['text'], 0, 280)]), $projected->comments);
            $this->assertSame($signal, $discussion->fresh()->standupHint()['signal']);
            $this->assertSame($signal, $projected->standupHint()['signal']);
            $this->assertNotEmpty($discussion->fresh()->standupHint()['why']);
            $discussionDay = now()->addDays(15)->toDateString();
            app(Standups::class)->prepare($discussionDay, [$discussion->fresh()], [$discussion->id]);
            $this->assertSame($status !== 'Waiting for review', app(Standups::class)->data($discussionDay)['items']->contains('ticket_id', $discussion->id));
        }
        $discussion->update(['status' => 'IT verification', 'comments' => [['id' => 'status-reply', 'created' => now()->getTimestampMs(), 'text' => 'I am setting this ticket back in Waiting for review since the changes still need work. The PR review requests changes.', 'author' => $developer]]]);
        $hint = $discussion->fresh()->standupHint();
        $this->assertTrue($hint['mismatch']);
        $this->assertStringContainsString('IT verification', $hint['attention']);
        $this->assertStringContainsString('Waiting for review', $hint['attention']);
        $this->assertStringContainsString('Agree the actual next step and its owner', $hint['why']);
        $savedHint = app(Standups::class)->data($discussionDay)['items']->firstWhere('ticket_id', $discussion->id)->discussion;
        $this->assertSame($hint['attention'], $savedHint['attention']);
        $agenda = app(Standups::class)->agenda($discussionDay);
        $this->assertStringContainsString('Why discuss with devs', $agenda);
        $this->assertStringContainsString($hint['attention'], $agenda);
        $this->assertStringContainsString('I am setting this ticket back in Waiting for review', $agenda);
        $pickup = new Ticket(['status' => 'Confirmed', 'assignee' => $developer, 'comments' => [['id' => 'pickup', 'created' => now()->getTimestampMs(), 'text' => 'I am moving this ticket to Being handled.', 'author' => $developer]]]);
        $this->assertFalse($pickup->standupHint()['mismatch'], 'Confirmed to Being handled is normal developer pickup, not an inconsistency.');
        foreach (['IT verification' => 'Being handled', 'Being handled' => 'IT verification'] as $current => $mentioned) {
            $progress = new Ticket(['status' => $current, 'assignee' => $developer, 'comments' => [['id' => 'internal-review', 'created' => now()->getTimestampMs(), 'text' => "I am moving this ticket to $mentioned.", 'author' => $developer]]]);
            $this->assertFalse($progress->standupHint()['mismatch'], 'Developer work moving to internal verification is normal progress, including an older developer-work reply.');
            $progress->comments = [array_replace($progress->comments[0], ['text' => "I am moving this ticket to $mentioned. The PR review requests changes."])];
            $this->assertFalse($progress->standupHint()['mismatch']);
            $this->assertSame('changes', $progress->standupHint()['signal'], 'A real review problem remains visible independently of normal progress.');
        }
        foreach (['We should move this ticket to Being handled.', 'I am not setting this ticket to Being handled.', 'Earlier I moved this ticket to Being handled, but it is now in IT verification.', 'I am moving this ticket to IT verification.'] as $text) {
            $discussion->comments = [['id' => 'no-mismatch', 'created' => now()->getTimestampMs(), 'text' => $text, 'author' => $developer]];
            $this->assertFalse($discussion->standupHint()['mismatch']);
        }
        $discussion->update(['status' => 'Waiting for review', 'comments' => [['id' => 'routine', 'created' => now()->getTimestampMs(), 'text' => 'Thank you. I will test this tomorrow.', 'author' => $discussion->reporter]]]);
        $this->assertFalse(Ticket::whereKey($discussion->id)->standup()->exists());
        $this->assertFalse(app(Standups::class)->data($discussionDay)['items']->contains('ticket_id', $discussion->id), 'Reporter ownership overrides explicit selection without deleting saved history.');
        $this->assertDatabaseHas('standup_items', ['ticket_id' => $discussion->id, 'outcome' => 'pending']);
        DB::table('standup_meetings')->where('day', $discussionDay)->delete();
        app(Standups::class)->prepare($discussionDay, [$discussion->fresh()], [$discussion->id]);
        $this->assertFalse(app(Standups::class)->data($discussionDay)['items']->contains('ticket_id', $discussion->id));
        $discussion->update(['status' => 'Examination', 'next_actor' => 'Developer', 'action_evidence' => 'Agree the remaining developer scope.', 'action_version' => $discussion->version]);
        app(Standups::class)->prepare($discussionDay, [$discussion->fresh()], [$discussion->id]);
        $explicitItem = app(Standups::class)->data($discussionDay)['items']->firstWhere('ticket_id', $discussion->id);
        $this->assertNotNull($explicitItem);
        $this->assertTrue(json_decode($explicitItem->source, true)['explicit']);
        $this->assertStringContainsString('What needs a decision', $explicitItem->question);
        DB::table('standup_items')->where('id', $explicitItem->id)->update(['owner' => 'Business decision owner', 'topic_key' => 'review:business-decision']);
        app(Standups::class)->prepare($discussionDay, [$discussion->fresh()], [$discussion->id]);
        $this->assertSame(1, app(Standups::class)->data($discussionDay)['items']->where('ticket_id', $discussion->id)->count());
        $this->assertSame('Business decision owner', app(Standups::class)->data($discussionDay)['items']->firstWhere('ticket_id', $discussion->id)->owner);
        $carryDay = now()->addDays(16)->toDateString();
        app(Standups::class)->prepare($carryDay, [$discussion->fresh()]);
        $this->assertSame(1, app(Standups::class)->data($carryDay)['items']->where('ticket_id', $discussion->id)->count());
        $this->assertSame('Business decision owner', app(Standups::class)->data($carryDay)['items']->firstWhere('ticket_id', $discussion->id)->owner);
        $carriedItem = app(Standups::class)->data($carryDay)['items']->firstWhere('ticket_id', $discussion->id);
        DB::table('standup_items')->where('id', $carriedItem->id)->update(['outcome' => 'done']);
        $discussion->update(['version' => 'discussion-new-version']);
        app(Standups::class)->prepare($carryDay, [$discussion->fresh()], [$discussion->id]);
        $this->assertFalse(app(Standups::class)->data($carryDay)['items']->contains('ticket_id', $discussion->id), 'A changed source requires renewed developer-ownership evidence for triage.');
        $discussion->update(['action_version' => $discussion->version]);
        app(Standups::class)->prepare($carryDay, [$discussion->fresh()], [$discussion->id]);
        $this->assertSame('pending', app(Standups::class)->data($carryDay)['items']->firstWhere('ticket_id', $discussion->id)->outcome);
        $discussion->update(['resolved' => true]);
        $this->assertFalse(app(Standups::class)->data($carryDay)['items']->contains('ticket_id', $discussion->id));
        $discussion->update(['resolved' => false]);
        DB::table('standup_meetings')->where('day', $carryDay)->delete();
        $discussion->update(['status' => 'Waiting for review']);
        $accepted = ['id' => 'accepted', 'created' => now()->getTimestampMs(), 'text' => 'Everything works. You can close this ticket.', 'author' => $discussion->reporter];
        $release = ['id' => 'release', 'created' => now()->addMinute()->getTimestampMs(), 'text' => '[Automatic Message] The requested changes have been released.', 'author' => $developer];
        $discussion->update(['comments' => [$accepted, $release]]);
        $this->assertTrue(Ticket::whereKey($discussion->id)->closureCandidates()->exists());
        $this->assertFalse(Ticket::whereKey($discussion->id)->standup()->exists());
        $discussion->update(['comments' => [$accepted, array_replace($release, ['text' => "[Automatic Message] Changes were requested in the PR review.\n\nRequested changes:\n\n> **1. Missing attachment check**"])]]);
        $this->assertFalse(Ticket::whereKey($discussion->id)->closureCandidates()->exists());
        $this->assertFalse(Ticket::whereKey($discussion->id)->standup()->exists(), 'A new PR request prevents a closure shortcut but does not change reporter ownership.');
        $discussion->update(['resolved' => true]);
        $this->assertFalse(Ticket::whereKey($discussion->id)->standup()->exists());
        DB::table('standup_meetings')->where('day', $discussionDay)->delete();
        $discussion->update($originalDiscussion);
        $tickets[10]->update(['tags' => [], 'status' => 'Being handled']);
        $desk->call('$refresh')->assertViewHas('queueTickets', fn ($rows) => $rows->count() === 9);
        $desk->call('prepareStandup')->call('buildStandupAgenda');
        $this->assertTrue($desk->viewData('meetingData')['items']->isEmpty(), 'Preparing and copying suggestions does not select any ticket.');
        $selectedIds = $desk->viewData('queueTickets')->pluck('id')->all();
        $desk->set('standupExtraTicketIds', $selectedIds)->call('prepareStandup')->call('buildStandupAgenda')->call('buildStandupAgenda');
        $this->assertMatchesRegularExpression('/No reply for \d+ days\. Last reply by [^.]+\./', $desk->get('standupAgenda'));
        $this->assertStringContainsString('Who will complete the peer review', $desk->get('standupAgenda'));
        $this->assertStringContainsString('## @Synthetic Developer', $desk->get('standupAgenda'));
        $this->assertStringStartsWith("# Daily Dev Meeting — Ticket Follow-up Summary\n\n", $desk->get('standupAgenda'));
        $this->assertStringContainsString("**Last reply:** Synthetic Developer · 05 Nov 2026, 09:00 Kigali  \nhttps://bildaudigital.youtrack.cloud/issue/REQ-1", $desk->get('standupAgenda'));
        $this->assertStringContainsString("**Ask:** Who will complete the peer review, what remains to check, and when can it finish?  \n", $desk->get('standupAgenda'));
        $this->assertStringNotContainsString('- **REQ-', $desk->get('standupAgenda'));
        $this->assertStringContainsString('REQ-10', $desk->get('standupAgenda'));
        $this->assertSame(2, DB::table('action_events')->where('action', 'Prepared stand-up agenda')->count());
        $desk->set('standupTagIds', ['7-46'])->call('saveStandupFilters')->assertViewHas('queueTickets', fn ($rows) => $rows->count() === 0)
            ->set('standupIncludeDevelopment', true)->call('saveStandupFilters')->assertViewHas('queueTickets', fn ($rows) => $rows->count() === 0);
        $this->assertTrue(Workspace::preference('standup_view')['include_development']);
        $tickets[10]->update(['comments' => [], 'assignee' => null]);
        Livewire::test(Desk::class, ['section' => 'tickets'])->set('includeReminded', true)->set('filters', ['lastReplyRole' => ['include' => ['none']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 1)
            ->set('filters', ['lastReplyRole' => ['exclude' => ['reporter']]])->assertViewHas('queueTickets', fn ($rows) => $rows->total() === 8);

        $extra = [];
        foreach (range(11, 31) as $number) {
            $attributes = $tickets[2]->getAttributes();
            unset($attributes['id']);
            $attributes['remote_id'] = '2-'.$number;
            $attributes['identifier'] = 'REQ-'.$number;
            $payload = $tickets[2]->payload;
            $payload['id'] = $attributes['remote_id'];
            $payload['idReadable'] = $attributes['identifier'];
            $attributes['payload'] = json_encode($payload);
            $attributes['version'] = YouTrack::version($payload);
            $extra[] = $attributes;
        }
        $review = $tickets[2]->comments;
        $review[0]['text'] = '[Requested changes](https://example.test/'.str_repeat('segment/', 40).') include the attachment check.';
        $extra[array_key_last($extra)]['comments'] = json_encode($review);
        Ticket::insert($extra);
        $grouped = Livewire::test(Desk::class, ['section' => 'dashboard'])->set('includeReminded', true)->set('queue', 'standup')->set('standupTagIds', []);
        $grouped->assertSee('Requested changes include the attachment check.')->assertViewHas('queueTickets', function ($rows) {
            $this->assertInstanceOf(Collection::class, $rows);
            $this->assertTrue($rows->contains('identifier', 'REQ-31'));
            $this->assertGreaterThan(8, $rows->groupBy(fn ($ticket) => $ticket->assignee['id'] ?? 'unassigned')->map->count()->max());
            foreach ($rows as $ticket) {
                $this->assertArrayNotHasKey('payload', $ticket->getAttributes());
                $this->assertArrayNotHasKey('description', $ticket->getAttributes());
                $this->assertSame($ticket->fresh()->reporter, $ticket->reporter);
                $this->assertNotNull($ticket->source_updated_at);
                $this->assertNotNull($ticket->synced_at);
                $this->assertLessThanOrEqual(1, count($ticket->comments));
                $this->assertSame($ticket->fresh()->standupHint()['last']['author'] ?? null, $ticket->standupHint()['last']['author'] ?? null);
                $this->assertSame($ticket->fresh()->standupHint()['last']['created'] ?? null, $ticket->standupHint()['last']['created'] ?? null);
            }

            return true;
        })->assertDontSee('desk-pagination')->set('filters', ['status' => ['include' => ['IT verification']]])
            ->assertViewHas('queueTickets', fn ($rows) => $rows->isNotEmpty() && $rows->every(fn ($ticket) => $ticket->status === 'IT verification'));

        $desk->call('$refresh')->set('standupExtraTicketIds', $desk->viewData('queueTickets')->pluck('id')->all())->call('prepareStandup')->call('buildStandupAgenda')->assertViewHas('queueTickets', fn ($rows) => $rows->count() === 0);
        $this->assertStringContainsString('REQ-31', $desk->get('standupAgenda'));
        $this->assertSame(3, DB::table('action_events')->where('action', 'Prepared stand-up agenda')->count());
        $tickets[2]->update(['assignee' => null, 'comments' => [], 'priority' => 'Major']);
        $tickets[4]->update(['assignee' => ['id' => 'dev-login', 'login' => 'developer.login', 'fullName' => '   ']]);
        $desk->call('buildStandupAgenda');
        $this->assertStringNotContainsString('## Owner needed — assign a developer before the meeting', $desk->get('standupAgenda'));
        $this->assertStringNotContainsString('REQ-2 ·', $desk->get('standupAgenda'));
        $this->assertStringNotContainsString('developer.login', $desk->get('standupAgenda'));
        $desk->set('standupGroup', 'agents');
        $desk->assertViewHas('standupOwners', fn ($owners) => $owners->contains('developer.login') && ! $owners->contains(fn ($owner) => trim($owner) === ''));
        $desk->assertViewHas('standupItems', fn ($items) => $items->contains('ticket_id', $tickets[4]->id));
        $desk->set('standupGroup', 'developers')->assertViewHas('standupItems', fn ($items) => ! $items->contains('ticket_id', $tickets[4]->id));
        $decision = $tickets[10];
        $decision->update(['status' => 'Examination_02', 'next_actor' => 'Developer', 'action_evidence' => 'Agree which developer work remains after the local checks.', 'action_version' => $decision->version, 'assignee' => ['id' => '1-2', 'fullName' => 'Synthetic Developer'], 'tags' => [], 'source_created_at' => now()->subDays(10), 'comments' => []]);
        $this->assertContains('Examination_02', Ticket::decisionStatuses('Examination'));
        $this->assertNotContains('On Hold', Ticket::decisionStatuses('Examination'));
        Workspace::put('standup_view', ['tags' => [], 'include_development' => false, 'include_examination' => true, 'quiet_days' => 3]);
        $passed = QaReport::create(['ticket_id' => $decision->id, 'mode' => 'acceptance', 'verdict' => 'Local Pass', 'report' => ['provenance' => 'Synthetic prior runtime finding']]);
        $this->assertSame('reviewed', $decision->fresh()->load('latestFinding')->standupHint()['kind']);
        Livewire::test(Desk::class, ['section' => 'tickets'])->call('openStandup')->set('search', $decision->summary)->assertSee($decision->summary);
        $unverified = QaReport::create(['ticket_id' => $decision->id, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => ['callback_hash' => 'synthetic-unstructured-result']]);
        $this->assertSame('examination', $decision->fresh()->load('latestFinding')->standupHint()['kind']);
        QaReport::whereIn('id', [$passed->id, $unverified->id])->delete();
        $standup = Livewire::test(Desk::class, ['section' => 'tickets'])->call('openStandup')->set('search', $decision->summary)->assertSee($decision->summary);
        $standup->set('standupQuietDays', 0)->call('saveStandupFilters')->assertHasErrors('standupQuietDays')
            ->set('standupQuietDays', 3)->call('saveStandupFilters')->assertHasNoErrors();
        $standup->call('deferStandup', $decision->id, true)->assertViewHas('queueTickets', fn ($rows) => ! $rows->contains('id', $decision->id))->assertSee('Hidden for today');
        $this->assertSame(now()->timezone('Africa/Kigali')->addDay()->setTime(9, 0)->toIso8601String(), Workspace::preference('standup_deferred')[$decision->id]['remind_at']);
        $standup->set('standupDay', now()->timezone('Africa/Kigali')->addDay()->toDateString())
            ->assertViewHas('queueTickets', fn ($rows) => $rows->contains('id', $decision->id))
            ->set('standupDay', now()->timezone('Africa/Kigali')->toDateString())
            ->assertViewHas('queueTickets', fn ($rows) => ! $rows->contains('id', $decision->id));
        $standup->call('restoreStandup', $decision->id)->assertSee($decision->summary);
        $standup->call('deferStandup', $decision->id, true);
        $this->travelTo(now()->timezone('Africa/Kigali')->addDay()->setTime(0, 1));
        $standup->call('$refresh')->assertSee($decision->summary)->assertViewHas('standupDue', fn ($rows) => $rows->isEmpty());
        $this->travelTo(now()->timezone('Africa/Kigali')->setTime(9, 1));
        $standup->call('$refresh')->assertSee($decision->summary)->assertViewHas('standupDue', fn ($rows) => $rows->contains('id', $decision->id));
        $standup->call('openStandupReminder', $decision->id)->assertDispatched('desk-workspace-open');
        $this->assertNull(Workspace::preference('standup_deferred')[$decision->id]['remind_at']);
        $this->travelBack();
        $decision->update(['status' => 'On Hold_02', 'action_version' => 'older-source']);
        $this->assertContains('On Hold_02', Ticket::decisionStatuses());
        $this->assertFalse(Ticket::whereKey($decision->id)->standup()->exists());
        Workspace::put('standup_view', ['tags' => ['7-46'], 'include_development' => true]);
        $this->travelTo(Carbon::parse('2026-11-10 07:00 UTC'));
        $meeting = Livewire::test(Desk::class)->call('openStandup')->call('prepareStandup');
        $meeting->call('openAssistant', 'standup')->assertSet('assistantPurpose', 'standup');
        $this->assertNotEmpty($meeting->get('assistantContext')['topics']);
        $this->assertLessThanOrEqual(10, count($meeting->get('assistantContext')['topics']));
        $meeting->call('closeAssistant');
        $initialMeetingItems = DB::table('standup_items')->count();
        $meeting->call('prepareStandup');
        $this->assertSame($initialMeetingItems, DB::table('standup_items')->count());
        $savedTicket = Ticket::findOrFail(DB::table('standup_items')->whereNotNull('ticket_id')->value('ticket_id'));
        $savedStatus = $savedTicket->status;
        $savedLink = $savedTicket->sourceUrl()."\n";
        $meeting->call('buildStandupAgenda');
        $this->assertStringContainsString($savedLink, $meeting->get('standupAgenda'));
        $savedTopicId = DB::table('standup_items')->where('topic_key', 'ticket:'.$savedTicket->id)->where('meeting_id', DB::table('standup_meetings')->where('day', '2026-11-10')->value('id'))->value('id');
        $meeting->set('standupAnalyzeIds', [$savedTopicId]);
        $meeting->call('deferStandup', $savedTicket->id)->assertViewHas('meetingData', fn ($data) => ! $data['items']->contains('ticket_id', $savedTicket->id));
        $meeting->assertSet('standupAnalyzeIds', []);
        try {
            app(Standups::class)->context('2026-11-10', [$savedTopicId]);
            $this->fail('Hidden topics must not enter a new AI review.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        $this->assertStringNotContainsString($savedLink, $meeting->get('standupAgenda'));
        app(Standups::class)->prepare('2026-11-11', []);
        $this->assertTrue(app(Standups::class)->data('2026-11-11')['items']->contains('ticket_id', $savedTicket->id), 'Hiding today does not hide tomorrow.');
        $reopenedMeeting = Livewire::test(Desk::class, ['queue' => 'standup']);
        $this->assertStringNotContainsString($savedLink, $reopenedMeeting->get('standupAgenda'));
        $meeting->call('restoreStandup', $savedTicket->id);
        $this->assertStringContainsString($savedLink, $meeting->get('standupAgenda'));
        $savedTicket->update(['status' => 'Waiting for review']);
        DB::table('standup_items')->where('id', $savedTopicId)->update(['source' => DB::raw("json_set(source,'$.explicit',json('false'))")]);
        try {
            $meeting->instance()->markStandupShared();
            $this->fail('A changed agenda must be reviewed before sharing is recorded.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertDatabaseHas('standup_meetings', ['day' => '2026-11-10', 'shared_at' => null]);
        DB::table('standup_items')->where('id', $savedTopicId)->update(['discussed_at' => now()]);
        $this->assertTrue(app(Standups::class)->data('2026-11-10')['stats']->isEmpty(), 'Reporter work is not pending developer work.');
        DB::table('standup_items')->where('id', $savedTopicId)->update(['outcome' => 'done']);
        $this->assertSame(1, (int) app(Standups::class)->data('2026-11-10')['stats']->sum('completed'), 'Completed discussions remain recorded after handoff to the reporter.');
        DB::table('standup_items')->where('id', $savedTopicId)->update(['discussed_at' => null, 'outcome' => 'pending']);
        $meeting->call('$refresh')->assertViewHas('meetingData', fn ($data) => ! $data['items']->contains('ticket_id', $savedTicket->id))
            ->assertViewHas('standupExtraOptions', fn ($rows) => ! $rows->contains('id', $savedTicket->id));
        $this->assertStringNotContainsString($savedLink, $meeting->get('standupAgenda'));
        Livewire::test(Desk::class, ['section' => 'tickets', 'queue' => 'reporter', 'includeReminded' => true])->assertViewHas('queueTickets', fn ($rows) => $rows->contains('id', $savedTicket->id));
        $meeting->set('standupExtraTicketIds', [$savedTicket->id])->call('prepareStandup')->assertViewHas('meetingData', fn ($data) => ! $data['items']->contains('ticket_id', $savedTicket->id));
        $this->assertDatabaseHas('standup_items', ['topic_key' => 'ticket:'.$savedTicket->id]);
        app(Standups::class)->prepare('2026-11-11', []);
        $this->assertFalse(app(Standups::class)->data('2026-11-11')['items']->contains('ticket_id', $savedTicket->id));
        $savedTicket->update(['status' => null]);
        app(Standups::class)->prepare('2026-11-12', []);
        $this->assertFalse(app(Standups::class)->data('2026-11-12')['items']->contains('ticket_id', $savedTicket->id), 'Unknown ownership stays outside the active meeting without erasing its saved topic.');
        $savedTicket->update(['status' => $savedStatus]);
        $meeting->set('standupExtraTicketIds', []);
        $meeting->call('openStandupDecision')->set('standupTitle', 'Prepare the shared test account')->set('standupOwner', 'Fred Shema')->set('standupQuestion', 'Who can prepare the shared test account?')->set('standupDecision', 'Developer will prepare the account.')->set('standupDueAt', '2026-11-11')->call('saveStandupDecision', false)->assertHasNoErrors();
        $topic = DB::table('standup_items')->where('title', 'Prepare the shared test account')->first();
        $this->assertNull($topic->discussed_at, 'Adding a topic does not claim a discussion.');
        $this->assertDatabaseHas('personal_reminders', ['origin_key' => 'standup-topic:'.$topic->topic_key, 'status' => 'open']);
        $meeting->call('openStandupDecision', $topic->id)->set('standupOutcome', 'blocked')->call('saveStandupDecision')->assertHasNoErrors();
        $meeting->call('openStandupDecision', $topic->id)->call('saveStandupDecision')->assertHasNoErrors();
        $this->assertSame(1, app(Standups::class)->data('2026-11-10')['history'][$topic->topic_key]->discussions);
        $meeting->call('buildStandupAgenda')->set('standupShareAt', '08:30')->set('standupShareDaily', true)->call('remindStandupSharing')->call('markStandupShared');
        $this->assertDatabaseHas('personal_reminders', ['origin_key' => 'standup-share:2026-11-10', 'status' => 'completed']);
        $shared = DB::table('standup_meetings')->where('day', '2026-11-10')->first();
        $this->assertNotNull($shared->shared_at);
        $this->assertSame(hash('sha256', $shared->agenda), $shared->shared_hash);
        app(Standups::class)->ensureSharingReminder();
        $this->assertSame(1, PersonalReminder::where('origin_key', 'standup-share:2026-11-10')->count());
        $this->travelTo(Carbon::parse('2026-11-11 07:00 UTC'));
        app(Standups::class)->ensureSharingReminder();
        $this->assertDatabaseHas('personal_reminders', ['origin_key' => 'standup-share:2026-11-11', 'status' => 'open']);
        $tomorrow = Livewire::test(Desk::class)->call('openStandup')->call('prepareStandup');
        $carried = DB::table('standup_items')->where('topic_key', $topic->topic_key)->latest('id')->first();
        $this->assertNotSame($topic->id, $carried->id);
        $this->assertSame('blocked', $carried->outcome);
        $this->assertSame($topic->decision, $carried->decision);
        $tomorrow->call('openStandupDecision', $carried->id)->set('standupDueAt', '2026-11-12')->call('saveStandupDecision');
        $this->assertSame(2, app(Standups::class)->data('2026-11-11')['history'][$topic->topic_key]->discussions);
        $tomorrow->call('openStandupDecision', $carried->id)->set('standupOutcome', 'done')->set('standupDecision', 'The shared account is ready.')->call('saveStandupDecision');
        $this->assertDatabaseHas('personal_reminders', ['origin_key' => 'standup-topic:'.$topic->topic_key, 'status' => 'completed']);
        $this->assertTrue(app(Standups::class)->data('2026-11-11')['stats']->contains(fn ($stat) => $stat->owner === 'Fred Shema' && $stat->completed >= 1));
        app(Standups::class)->prepare('2026-11-12', []);
        $futureMeeting = DB::table('standup_meetings')->where('day', '2026-11-12')->value('id');
        $this->assertFalse(DB::table('standup_items')->where('meeting_id', $futureMeeting)->where('topic_key', $topic->topic_key)->exists(), 'Completed topics do not carry forward.');
        $aiItem = DB::table('standup_items')->where('meeting_id', $shared->id)->whereNotNull('ticket_id')->first();
        $context = app(Standups::class)->context('2026-11-10', [$aiItem->id]);
        $ai = app(AiReviews::class)->prepareAssistance('standup', $context, 'codex', 'Find inconsistencies and helpful meeting questions.');
        $this->assertSame($ai->id, app(AiReviews::class)->prepareAssistance('standup', $context, 'codex', 'Find inconsistencies and helpful meeting questions.')->id);
        $answer = ['summary' => 'Review the developer next step.', 'content' => '# Daily Dev Meeting — Ticket Follow-up Summary\n\nReview the next step.', 'filters' => [], 'parts' => [['title' => $context['topics'][0]['key'], 'content' => 'What is the next step and who owns it?', 'quote' => $context['topics'][0]['question']]]];
        $badReview = app(AiReviews::class)->prepareAssistance('standup', $context, 'codex', 'Check an unsupported suggestion');
        try {
            app(AiReviews::class)->receive($badReview, [...$answer, 'parts' => [[...$answer['parts'][0], 'quote' => 'This unsupported quote is absent from all evidence.']]]);
            $this->fail('Unsupported stand-up evidence must be refused.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        $this->assertSame('prepared', $badReview->fresh()->state);
        Integration::updateOrCreate(['name' => 'openai'], ['secrets' => ['api_key' => 'synthetic-standup-key'], 'settings' => ['model' => 'synthetic-standup-model', 'compatible_models' => ['synthetic-standup-model']]]);
        $apiReview = app(AiReviews::class)->prepareAssistance('standup', $context, 'openai', 'Prepare an API meeting review');
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($answer)]]]]])]);
        app(AiReviews::class)->analyzeAssistance($apiReview, 'synthetic-standup-key');
        $this->assertSame('ready', $apiReview->fresh()->state);
        $this->assertSame('synthetic-standup-model', $apiReview->input['model']);
        app(AiReviews::class)->receive($ai, $answer);
        $this->assertSame('ready', $ai->fresh()->state);
        app(Standups::class)->apply($context, $answer);
        $this->assertDatabaseHas('standup_items', ['id' => $aiItem->id, 'question' => 'What is the next step and who owns it?']);
        $this->assertStringContainsString('Prepare the shared test account', DB::table('standup_meetings')->where('day', '2026-11-10')->value('agenda'));
        Ticket::whereKey($aiItem->ticket_id)->update(['version' => str_repeat('z', 64)]);
        try {
            app(Standups::class)->apply($context, $answer);
            $this->fail('Changed sources must prevent stale AI application.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->travelTo(Carbon::parse('2026-11-14 07:00 UTC'));
        app(Standups::class)->ensureSharingReminder();
        $this->assertFalse(PersonalReminder::where('origin_key', 'standup-share:2026-11-14')->exists());
        Workspace::put('standup_sharing', ['enabled' => false, 'time' => '08:30']);
        $this->travelTo(Carbon::parse('2026-11-16 07:00 UTC'));
        app(Standups::class)->ensureSharingReminder();
        $this->assertFalse(PersonalReminder::where('origin_key', 'standup-share:2026-11-16')->exists());
        $this->travelTo(Carbon::parse('2026-11-10 07:00 UTC'));
        Workspace::put('standup_view', ['tags' => [], 'include_development' => true, 'include_examination' => true, 'quiet_days' => 3]);
        $currentDay = '2026-11-10';
        $attention = $tickets[3];
        $attention->update(['status' => 'Confirmed', 'resolved' => false, 'priority_review' => false, 'comments' => [['created' => now()->subHour()->getTimestampMs(), 'text' => 'Working on this.', 'author' => $developer]]]);
        $this->assertFalse(Ticket::whereKey($attention->id)->standup()->exists(), 'Healthy recent developer work is not an automatic meeting topic.');
        $attention->update(['priority_review' => true]);
        $this->assertTrue(Ticket::whereKey($attention->id)->standup()->exists());
        $attention->update(['priority_review' => false]);
        $finding = QaReport::create(['ticket_id' => $attention->id, 'mode' => 'acceptance', 'verdict' => 'Local Fail', 'report' => ['source_version' => $attention->version]]);
        $this->assertTrue(Ticket::whereKey($attention->id)->standup()->exists(), 'A failed check on the current ticket version needs attention even with a recent reply.');
        $finding->update(['report' => ['source_version' => 'older-version']]);
        $this->assertFalse(Ticket::whereKey($attention->id)->standup()->exists(), 'An old failed check does not establish a current problem.');
        $attention->update(['assignee' => null]);
        $this->assertFalse(Ticket::whereKey($attention->id)->standup()->exists());
        $attention->update(['priority' => 'Major']);
        $this->assertFalse(Ticket::whereKey($attention->id)->standup()->exists());
        $attention->update(['priority' => 'Critical']);
        $this->assertTrue(Ticket::whereKey($attention->id)->standup()->exists());
        $attention->update(['resolved' => true]);
        $this->assertFalse(Ticket::whereKey($attention->id)->standup()->exists());
        $app = Livewire::test(Desk::class, ['queue' => 'standup']);
        $app->assertViewHas('meetingData', fn ($data) => ! $data['items']->contains('ticket_id', $attention->id));
        $this->assertStringNotContainsString($attention->sourceUrl()."\n", $app->get('standupAgenda'));
        $app->set('standupExtraTicketIds', [$attention->id])->call('prepareStandup');
        $this->assertFalse(app(Standups::class)->data($currentDay)['items']->contains('ticket_id', $attention->id));
        app(Standups::class)->prepare('2026-11-17', []);
        $this->assertFalse(app(Standups::class)->data('2026-11-17')['items']->contains('ticket_id', $attention->id));
        $closed = $tickets[4];
        $closed->update(['status' => 'Done', 'resolved' => false]);
        $this->assertFalse(app(Standups::class)->data($currentDay)['items']->contains('ticket_id', $closed->id), 'Terminal status is excluded even if a cached resolved flag is stale.');
        $closed->update(['status' => 'Confirmed', 'assignee' => $developer, 'comments' => []]);
        $completedTopic = DB::table('standup_items')->where('ticket_id', $closed->id)->where('meeting_id', $shared->id)->first();
        DB::table('standup_items')->where('id', $completedTopic->id)->update(['outcome' => 'done', 'source' => json_encode(['version' => $closed->version])]);
        $this->assertFalse(Ticket::whereKey($closed->id)->standup()->exists(), 'Completing a discussion suppresses the same source version.');
        $closed->update(['version' => str_repeat('n', 64)]);
        $this->assertFalse(Ticket::whereKey($closed->id)->standup()->exists(), 'A new version of a quiet backlog ticket needs a concrete reason for discussion.');
        $closed->update(['comments' => [['created' => now()->getTimestampMs(), 'author' => $developer, 'text' => 'I am blocked on the export contract.']]]);
        $this->assertTrue(Ticket::whereKey($closed->id)->standup()->exists(), 'A changed source can need a new discussion.');
        app(Standups::class)->prepare($currentDay, [$closed], [$closed->id]);
        $this->assertTrue(app(Standups::class)->data($currentDay)['items']->contains('ticket_id', $closed->id), 'Explicit refresh must reactivate changed completed work on the same day.');
        $dayEvents = app(Reports::class)->day($currentDay)['events'];
        $this->assertTrue($dayEvents->contains('action', 'Prepared stand-up meeting'));
        $this->assertTrue($dayEvents->contains('action', 'Recorded stand-up decision'));
        $app->call('openStandupDecision', null, 'Fred Shema')->assertSet('standupOwner', 'Fred Shema')
            ->set('standupTitle', 'Developer grouped topic')->set('standupQuestion', 'Agree the next step.')
            ->set('standupOwner', '  Fred   Shema ')->call('saveStandupDecision', false)->assertHasNoErrors();
        $this->assertStringContainsString('Developer grouped topic', $app->get('standupAgenda'));
        $app->assertViewHas('meetingData', fn ($data) => $data['items']->firstWhere('title', 'Developer grouped topic')->owner === 'Fred Shema');
        $copy = $app->get('standupAgenda');
        $app->call('recordStandupCopy', $copy)->call('recordStandupCopy', $copy);
        $this->assertSame(1, DB::table('action_events')->where('action', 'Copied stand-up agenda')->count());
        $this->travel(1)->days();
        $app->call('recordStandupCopy', $copy);
        $this->assertSame(2, DB::table('action_events')->where('action', 'Copied stand-up agenda')->count(), 'Copying for a past meeting on another day is still owner work today.');
        $this->travel(-1)->days();
        $ownerTopic = DB::table('standup_items')->where('title', 'Developer grouped topic')->first();
        $app->call('openStandupDecision', $ownerTopic->id)->set('standupDecision', 'Complete; nothing remains.')->set('standupOutcome', 'done')->call('saveStandupDecision')->assertHasNoErrors();
        $this->assertStringNotContainsString('Developer grouped topic', $app->get('standupAgenda'));
        $app->assertViewHas('meetingData', fn ($data) => ! $data['items']->contains('id', $ownerTopic->id));
        $this->assertDatabaseHas('standup_items', ['id' => $ownerTopic->id, 'outcome' => 'done']);
        $app->call('pauseStandupSharing')->call('remindStandupSharing')->call('restoreStandup', $tickets[2]->id);
        foreach (['Prepared stand-up meeting', 'Added stand-up topic', 'Recorded stand-up decision', 'Copied stand-up agenda', 'Set stand-up sharing reminder', 'Restored stand-up ticket', 'Saved stand-up selection'] as $action) {
            $this->assertTrue(DB::table('action_events')->where('action', $action)->exists(), $action.' must be recorded.');
        }
        foreach (['1-218' => 'Fred Shema', '1-4' => 'Yves Niyobuhungiro', '1-2' => 'Stanimir Stoyanov', '1-3' => 'Vainqueur Bihame'] as $id => $name) {
            $this->assertSame($name, Standups::developerName(['id' => $id, 'fullName' => $name]));
            $this->assertSame($name, Standups::developerName($name));
        }
        $this->assertSame('Stanimir Stoyanov', Standups::developerName('  Stan  '));
        $this->assertNull(Standups::developerName(['id' => '1-12', 'fullName' => 'Marcin Karczewski']));
        $this->assertNull(Standups::developerName('Martin'));
        $side = Livewire::test(Desk::class, ['queue' => 'standup', 'standupGroup' => 'agents'])
            ->call('openStandupDecision', null, 'Marcin Karczewski')->set('standupTitle', 'Separate agent follow-up')
            ->set('standupQuestion', 'Check the current business rule.')->set('standupDueAt', now()->addDay()->toDateString())
            ->call('saveStandupDecision', false)->assertHasNoErrors()->assertSet('standupGroup', 'agents');
        $agentTopic = DB::table('standup_items')->where('title', 'Separate agent follow-up')->first();
        $side->assertViewHas('standupItems', fn ($rows) => $rows->contains('id', $agentTopic->id));
        $this->assertStringNotContainsString('Separate agent follow-up', $side->get('standupAgenda'));
        $side->set('standupGroup', 'developers')->assertViewHas('standupItems', fn ($rows) => ! $rows->contains('id', $agentTopic->id));
        $this->assertDatabaseHas('standup_items', ['id' => $agentTopic->id, 'question' => 'Check the current business rule.']);
        try {
            app(Standups::class)->context($currentDay, [$agentTopic->id]);
            $this->fail('Agent topics cannot enter the developer meeting review.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $focus = $this->ticket($this->issue(36));
        $focus->update(['status' => 'Confirmed', 'priority' => 'Major', 'assignee' => $developer, 'summary' => 'Meeting focus ticket', 'comments' => [], 'activities' => [], 'source_created_at' => now()->subDays(10)]);
        foreach (['2026-10-01', '2026-10-02'] as $pastDay) {
            app(Standups::class)->prepare($pastDay, [$focus->fresh()], [$focus->id]);
            DB::table('standup_items')->where('ticket_id', $focus->id)->whereIn('meeting_id', DB::table('standup_meetings')->where('day', $pastDay)->select('id'))
                ->update(['discussed_at' => Carbon::parse($pastDay.' 09:00', 'Africa/Kigali')->utc(), 'decision' => 'Finish the import check.', 'outcome' => 'blocked', 'due_at' => '2026-10-03']);
        }
        $today = now()->timezone('Africa/Kigali')->toDateString();
        foreach (['pending' => true, 'overdue' => true, 'repeated' => true, 'blocker' => true, 'discussed' => true, 'ownership' => false, 'urgent' => false] as $state => $expected) {
            $this->assertSame($expected, Ticket::whereKey($focus->id)->meetingState([$state], $today)->exists(), 'Meeting state '.$state);
        }
        $focusDesk = Livewire::test(Desk::class)->call('openStandup')->call('prepareStandup')
            ->assertViewHas('standupShortcuts', fn ($shortcuts) => ($shortcuts['repeated']['count'] ?? 0) >= 1 && ($shortcuts['overdue']['count'] ?? 0) >= 1 && ! isset($shortcuts['ownership']))
            ->assertViewHas('standupItems', fn ($rows) => ($row = $rows->firstWhere('ticket_id', $focus->id)) && $row->overdue && $row->since_discussion['day'] === '2026-10-02' && ! $row->since_discussion['reply'] && $row->decision === 'Finish the import check.')
            ->assertViewHas('standupItems', fn ($rows) => $rows->whereNull('ticket_id')->isNotEmpty());
        $focusDesk->call('useStandupShortcut', 'repeated')->assertSet('filters', ['meeting' => ['include' => ['repeated']]])
            ->assertViewHas('standupItems', fn ($rows) => $rows->pluck('ticket_id')->all() === [$focus->id])
            ->assertViewHas('standupShortcuts', fn ($shortcuts) => $shortcuts['repeated']['active'])->assertViewHas('standupHiddenTopics', fn ($hidden) => $hidden > 0)
            ->call('useStandupShortcut', 'repeated')->assertSet('filters', [])
            ->set('filters', ['meeting' => ['exclude' => ['repeated']]])->assertViewHas('standupItems', fn ($rows) => ! $rows->contains('ticket_id', $focus->id))
            ->set('filters', [])->set('search', 'Meeting focus')->assertViewHas('standupItems', fn ($rows) => $rows->pluck('ticket_id')->all() === [$focus->id])
            ->set('search', 'Developer grouped')->assertViewHas('standupItems', fn ($rows) => $rows->isEmpty())->set('search', '');
        $focus->update(['comments' => [['id' => 'after-meeting', 'created' => now()->getTimestampMs(), 'text' => 'Import check finished.', 'author' => $developer]]]);
        $focusDesk->call('$refresh')->assertViewHas('standupItems', fn ($rows) => ($rows->firstWhere('ticket_id', $focus->id)->since_discussion['reply']['id'] ?? null) === 'after-meeting')
            ->assertSee('Since the discussion on')->assertDontSee('Ticket changed since preparation');
        $this->assertSame(2, DB::table('standup_items')->where('ticket_id', $focus->id)->whereNotNull('discussed_at')->count(), 'Opening and filtering the meeting records no discussion.');
        Livewire::test(Desk::class)->call('openTicket', $focus->id)
            ->assertViewHas('ticketMeeting', fn ($rows) => $rows->whereNotNull('discussed_at')->count() === 2 && $rows->first()->day === $today)
            ->assertSee('Discussed 2 times')->assertSee('Finish the import check.')->assertSee('Next check overdue')->assertSee('id%3A'.$focus->identifier, false);
        Livewire::test(Desk::class)->assertViewHas('meetingToday', fn ($card) => in_array($card['step'], ['Share', 'Re-share', 'Discuss'], true))
            ->assertSee('Dev meeting today')->assertSee('My follow-ups due');
        $this->assertSame(2, DB::table('standup_items')->where('ticket_id', $focus->id)->whereNotNull('discussed_at')->count(), 'Reading meeting context records no discussion.');
        $newIssue = $this->issue(32);
        $newIssue['comments'] = [['id' => 'name-comment', 'text' => 'Review the work', 'created' => now()->subDays(4)->getTimestampMs(), 'author' => ['id' => '1-2']]];
        $issues['REQ-32'] = $newIssue;
        $named = $this->ticket($newIssue);
        $sourceVersion = $named->version;
        Livewire::test(Desk::class)->call('openEmailReminder', $named->id)->set('manualToName', 'Verified Family Name')->set('manualVerified', true)->call('saveEmailReminder')->assertHasNoErrors();
        $this->assertSame('Verified Family Name', $named->fresh()->reporter['fullName']);
        $this->assertSame('Verified Family Name', $tickets[1]->fresh()->reporter['fullName']);
        $future = $this->ticket($this->issue(33));
        $this->assertSame('Verified Family Name', $future->reporter['fullName']);
        Livewire::test(Desk::class, ['section' => 'tickets'])->assertViewHas('filterOptions', fn ($options) => collect($options['reporter']['values'])->where('id', '1-1')->pluck('name')->all() === ['Verified Family Name']);
        $this->assertSame('Synthetic Reporter', $future->payload['reporter']['fullName']);
        $this->assertSame('reporter@example.test', $future->reporter['email']);
        $this->assertSame($sourceVersion, $named->fresh()->version);
        $this->assertSame('Synthetic Reporter', $rule->fresh()->recipient_name, 'Historical sent emails retain their recorded recipient.');
        $this->assertTrue($service->previewBulk([$named->id], 'reporter', 3, $template)[$named->id]['eligible']);
        $foreignIssue = $this->issue(34);
        $foreignIssue['reporter']['id'] = 'different-person';
        $foreign = $this->ticket($foreignIssue);
        $this->assertSame('Synthetic Reporter', $foreign->reporter['fullName']);
        $closure = $this->ticket($this->issue(35));
        $confirmed = ['id' => 'acceptance', 'created' => now()->getTimestampMs(), 'author' => $closure->reporter, 'text' => 'Everything works now. Please close this ticket.'];
        $closure->update(['comments' => [$confirmed]]);
        Livewire::test(Desk::class, ['section' => 'tickets'])->set('queue', 'closure')->assertViewHas('queueTickets', fn ($rows) => $rows->pluck('id')->all() === [$closure->id])->assertSee('Review closure evidence');
        foreach (['Works now but the invoice is still missing.', 'Everything works now?', 'Everything works now except the export.', 'Everything works now. We need another check.'] as $text) {
            $closure->update(['comments' => [array_replace($confirmed, ['text' => $text])]]);
            $this->assertFalse(Ticket::closureCandidates()->whereKey($closure->id)->exists());
        }
        $closure->update(['comments' => [$confirmed, array_replace($confirmed, ['id' => 'later', 'created' => now()->addMinute()->getTimestampMs(), 'author' => ['id' => '1-2']])]]);
        $this->assertFalse(Ticket::closureCandidates()->whereKey($closure->id)->exists());
        $closure->update(['comments' => [$confirmed], 'tags' => [$peer]]);
        $this->assertTrue(Ticket::closureCandidates()->whereKey($closure->id)->exists());
        $closure->update(['tags' => [$continue]]);
        $this->assertTrue(Ticket::closureCandidates()->whereKey($closure->id)->exists());
        foreach (['Confirmed', 'Being handled', 'IT verification'] as $status) {
            $closure->update(['status' => $status]);
            $this->assertFalse(Ticket::closureCandidates()->whereKey($closure->id)->exists());
        }
        $closure->update(['status' => 'Pending', 'tags' => [], 'resolved' => true]);
        $this->assertFalse(Ticket::closureCandidates()->whereKey($closure->id)->exists());
        $closure->update(['resolved' => false, 'comments' => [$confirmed, array_replace($confirmed, ['id' => 'deleted', 'created' => now()->addMinute()->getTimestampMs(), 'text' => 'Still broken.', 'deleted' => true])]]);
        $this->assertTrue(Ticket::closureCandidates()->whereKey($closure->id)->exists());
        $this->assertSame('Pending', $closure->fresh()->status);
        $selected = $this->ticket($this->issue(37));
        $suggestion = $this->ticket($this->issue(38));
        $selected->update(['status' => 'IT verification', 'assignee' => $developer, 'reporter' => ['id' => 'card-reporter', 'fullName' => 'Meeting Reporter'], 'source_updated_at' => now()->subHours(2), 'synced_at' => now()->subMinutes(5), 'activities' => [['field' => ['name' => 'Status'], 'timestamp' => now()->getTimestampMs(), 'added' => [['name' => 'IT verification']]]]]);
        $suggestion->update(['status' => 'Confirmed', 'assignee' => $developer]);
        $this->assertFalse(Ticket::whereKey($suggestion->id)->standup()->exists());
        $suggestion->update(['comments' => [['created' => now()->getTimestampMs(), 'author' => $developer, 'text' => 'I am moving this ticket to Waiting for review.']]]);
        $this->assertFalse(Ticket::whereKey($selected->id)->standup()->exists());
        $this->assertStringNotContainsString('more than 5 working days', $selected->standupHint()['attention']);
        $this->assertStringNotContainsString('more than 5 working days', $selected->standupHint()['why']);
        $this->assertTrue(Ticket::whereKey($suggestion->id)->standup()->exists());
        $explicit = Livewire::test(Desk::class, ['queue' => 'standup'])
            ->set('standupDay', now()->subDay()->toDateString())->call('openStandup')
            ->assertSet('standupDay', now()->timezone('Africa/Kigali')->toDateString())
            ->assertViewHas('standupExtraOptions', fn ($rows) => $rows->contains('id', $selected->id));
        $explicit->call('prepareStandup')->call('buildStandupAgenda')
            ->assertViewHas('meetingData', fn ($data) => ! $data['items']->contains('ticket_id', $suggestion->id));
        app(Standups::class)->prepare($currentDay, [$suggestion->fresh()], [$suggestion->id]);
        $legacyTopic = DB::table('standup_items')->where('ticket_id', $suggestion->id)->where('meeting_id', $shared->id)->first();
        DB::table('standup_items')->where('id', $legacyTopic->id)->update(['source' => DB::raw("json_set(source,'$.explicit',json('false'))")]);
        $explicit->set('standupExtraTicketIds', [$selected->id])->call('prepareStandup')
            ->assertViewHas('meetingData', fn ($data) => $data['items']->contains('ticket_id', $selected->id) && ! $data['items']->contains('ticket_id', $suggestion->id))
            ->assertViewHas('meetingData', fn ($data) => ($row = $data['items']->firstWhere('ticket_id', $selected->id)) && $row->current_status === 'IT verification' && json_decode($row->current_reporter, true)['fullName'] === 'Meeting Reporter' && $row->current_updated_at === $selected->getRawOriginal('source_updated_at') && $row->current_synced_at === $selected->getRawOriginal('synced_at'))
            ->assertSee('Ticket status')->assertSee('Meeting Reporter')
            ->assertViewHas('standupCounts', fn ($counts) => $counts['developers'] === $explicit->viewData('standupItems')->count());
        $this->assertDatabaseHas('standup_items', ['id' => $legacyTopic->id, 'outcome' => 'pending']);
        $explicit->call('deferStandup', $selected->id)->assertViewHas('hiddenStandup', fn ($rows) => $rows->contains('id', $selected->id))
            ->assertViewHas('meetingData', fn ($data) => ! $data['items']->contains('ticket_id', $selected->id));
        $this->assertStringNotContainsString($selected->sourceUrl(), $explicit->get('standupAgenda'));
        $explicit->call('restoreStandup', $selected->id)->assertViewHas('meetingData', fn ($data) => $data['items']->contains('ticket_id', $selected->id));
        $this->assertStringContainsString($selected->sourceUrl(), $explicit->get('standupAgenda'));
        $carryDate = now()->addDays(90)->toDateString();
        app(Standups::class)->prepare($carryDate, [$suggestion->fresh()]);
        $this->assertFalse(DB::table('standup_items')->where('ticket_id', $suggestion->id)->whereIn('meeting_id', DB::table('standup_meetings')->where('day', $carryDate)->select('id'))->exists(), 'Unselected automatic topics cannot carry into another day.');
        $this->assertTrue(app(Standups::class)->data($carryDate)['items']->contains('ticket_id', $selected->id));
        $explicit->call('deferStandup', $selected->id, true);
        $this->travelTo(Carbon::parse(Workspace::preference('standup_deferred')[$selected->id]['remind_at'])->addMinute());
        Livewire::test(Desk::class, ['queue' => 'standup'])->assertViewHas('standupDue', fn ($rows) => $rows->contains('id', $selected->id));
        $this->travelBack();
        $savedQuestion = DB::table('standup_items')->where('ticket_id', $selected->id)->value('question');
        $savedRows = DB::table('standup_items')->where('ticket_id', $selected->id)->count();
        $failedCheck = QaReport::create(['ticket_id' => $selected->id, 'mode' => 'acceptance', 'verdict' => 'Local Fail', 'report' => ['source_version' => $selected->version]]);
        foreach (["[Automatic Message] Changes were requested in the PR review.\n\nRequested changes:\n\n> **1. Missing attachment check**", 'The error is still there.', 'What exactly am I supposed to review here?', '[Automatic Message] The code for this ticket is now in staging:'] as $text) {
            $selected->update(['status' => 'Waiting for review', 'priority' => 'Show-stopper', 'priority_review' => true, 'comments' => [['id' => 'reporter-phase', 'created' => now()->getTimestampMs(), 'text' => $text, 'author' => $selected->reporter]]]);
            $this->assertFalse(Ticket::whereKey($selected->id)->standup()->exists(), 'Neither urgency, a failed finding nor PR/reporter messages override reporter ownership.');
            $this->assertFalse(app(Standups::class)->data($currentDay)['items']->contains('ticket_id', $selected->id));
            $this->assertStringNotContainsString($selected->sourceUrl(), app(Standups::class)->agenda($currentDay));
        }
        $rejectedDay = now()->addDays(120)->toDateString();
        app(Standups::class)->prepare($rejectedDay, [$selected->fresh()], [$selected->id]);
        $this->assertFalse(app(Standups::class)->data($rejectedDay)['items']->contains('ticket_id', $selected->id));
        $this->assertSame($savedRows, DB::table('standup_items')->where('ticket_id', $selected->id)->count(), 'Rejected selections and carry-forward do not rewrite or delete history.');
        $this->assertSame($savedQuestion, DB::table('standup_items')->where('ticket_id', $selected->id)->value('question'));
        Livewire::test(Desk::class, ['queue' => 'standup'])->assertViewHas('standupExtraOptions', fn ($rows) => ! $rows->contains('id', $selected->id));
        $this->travelTo(Carbon::parse(Workspace::preference('standup_deferred')[$selected->id]['remind_at'])->addMinute());
        Livewire::test(Desk::class, ['queue' => 'standup'])->assertViewHas('standupDue', fn ($rows) => ! $rows->contains('id', $selected->id));
        $this->travelBack();
        $failedCheck->delete();
        $selected->update(['status' => 'Confirmed', 'priority' => 'Normal', 'priority_review' => false, 'activities' => []]);
        foreach ([
            "Checks pass.\n> Earlier PR review requests changes.",
            'Checks pass.<blockquote>The PR review requests changes.</blockquote>',
            'Checks pass.<p id="reply-intro">Previous message</p>The PR review requests changes.',
            '[Automatic Message] The code for this ticket is now in staging: [requests changes](https://example.test/repo/pull/1)',
            '[Automatic Message] The requested changes for this ticket have been released. The previous review requests changes.',
        ] as $text) {
            $selected->update(['comments' => [['id' => 'old-review', 'created' => now()->subWeek()->getTimestampMs(), 'text' => 'The PR review requests changes.', 'author' => $developer], ['id' => 'progress', 'created' => now()->getTimestampMs(), 'text' => $text, 'author' => $developer]]]);
            $projected = Ticket::whereKey($selected->id)->select('tickets.*')->selectRaw(Ticket::standupSignalSql().' as standup_signal')->first();
            $this->assertNull($selected->fresh()->standupHint()['signal']);
            $this->assertNull($projected->standupHint()['signal']);
            $this->assertFalse(Ticket::whereKey($selected->id)->standup()->exists(), 'Quoted history and routine release/staging notices do not reopen discussion signals.');
        }
        $selected->update(['comments' => [['id' => 'fresh-pr-review', 'created' => now()->getTimestampMs(), 'text' => "[Automatic Message] Changes were requested in the PR review.\n\nRequested changes:\n\n> **1. Missing attachment check**", 'author' => $developer]]]);
        $this->assertFalse(Ticket::whereKey($selected->id)->standup()->exists(), 'A fresh automated PR review belongs to normal development until the quiet interval elapses.');
        $selected->update(['comments' => [array_replace($selected->comments[0], ['created' => now()->subDays(4)->getTimestampMs()])]]);
        $statusHistory = $selected->activities;
        $selected->update(['activities' => [['field' => ['name' => 'Status'], 'timestamp' => now()->getTimestampMs(), 'removed' => [['name' => 'Confirmed']], 'added' => [['name' => 'IT verification']]]], 'status' => 'IT verification']);
        $this->assertFalse(Ticket::whereKey($selected->id)->standup()->exists(), 'Moving into verification supersedes the earlier substantive PR review.');
        $selected->update(['activities' => null, 'source_updated_at' => now()]);
        $this->assertFalse(Ticket::whereKey($selected->id)->standup()->exists(), 'A partial refresh cannot revive an earlier review while the new history is loading.');
        $selected->update(['status' => 'Confirmed', 'activities' => $statusHistory]);
        $this->assertSame('Missing attachment check', $selected->fresh()->standupHint()['review_point']);
        $this->assertTrue(Ticket::whereKey($selected->id)->standup()->exists(), 'Unanswered review work can become a developer scheduling question after the quiet interval.');
        foreach (['[Automatic Message] Changes were requested in the PR review.', '[Automatic Message] The code for this ticket is now in staging:'] as $notice) {
            $selected->update(['comments' => [array_replace($selected->comments[0], ['text' => $notice])]]);
            $this->assertFalse(Ticket::whereKey($selected->id)->standup()->exists(), 'A stale automated notification alone cannot become a new developer dependency.');
        }
        $selected->update(['status' => 'Being handled', 'comments' => [['id' => 'current-failure', 'created' => now()->getTimestampMs(), 'text' => 'The search does not work. I can show you the example.', 'author' => $selected->reporter]]]);
        $this->assertTrue(Ticket::whereKey($selected->id)->standup()->exists(), 'A current reporter failure during developer-owned work supports a concrete developer question.');
        $this->assertSame('feedback', $selected->fresh()->standupHint()['signal']);
        foreach ([['Developer', null, null, false], ['Developer', 'Await the business approval.', 'old-version', false], ['Product manager', 'Decide whether to enable this.', $selected->version, false], ['Developer', '   ', $selected->version, false], ['Developer', 'Agree the remaining developer scope.', $selected->version, true]] as [$actor, $evidence, $version, $expected]) {
            $selected->update(['status' => 'Examination_02', 'next_actor' => $actor, 'action_evidence' => $evidence, 'action_version' => $version, 'comments' => [['id' => 'scope', 'created' => now()->getTimestampMs(), 'text' => 'We agreed to simplify the scope.', 'author' => $developer]]]);
            $this->assertSame($expected, Ticket::whereKey($selected->id)->standup()->exists());
            $this->assertSame($expected, app(Standups::class)->data($currentDay)['items']->contains('ticket_id', $selected->id), 'Selected triage topics still require current developer ownership evidence.');
        }
        $this->travelTo(Carbon::parse($currentDay.' 07:00 UTC'));
        $explicit->call('restoreStandup', $selected->id);
        $service = app(Standups::class);
        $selected->update(['version' => 'after-pickup', 'status' => 'Being handled', 'comments' => [], 'activities' => [['field' => ['name' => 'Status'], 'timestamp' => now()->getTimestampMs(), 'added' => [['name' => 'Being handled']]]]]);
        $old = DB::table('standup_items')->where('meeting_id', $shared->id)->where('ticket_id', $selected->id)->first();
        DB::table('standup_items')->insert(array_replace((array) $old, ['id' => null, 'topic_key' => 'review:stale-question', 'owner' => 'Owner needed']));
        $this->assertFalse(Ticket::whereKey($selected->id)->standup()->exists());
        $this->assertFalse($service->data($currentDay)['items']->contains('ticket_id', $selected->id));
        $this->assertStringNotContainsString($selected->sourceUrl(), $service->agenda($currentDay));
        $nextDay = now()->addDay()->toDateString();
        $service->prepare($nextDay, []);
        $this->assertFalse(DB::table('standup_items')->where('meeting_id', DB::table('standup_meetings')->where('day', $nextDay)->value('id'))->where('ticket_id', $selected->id)->exists());

        foreach ([
            [$selected->reporter, 'Expected 14 metres, but only 11 were imported.', true],
            [$developer, 'Expected 14 metres, but only 11 were imported.', false],
            [$selected->reporter, "It now matches.\n> Expected 14 metres, but only 11 were imported.", false],
            [$selected->reporter, 'Expected 14, got 11 on the latest import.', true],
        ] as [$author, $text, $expected]) {
            $selected->update(['comments' => [['id' => 'measurement', 'created' => now()->getTimestampMs(), 'author' => $author, 'text' => $text]]]);
            $this->assertSame($expected, Ticket::whereKey($selected->id)->standup()->exists());
            $this->assertSame($expected ? 'feedback' : null, $selected->fresh()->standupHint()['signal']);
        }
        $service->prepare($currentDay, [$selected], [$selected->id]);
        $service->prepare($currentDay, [$selected], [$selected->id]);
        $active = $service->data($currentDay)['items']->where('ticket_id', $selected->id)->sole();
        $this->assertSame($developer['fullName'], $active->owner);
        $this->assertNotSame($old->id, $active->id);
        $this->assertStringContainsString('from 14 to 11', $active->question);
        $this->assertDatabaseHas('standup_items', ['id' => $old->id, 'question' => $old->question, 'source' => $old->source]);
        DB::table('standup_items')->where('id', $active->id)->update(['decision' => 'Compare the import totals together.', 'due_at' => $nextDay]);
        $selected->update(['version' => 'newer-reply']);
        $service->prepare($nextDay, []);
        $this->assertSame('Compare the import totals together.', $service->data($nextDay)['items']->where('ticket_id', $selected->id)->sole()->decision);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.openai.com/v1/responses' && $request['model'] === 'synthetic-standup-model');
    }

    public function test_sync_pagination_repeats_and_access_failure_preserve_local_context(): void
    {
        Http::preventStrayRequests();
        Integration::create(['name' => 'youtrack', 'secrets' => ['token' => 'synthetic-token'], 'settings' => ['project' => ['id' => '0-1']]]);
        $issues = [$this->issue(), $this->issue(2)];
        $comments = [['id' => 'comment-1', 'text' => 'Please clarify the affected record.', 'created' => now()->subDays(7)->getTimestampMs(), 'author' => ['id' => '1-dev']]];
        $denied = false;
        $single = [];
        Http::fake(function ($request) use (&$issues, &$comments, &$denied, &$single) {
            if ($denied) {
                return Http::response(['error' => 'Unauthorized'], 401);
            }
            $path = parse_url($request->url(), PHP_URL_PATH);
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            if (preg_match('#^/api/issues/([^/]+)$#', $path, $match) && array_key_exists($match[1], $single)) {
                return is_int($single[$match[1]]) ? Http::response(['error' => 'Synthetic'], $single[$match[1]]) : Http::response($single[$match[1]]);
            }
            $items = $path === '/api/issues' ? $issues : (str_ends_with($path, '/comments') ? $comments : []);

            return Http::response(($query['$skip'] ?? 0) == 0 ? $items : []);
        });
        $mail = MailMessage::create(['remote_id' => 'created-mail', 'thread_id' => 'created-thread', 'subject' => 'Synthetic intake', 'sender' => 'reporter@example.test', 'body' => 'Source requirement', 'received_at' => now(), 'selected' => true]);
        Proposal::create(['mail_message_id' => $mail->id, 'kind' => 'create', 'state' => 'applied', 'data' => ['source' => 'Synthetic forwarded email'], 'result' => json_encode(['id' => $issues[0]['id'], 'idReadable' => $issues[0]['idReadable']])]);
        $api = app(YouTrack::class);
        $this->assertFalse($api->sync());
        $this->assertSame(Ticket::where('remote_id', $issues[0]['id'])->value('id'), $mail->fresh()->ticket_id);
        $this->assertSame(2, Integration::first()->settings['sync_run']['offset']);
        $this->assertTrue($api->sync());
        $ticket = Ticket::first();
        $ticket->update(['notes' => 'Local context', 'reviewed_version' => $ticket->version, 'next_actor' => 'Reporter', 'action_evidence' => 'Comment-1 asks for clarification', 'action_version' => $ticket->version]);
        $this->assertFalse($api->sync());
        $this->assertTrue($api->sync());
        $this->assertDatabaseCount('tickets', 2);
        $this->assertSame('Reporter', $ticket->fresh()->next_actor);
        $partialRule = ReminderRule::create(['ticket_id' => $ticket->id, 'request_id' => 'manual:partial-sync', 'evidence' => 'Review the result', 'recipient_id' => '1-1', 'recipient_name' => 'Reporter', 'recipient_email' => 'reporter@example.test', 'requested_at' => now()->subDays(2), 'sent_at' => now()->subDay(), 'due_at' => now()->addDays(3), 'interval_days' => 3, 'status' => 'waiting', 'channels' => ['manual_email'], 'subject' => 'Review', 'template' => 'Please review', 'identity_verified' => true]);
        $comments[] = ['id' => 'comment-2', 'text' => 'Record 101; no fix accepted.', 'created' => now()->getTimestampMs(), 'author' => ['id' => '1-1']];
        $this->assertFalse($api->sync());
        $this->assertSame('syncing', Integration::findOrFail('youtrack')->status);
        $this->assertSame('review', $partialRule->fresh()->status);
        $this->assertTrue($api->sync());
        $this->assertSame('Unclear', $ticket->fresh()->next_actor);
        $this->assertSame('Local context', $ticket->fresh()->notes);
        $this->assertSame(1, Ticket::queue('replies')->count());
        $this->assertSame(0, Ticket::queue('priority')->count());
        $reordered = array_reverse($ticket->fresh()->payload, true);
        $this->assertSame(YouTrack::version($ticket->fresh()->payload), YouTrack::version($reordered));
        $signed = $issues[0];
        $signed['attachments'] = [['id' => '9-1', 'name' => 'screen.png', 'mimeType' => 'image/png', 'url' => '/api/files/screen?sign=old']];
        $rotated = $signed;
        $rotated['attachments'][0]['url'] = '/api/files/screen?sign=new';
        $this->assertSame(YouTrack::version($signed), YouTrack::version($rotated));
        $signed['customFields'][] = ['id' => '150-2', 'name' => 'Assignee', 'value' => ['id' => '1-2', 'name' => 'Developer']];
        $enriched = $signed;
        $enriched['customFields'][array_key_last($enriched['customFields'])]['value']['email'] = 'developer@example.test';
        $this->assertSame(YouTrack::version($signed, ignoreAssigneeEmail: true), YouTrack::version($enriched, ignoreAssigneeEmail: true));
        $this->assertNotSame(YouTrack::version($signed), YouTrack::version($enriched));
        $enriched['customFields'][array_key_last($enriched['customFields'])]['value']['id'] = '1-3';
        $this->assertNotSame(YouTrack::version($signed, ignoreAssigneeEmail: true), YouTrack::version($enriched, ignoreAssigneeEmail: true));
        $newReply = $signed;
        $newReply['comments'][] = ['id' => 'new-reply', 'text' => 'A reply requiring review'];
        $this->assertNotSame(YouTrack::version($signed, ignoreAssigneeEmail: true), YouTrack::version($newReply, ignoreAssigneeEmail: true));
        $newReporter = $signed;
        $newReporter['reporter']['email'] = 'changed-reporter@example.test';
        $this->assertNotSame(YouTrack::version($signed, ignoreAssigneeEmail: true), YouTrack::version($newReporter, ignoreAssigneeEmail: true));

        $deleted = $this->ticket($this->issue(3));
        $moved = $this->ticket($this->issue(4));
        $closed = $this->ticket($this->issue(5));
        $closedIssue = [...$this->issue(5), 'resolved' => now()->getTimestampMs(), 'project' => ['shortName' => 'REQ']];
        $closedIssue['customFields'][0]['value'] = ['id' => 's-done', 'name' => 'Done'];
        $single = ['2-3' => 500, '2-4' => ['id' => '2-4', 'resolved' => null, 'project' => ['shortName' => 'OTHER']], '2-5' => $closedIssue];
        try {
            $api->reconcileRemoved();
            $this->fail('A server error must not be treated as a deleted ticket.');
        } catch (RuntimeException $exception) {
            $this->assertSame(500, $exception->getCode());
        }
        $this->assertNotNull(Ticket::find($deleted->id), 'Unconfirmed tickets are kept.');
        $single['2-3'] = 404;
        $this->assertFalse($api->sync());
        $this->assertTrue($api->sync());
        $this->assertNull(Ticket::find($deleted->id));
        $this->assertNull(Ticket::find($moved->id));
        $this->assertNotNull(Ticket::withTrashed()->find($deleted->id)?->deleted_at, 'Removed tickets keep their local row and history.');
        $this->assertTrue($closed->fresh()->resolved, 'A remotely resolved REQ ticket is refreshed, not removed.');
        $this->assertSame('Done', $closed->fresh()->status);
        $this->assertSame(0, Ticket::where('status', 'Pending')->whereIn('id', [$deleted->id, $moved->id])->count());
        $this->assertSame(1, DB::table('action_events')->where('action', 'Removed tickets missing from YouTrack')->count());
        $this->assertTrue($api->sync() || $api->sync());
        $this->assertSame(1, DB::table('action_events')->where('action', 'Removed tickets missing from YouTrack')->count(), 'Already removed tickets are not reported again.');
        $issues[] = [...$this->issue(3), 'updated' => now()->addMinute()->getTimestampMs()];
        $this->assertFalse($api->sync());
        $this->assertTrue($api->sync());
        $this->assertNotNull(Ticket::find($deleted->id), 'A ticket that reappears in YouTrack is restored.');
        $this->assertSame($deleted->id, Ticket::where('remote_id', '2-3')->value('id'));

        $denied = true;
        (new SyncWorkspace(true))->handle($api, app(Gmail::class), app(Reminders::class));
        $this->assertSame('attention', Integration::first()->status);
        $this->assertDatabaseCount('tickets', 5);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_gmail_authorization_intake_selection_attribution_and_delivery_preserve_context(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        $settings = Livewire::test(Desk::class, ['section' => 'settings'])->set('googleClientId', 'synthetic-client-id')->set('googleClientSecret', 'synthetic-client-secret')->call('saveGoogle')->assertHasNoErrors()->assertSet('googleClientId', '')->assertSet('googleClientSecret', '')->assertDontSee('synthetic-client-secret');
        $this->assertStringNotContainsString('synthetic-client-secret', DB::table('integrations')->value('secrets'));
        $this->get(route('gmail.connect'))->assertRedirectContains('accounts.google.com');
        $this->get(route('gmail.callback', ['state' => 'wrong', 'code' => 'untrusted']))->assertRedirect(route('desk', 'settings'));
        $message = ['id' => 'mail-1', 'threadId' => 'thread-1', 'labelIds' => ['INBOX'], 'internalDate' => (string) now()->getTimestampMs(), 'payload' => [
            'mimeType' => 'multipart/mixed', 'headers' => [['name' => 'Subject', 'value' => 'Synthetic email request'], ['name' => 'From', 'value' => 'Reporter <reporter@example.test>'], ['name' => 'Message-ID', 'value' => '<stable@example.test>']],
            'parts' => [['mimeType' => 'text/html', 'body' => ['data' => base64_encode('<script>alert(1)</script><b>Expected</b><img src="https://tracking.example.test/pixel"> behavior')]],
                ['mimeType' => 'application/pdf', 'filename' => 'evidence.pdf', 'body' => ['attachmentId' => 'att-1', 'size' => 200]]],
        ]];
        $responses = [['access_token' => 'synthetic-access', 'refresh_token' => 'synthetic-refresh', 'expires_in' => 3600, 'token_type' => 'Bearer', 'scope' => GoogleGmail::GMAIL_READONLY.' '.GoogleGmail::GMAIL_SEND], ['emailAddress' => 'eddy@example.test']];
        for ($i = 0; $i < 2; $i++) {
            $responses = array_merge($responses, [['emailAddress' => 'eddy@example.test'], ['messages' => [['id' => 'mail-1']], 'nextPageToken' => 'next'], $message, ['emailAddress' => 'eddy@example.test'], []]);
        }
        $responses[] = ['id' => 'thread-1', 'messages' => [$message]];
        $responses[] = ['data' => base64_encode('Synthetic PDF')];
        $responses[] = ['data' => base64_encode('Synthetic PNG')];
        $responses[] = ['id' => 'sent-1', 'threadId' => 'thread-1'];
        $responses[] = ['messages' => [['id' => 'sent-1']]];
        $sent = $message;
        $sent['id'] = 'sent-1';
        $sent['labelIds'] = ['SENT'];
        $sent['payload']['headers'][1]['value'] = 'eddy@example.test';
        $sent['payload']['headers'][2]['value'] = '<synthetic-reminder@example.test>';
        $responses[] = $sent;
        $history = [];
        $handler = new MockHandler(array_map(fn ($data) => new Response(200, ['Content-Type' => 'application/json'], json_encode($data)), $responses));
        $handler->append(new Response(401, ['Content-Type' => 'application/json'], json_encode(['error' => ['code' => 401, 'message' => 'Synthetic denied']])));
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($history));
        $client = new Client;
        $client->setClientId('synthetic-client-id');
        $client->setClientSecret('synthetic-client-secret');
        $client->setRedirectUri(route('gmail.callback'));
        $client->setHttpClient(new HttpClient(['handler' => $stack]));
        $gmail = Mockery::mock(Gmail::class)->makePartial();
        $gmail->shouldReceive('client')->andReturn($client);
        $gmail->shouldReceive('service')->andReturn(new GoogleGmail($client));
        $this->app->instance(Gmail::class, $gmail);
        $this->withSession(['gmail_oauth' => ['state' => 'valid-state', 'expires' => now()->addMinutes(5)->timestamp, 'send' => true]])->get(route('gmail.callback', ['state' => 'valid-state', 'code' => 'synthetic-code']))->assertRedirect(route('desk', 'settings'));
        $integration = Integration::findOrFail('gmail');
        $this->assertTrue($integration->settings['send_enabled']);
        $this->assertSame('synthetic-refresh', $integration->secrets['token']['refresh_token']);
        $this->assertStringNotContainsString('synthetic-access', DB::table('integrations')->value('secrets'));
        $this->assertFalse($gmail->sync());
        $this->assertTrue($gmail->sync());
        $previewRequest = collect($history)->first(fn ($entry) => $entry['request']->getMethod() === 'GET' && str_ends_with($entry['request']->getUri()->getPath(), '/messages'));
        parse_str($previewRequest['request']->getUri()->getQuery(), $previewQuery);
        $this->assertSame('in:inbox after:'.now()->subDays(30)->timestamp, $previewQuery['q']);
        $mail = MailMessage::first();
        $this->assertFalse($mail->selected);
        $this->assertSame('Expected behavior', $mail->body);
        $this->assertStringNotContainsString('tracking.example.test', $mail->body);
        $this->assertSame('att-1', $mail->attachments[0]['id']);
        $mailDesk = Livewire::test(Desk::class, ['section' => 'email'])->call('selectMail', $mail->id)->assertSee('Selected for product intake');
        $this->assertFalse($gmail->sync());
        $this->assertTrue($gmail->sync());
        $mailDesk->call('openMail', $mail->id)->assertSet('messageId', $mail->id)->call('reviewMail')->assertSee('Acknowledged only the messages');
        $this->assertContains('mail-1', Workspace::preference('reviewed_mail_ids'));
        $this->assertDatabaseCount('mail_messages', 1);
        $this->assertTrue($mail->fresh()->selected);
        $this->get(route('email.attachment', [$mail->id, 'att-1']))->assertOk()->assertContent('Synthetic PDF')->assertHeader('Content-Type', 'application/octet-stream');
        $mail->update(['attachments' => [['id' => 'att-image', 'name' => 'screen.png', 'mime' => 'image/png', 'size' => 13]]]);
        $this->get(route('email.attachment', [$mail->id, 'att-image']))->assertOk()->assertContent('Synthetic PNG')->assertHeader('Content-Type', 'image/png')->assertHeader('Content-Disposition', 'inline; filename="screen.png"');
        $ticket = $this->ticket($this->issue());
        $mailDesk->set('linkedIdentifier', 'REQ-9999')->call('linkMail')->assertSee('choose an accessible ticket')->set('linkedIdentifier', $ticket->identifier)->call('linkMail')->assertHasNoErrors();
        $this->assertSame($ticket->id, $mail->fresh()->ticket_id);
        $mailDesk->set('mailSearch', 'Expected behavior')->assertViewHas('mail', fn ($rows) => $rows->total() === 1)
            ->set('mailSearch', 'no cached message matches')->assertViewHas('mail', fn ($rows) => $rows->total() === 0)
            ->set('mailSearch', '')->assertViewHas('mail', fn ($rows) => $rows->total() === 1);
        $mailDesk->call('closeReader')->assertSet('messageId', null)->assertSet('proposalId', null)->assertSet('mailSeenIds', []);
        $image = Workspace::image(UploadedFile::fake()->image('proof.png'));
        $beforeSend = count($history);
        try {
            $gmail->send('reporter@example.test', 'Unsafe image', '![Missing](https://external.example.test/private.png)', 'missing-image@example.test');
            $this->fail('Unportable image accepted');
        } catch (ReminderBlocked $error) {
            $this->assertStringContainsString('IMAGE_UNAVAILABLE', $error->getMessage());
        }
        $this->assertCount($beforeSend, $history);
        $this->assertSame('sent-1', $gmail->send('reporter@example.test', 'Synthetic email request', '**Please reply.** [Record](https://example.test/record) ![Evidence]('.$image['url'].') <script>untrusted()</script>', 'synthetic-reminder@example.test', $ticket->id));
        $sendRequest = $history[array_key_last($history)]['request'];
        $raw = json_decode((string) $sendRequest->getBody(), true);
        $decoded = base64_decode(strtr($raw['raw'], '-_', '+/'));
        $this->assertStringContainsString('In-Reply-To: <stable@example.test>', $decoded);
        $this->assertStringContainsString('Message-ID: <synthetic-reminder@example.test>', $decoded);
        $this->assertStringContainsString('multipart/alternative', $decoded);
        $this->assertStringContainsString('Content-ID:', $decoded);
        $this->assertStringContainsString('cid:', $decoded);
        $this->assertStringNotContainsString('/media/', $decoded);
        $this->assertStringNotContainsString('<script>', $decoded);
        $this->assertSame('thread-1', $raw['threadId']);
        $this->assertSame('sent-1', $gmail->reconcile('synthetic-reminder@example.test', $ticket->id));
        $this->assertDatabaseHas('mail_messages', ['remote_id' => 'sent:sent-1', 'ticket_id' => $ticket->id]);
        $desk = Livewire::test(Desk::class)->call('createDraft', $mail->id)->assertSet('requester', 'Reporter <reporter@example.test>')->call('saveRequestDraft')->assertHasNoErrors();
        $desk->call('createDraft', $mail->id)->assertSet('showDraft', false);
        $this->assertDatabaseCount('proposals', 1);
        $this->assertStringContainsString('thread-1', Proposal::first()->data['source']);
        $eml = UploadedFile::fake()->createWithContent('request.eml', "From: Original <original@example.test>\r\nSubject: Imported synthetic request\r\nMessage-ID: <eml-stable@example.test>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nSynthetic expected behavior.");
        $import = Livewire::test(Desk::class)->call('createDraft')->set('eml', $eml)->call('importEml')->assertHasNoErrors()->assertSet('requestSummary', 'Imported synthetic request')->assertSet('requester', 'Original <original@example.test>')->call('saveRequestDraft')->assertHasNoErrors();
        $sourceId = $import->get('intakeSourceId');
        $existingDraft = Proposal::where('intake_source_id', $sourceId)->firstOrFail();
        $import->call('createDraft')->set('eml', $eml)->call('importEml')->assertSet('showDraft', false)->assertSet('proposalId', $existingDraft->id);
        $this->assertSame(1, Proposal::where('intake_source_id', $sourceId)->count());
        $import->call('linkRequestToTicket', $ticket->identifier)->assertHasNoErrors();
        $this->assertSame('linked', $existingDraft->fresh()->state);
        $this->assertSame($ticket->id, $existingDraft->fresh()->ticket_id);
        $this->assertNotNull(DB::table('intake_sources')->where('id', $sourceId)->value('raw_email'));
        (new SyncWorkspace(true))->handle(Mockery::mock(YouTrack::class), $gmail, app(Reminders::class));
        $this->assertSame('attention', $integration->fresh()->status);
        $this->assertDatabaseCount('mail_messages', 2);
        $settings->set('gmailQuery', 'label:new-requests')->call('saveGmailQuery')->assertHasNoErrors();
        $this->assertNull($integration->fresh()->synced_at);
        $settings->call('disconnectGmail');
        $this->assertArrayNotHasKey('token', $integration->fresh()->secrets);
        $this->assertFalse($integration->fresh()->settings['send_enabled']);
        Http::assertNothingSent();
    }

    public function test_proposals_revalidate_concurrent_changes_and_never_retry_uncertain_writes(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        Integration::create(['name' => 'youtrack', 'secrets' => ['token' => 'synthetic'], 'settings' => ['project' => ['id' => '0-1']]]);
        $issue = $this->issue();
        $issue['comments'] = [];
        $ticket = $this->ticket($issue);
        $proposal = Proposal::create(['ticket_id' => $ticket->id, 'kind' => 'comment', 'baseline' => $issue, 'data' => ['text' => 'Reviewed clarification']]);
        $changed = $issue;
        $changed['summary'] = 'Changed by another person';
        $api = Mockery::mock(YouTrack::class);
        $api->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $api->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $api->shouldReceive('fresh')->once()->andReturn($changed);
        $this->app->instance(YouTrack::class, $api);
        app(Proposals::class)->apply($proposal);
        $this->assertSame('conflict', $proposal->fresh()->state);
        $this->assertSame([['name' => 'Ticket title', 'before' => $issue['summary'], 'after' => 'Changed by another person']], $proposal->fresh()->conflictChanges());
        Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $proposal->id)
            ->assertSee('This preview needs a new review')->assertSee('When prepared')->assertSee('Current source')
            ->assertSee('Changed by another person')->assertDontSee('&quot;current&quot;', false);

        $threadBaseline = array_merge($issue, ['comments' => [['id' => 'old', 'text' => str_repeat('Unchanged context ', 150)]]]);
        $threadCurrent = $threadBaseline;
        $threadCurrent['comments'][] = ['id' => 'new', 'text' => 'New reply requiring review'];
        $threadConflict = new Proposal(['state' => 'conflict', 'baseline' => $threadBaseline, 'result' => json_encode(['current' => $threadCurrent])]);
        $this->assertSame([['name' => 'Changed conversation entries', 'before' => 'None', 'after' => 'New reply requiring review']], $threadConflict->conflictChanges());
        $api->shouldReceive('fresh')->once()->andReturn($changed);
        Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $proposal->id)->call('rebaseProposal');
        $api->shouldReceive('fresh')->once()->andReturn($changed);
        $api->shouldReceive('request')->once()->with('POST', Mockery::type('string'), ['text' => 'Reviewed clarification', 'visibility' => ['$type' => 'UnlimitedVisibility']])->andReturn(['id' => 'published-1']);
        app(Proposals::class)->apply($proposal->fresh());
        $this->assertSame('applied', $proposal->fresh()->state);
        $contactBaseline = $issue;
        $contactBaseline['customFields'][] = ['id' => '150-2', 'name' => 'Assignee', 'value' => ['id' => '1-2', 'name' => 'Developer']];
        $contactCurrent = $contactBaseline;
        $contactCurrent['customFields'][array_key_last($contactCurrent['customFields'])]['value']['email'] = 'developer@example.test';
        $contactDraft = Proposal::create(['ticket_id' => $ticket->id, 'kind' => 'comment', 'baseline' => $contactBaseline, 'data' => ['text' => 'Contact enrichment is not an edit']]);
        $api->shouldReceive('fresh')->once()->andReturn($contactCurrent);
        $api->shouldReceive('request')->once()->with('POST', Mockery::type('string'), ['text' => 'Contact enrichment is not an edit', 'visibility' => ['$type' => 'UnlimitedVisibility']])->andReturn(['id' => 'published-2']);
        app(Proposals::class)->apply($contactDraft);
        $this->assertSame('applied', $contactDraft->fresh()->state);

        $create = Proposal::create(['kind' => 'create', 'data' => ['summary' => 'Synthetic email request', 'description' => 'Expected behavior', 'requester' => 'Original Reporter', 'source' => 'Message-ID stable', 'reference' => 'synthetic-reference', 'duplicates_reviewed' => true]]);
        $api->shouldReceive('request')->once()->with('POST', 'issues?fields=id,idReadable,summary', Mockery::on(fn ($data) => str_contains($data['description'], 'Original requester: Original Reporter') && ! isset($data['reporter'])))->andReturn(['id' => '2-3', 'idReadable' => 'REQ-3']);
        app(Proposals::class)->apply($create);
        $this->assertSame('applied', $create->fresh()->state);
        $uncertain = Proposal::create(['ticket_id' => $ticket->id, 'kind' => 'comment', 'baseline' => $issue, 'data' => ['text' => 'Uncertain clarification']]);
        $api->shouldReceive('fresh')->once()->andReturn($issue);
        $api->shouldReceive('request')->once()->andThrow(new ConnectionException('Synthetic timeout'));
        app(Proposals::class)->apply($uncertain);
        $this->assertSame('uncertain', $uncertain->fresh()->state);
        try {
            app(Proposals::class)->apply($uncertain->fresh());
            $this->fail('Uncertain actions must not resend.');
        } catch (RuntimeException) {
            $this->assertSame('uncertain', $uncertain->fresh()->state);
        }
        $failed = Proposal::create(['ticket_id' => $ticket->id, 'kind' => 'comment', 'baseline' => $issue, 'data' => ['text' => 'Rejected clarification']]);
        $api->shouldReceive('fresh')->once()->andReturn($issue);
        $api->shouldReceive('request')->once()->andThrow(new RuntimeException('Rejected', 403));
        app(Proposals::class)->apply($failed);
        $this->assertSame('failed', $failed->fresh()->state);
        Http::assertNothingSent();

        $imageId = 'a252aaf6-825b-4846-bb18-37be10fedf98';
        $imageName = 'pasted-'.$imageId.'.png';
        DB::table('draft_images')->insert(['id' => $imageId, 'name' => 'Screenshot.png', 'mime' => 'image/png', 'content' => 'synthetic image bytes', 'created_at' => now()]);
        $withImage = Proposal::create(['kind' => 'create', 'data' => array_merge($create->data, ['description' => 'Expected behavior ![Screenshot](/media/'.$imageId.')'])]);
        $createdDescription = '';
        $api->shouldReceive('request')->once()->with('POST', 'issues?fields=id,idReadable,summary', Mockery::on(function ($data) use (&$createdDescription, $imageName) {
            $createdDescription = $data['description'];

            return str_contains($createdDescription, $imageName) && ! str_contains($createdDescription, '/media/');
        }))->andReturn(['id' => '2-4', 'idReadable' => 'REQ-4']);
        $api->shouldReceive('pages')->once()->with('issues/2-4/attachments', ['fields' => 'id,name'])->andReturn([]);
        Http::fake(['*/api/issues/2-4/attachments*' => Http::response([], 503)]);
        app(Proposals::class)->apply($withImage);
        $this->assertSame('applied', $withImage->fresh()->state);
        $this->assertTrue(json_decode($withImage->result, true)['images_pending']);
        $api->shouldReceive('fresh')->once()->with('REQ-4')->andReturn(['description' => 'Someone changed the description']);
        try {
            app(Proposals::class)->retryImages($withImage);
            $this->fail('Image completion must not overwrite another person’s description.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('nothing was overwritten', $exception->getMessage());
        }
        $api->shouldReceive('fresh')->once()->with('REQ-4')->andReturn(['description' => $createdDescription]);
        $api->shouldReceive('pages')->once()->with('issues/2-4/attachments', ['fields' => 'id,name'])->andReturn([['id' => '9-4', 'name' => $imageName]]);
        Livewire::test(Desk::class, ['section' => 'reviews'])->call('openProposal', $withImage->id)->call('retryProposalImages')->assertSee('Images finished on the existing ticket');
        $this->assertArrayNotHasKey('images_pending', json_decode($withImage->fresh()->result, true));
        $this->assertSame('9-4', $withImage->fresh()->data['image_uploads'][$imageId]['id']);
        Http::assertSentCount(1);

        $integration = Integration::find('youtrack');
        $integration->update(['settings' => array_merge($integration->settings, ['tags' => [['id' => 'continue', 'name' => 'Processing can continue - review done'], ['id' => 'peer', 'name' => 'Review by peers required']]])]);
        $feedbackReport = QaReport::create(['ticket_id' => $ticket->id, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => ['text' => 'Synthetic local evidence']]);
        $feedbackEditor = Livewire::test(Desk::class)->call('openInvestigation', $feedbackReport->id)
            ->set('feedbackText', 'Evidence ![Screenshot](/media/'.$imageId.')')->set('feedbackAction', 'continue')->call('prepareInvestigationFeedback')->assertHasNoErrors();
        $imageComment = Proposal::findOrFail($feedbackEditor->get('feedbackProposalId'));
        $api->shouldReceive('fresh')->once()->andReturn($issue);
        $api->shouldReceive('pages')->once()->with('issues/'.$ticket->remote_id.'/attachments', ['fields' => 'id,name'])->andReturn([]);
        Http::fake(['*/api/issues/'.$ticket->remote_id.'/attachments*' => Http::response([['id' => '9-5', 'name' => $imageName]])]);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'/comments?fields=id,text,visibility(permittedGroups(id,name),permittedUsers(id,login))', ['text' => 'Evidence ![Screenshot]('.$imageName.')', 'visibility' => ['$type' => 'UnlimitedVisibility']])->andReturn(['id' => 'comment-with-image']);
        $api->shouldReceive('fresh')->once()->andReturn(['tags' => [['id' => 'peer'], ['id' => 'unrelated']]]);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'/tags', ['id' => 'continue'])->andThrow(new ConnectionException('Tag acknowledgement lost'));
        app(Proposals::class)->apply($imageComment);
        $this->assertSame('applied', $imageComment->fresh()->state);
        $this->assertTrue(json_decode($imageComment->result, true)['review_tag_pending']);
        $api->shouldReceive('fresh')->once()->andReturn(['tags' => [['id' => 'continue'], ['id' => 'peer'], ['id' => 'unrelated']]]);
        $api->shouldNotReceive('request')->with('DELETE', 'issues/'.$ticket->remote_id.'/tags/peer');
        Queue::fake([SyncWorkspace::class]);
        $feedbackEditor->call('finishInvestigationAction')->assertSet('notice', __('Ticket changes finished. The reply was not posted again.'))
            ->assertSee('Ticket changes finished.')->assertSee('The reply was not posted again.');
        Queue::assertPushed(SyncWorkspace::class, 1);
        $this->assertArrayNotHasKey('review_tag_pending', json_decode($imageComment->fresh()->result, true));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->hasFile('upload'));
        $settings = $integration->fresh()->settings;
        $settings['fields'] = [['field' => ['name' => 'Status'], 'bundle' => ['values' => [['id' => 's-done', 'name' => 'Done', 'isResolved' => true], ['id' => 's-pending', 'name' => 'Pending', 'isResolved' => false]]]]];
        $settings['tags'][] = ['id' => 'blue', 'name' => 'Reply requested - waiting for reporter'];
        $integration->update(['settings' => $settings]);
        $decisions = Livewire::test(Desk::class)->call('openInvestigation', $feedbackReport->id)
            ->call('useInvestigationMessage', 'complete')->assertSet('feedbackStatus', 's-done')->assertSet('feedbackAction', 'comment')
            ->set('feedbackStatus', 'unknown')->call('prepareInvestigationFeedback')->assertHasErrors('feedbackStatus')
            ->set('feedbackStatus', 's-done')->call('prepareInvestigationFeedback')->assertHasNoErrors()->assertSee('Done');
        $close = Proposal::findOrFail($decisions->get('feedbackProposalId'));
        $this->assertSame('f-status', $close->data['status_change']['id']);
        $this->assertSame('s-done', $close->data['status_change']['value']['id']);
        $decisions->call('prepareInvestigationFeedback');
        $this->assertSame($close->id, $decisions->get('feedbackProposalId'));
        $posted = $issue;
        $posted['comments'][] = ['id' => 'close-comment', 'text' => $close->data['text']];
        $done = $posted;
        $done['customFields'][0]['value'] = ['id' => 's-done', 'name' => 'Done', 'isResolved' => true];
        $api->shouldReceive('fresh')->once()->andReturn($issue);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'/comments?fields=id,text,visibility(permittedGroups(id,name),permittedUsers(id,login))', ['text' => $close->data['text'], 'visibility' => ['$type' => 'UnlimitedVisibility']])->andReturn(['id' => 'close-comment', 'visibility' => ['$type' => 'UnlimitedVisibility']]);
        $api->shouldReceive('fresh')->once()->andReturn($posted);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'?fields=id,idReadable,customFields(id,name,value(id,name))', Mockery::on(fn ($body) => $body['customFields'][0]['value'] === ['id' => 's-done']))->andThrow(new ConnectionException('Status acknowledgement lost'));
        $decisions->call('publishInvestigationFeedback')->assertSee('Status acknowledgement lost');
        $this->assertSame('applied', $close->fresh()->state);
        $this->assertTrue(json_decode($close->fresh()->result, true)['status_pending']);
        $api->shouldReceive('fresh')->once()->andReturn($done);
        $decisions->call('finishInvestigationAction')->assertSee('The reply was not posted again.');
        $this->assertArrayNotHasKey('status_pending', json_decode($close->fresh()->result, true));
        $this->assertSame('close-comment', json_decode($close->fresh()->result, true)['id']);
        $recordedOutcome = json_decode($close->fresh()->result, true);
        $this->assertSame('UnlimitedVisibility', $recordedOutcome['visibility']['$type']);
        $this->get(route('workspace.proposal', ['reference' => $close->id]))->assertOk()->assertSee('Comment visibility confirmed: normal ticket access.');
        $close->update(['result' => json_encode(array_replace($recordedOutcome, ['visibility' => ['$type' => 'LimitedVisibility']]))]);
        $this->get(route('workspace.proposal', ['reference' => $close->id]))->assertOk()->assertSee('YouTrack restricted this comment.')->assertSee('Do not post it again.');
        $close->update(['result' => json_encode(collect($recordedOutcome)->except('visibility')->all())]);
        $this->get(route('workspace.proposal', ['reference' => $close->id]))->assertOk()->assertSee('Comment visibility was not recorded.');
        $close->update(['result' => json_encode($recordedOutcome)]);

        $decisions->set('feedbackStatus', 's-pending')->call('publishInvestigationFeedback')->assertSee('Prepare the preview again', false);

        $question = 'One business choice is missing. Which option is needed?';
        $decisions->set('feedbackText', $question)->set('feedbackAction', 'reporter')->set('feedbackStatus', 's-pending')->call('prepareInvestigationFeedback')->assertHasNoErrors();
        $questionDraft = Proposal::findOrFail($decisions->get('feedbackProposalId'));
        $this->assertSame('blue', $questionDraft->data['review_tag']['id']);
        $this->assertEqualsCanonicalizing(['continue'], $questionDraft->data['review_tag']['remove_ids']);
        $concurrent = $issue;
        $concurrent['comments'] = [['id' => 'question-comment', 'text' => $question], ['id' => 'new-reply', 'text' => 'Please keep this open; one important part is missing.']];
        $concurrent['customFields'][0]['value'] = ['id' => 's-done', 'name' => 'Done'];
        $api->shouldReceive('fresh')->once()->andReturn($issue);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'/comments?fields=id,text,visibility(permittedGroups(id,name),permittedUsers(id,login))', ['text' => $question, 'visibility' => ['$type' => 'UnlimitedVisibility']])->andReturn(['id' => 'question-comment']);
        $api->shouldReceive('fresh')->once()->andReturn($concurrent);
        $decisions->call('publishInvestigationFeedback')->assertSee('status or conversation changed');
        $this->assertTrue(json_decode($questionDraft->fresh()->result, true)['status_pending']);
        $api->shouldReceive('fresh')->once()->andReturn($concurrent);
        $decisions->call('rebaseProposal', $questionDraft->id)->assertSee('Current ticket loaded.');
        $this->assertSame('applied', $questionDraft->fresh()->state);
        $this->assertSame('question-comment', json_decode($questionDraft->fresh()->result, true)['id']);
        $reopened = $concurrent;
        $reopened['customFields'][0]['value'] = ['id' => 's-pending', 'name' => 'Pending'];
        $reopened['tags'] = [['id' => 'continue'], ['id' => 'peer'], ['id' => 'unrelated']];
        $api->shouldReceive('fresh')->once()->andReturn($concurrent);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'?fields=id,idReadable,customFields(id,name,value(id,name))', Mockery::on(fn ($body) => $body['customFields'][0]['value']['id'] === 's-pending'))->andReturn(['id' => $ticket->remote_id]);
        $reopened['comments'][] = ['id' => 'answer-after-status', 'text' => 'The needed choice is option A.'];
        $api->shouldReceive('fresh')->once()->andReturn($reopened);
        $decisions->call('finishInvestigationAction')->assertSee('A new reply arrived.');
        $this->assertArrayNotHasKey('status_pending', json_decode($questionDraft->fresh()->result, true));
        $this->assertTrue(json_decode($questionDraft->fresh()->result, true)['review_tag_pending']);
        $api->shouldReceive('fresh')->once()->andReturn($reopened);
        $decisions->call('rebaseProposal', $questionDraft->id)->assertSee('Current ticket loaded.');
        $api->shouldReceive('fresh')->once()->andReturn($reopened);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'/tags', ['id' => 'blue'])->andReturn([]);
        foreach (['continue'] as $tagId) {
            $api->shouldReceive('request')->once()->with('DELETE', 'issues/'.$ticket->remote_id.'/tags/'.$tagId)->andReturn([]);
        }
        $decisions->call('finishInvestigationAction')->assertSee('Ticket changes finished.');
        $this->assertArrayNotHasKey('status_pending', json_decode($questionDraft->fresh()->result, true));
        $this->assertArrayNotHasKey('review_tag_pending', json_decode($questionDraft->fresh()->result, true));

        $integration = Integration::find('youtrack');
        $integration->update(['settings' => array_merge($integration->settings, ['fields' => [['id' => 'project-status', 'field' => ['name' => 'Status'], 'bundle' => ['values' => [['id' => 's-confirmed', 'name' => 'Confirmed']]]]]])]);
        $editor = Livewire::test(Desk::class)->call('openTicket', $ticket->id)->set('proposedField', 'Status')->call('propose')->assertHasErrors('proposedValue')
            ->set('proposedValue', 's-confirmed')->set('proposedField', 'Priority')->assertSet('proposedValue', '')->set('proposedField', 'Status')->set('proposedValue', 's-confirmed')->call('propose')->assertHasNoErrors();
        $fieldProposal = Proposal::latest('id')->first();
        $this->assertSame('update', $fieldProposal->kind);
        $api->shouldReceive('fresh')->once()->andReturn($issue);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'?fields=id,idReadable,customFields(id,name,value(id,name))', Mockery::on(fn ($data) => $data['customFields'][0]['value']['id'] === 's-confirmed'))->andReturn(['id' => $ticket->remote_id]);
        $editor->call('openProposal', $fieldProposal->id)->call('applyProposal')->assertHasNoErrors();
        $this->assertSame('applied', $fieldProposal->fresh()->state);
        $editor->set('proposedComment', 'Initial comment draft')->call('proposeComment');
        $commentDraft = Proposal::latest('id')->first();
        $api->shouldReceive('fresh')->once()->andReturn($issue);
        $api->shouldReceive('request')->once()->with('POST', 'issues/'.$ticket->remote_id.'/comments?fields=id,text,visibility(permittedGroups(id,name),permittedUsers(id,login))', ['text' => 'The exact content currently displayed.', 'visibility' => ['$type' => 'UnlimitedVisibility']])->andReturn(['id' => 'displayed-comment']);
        $editor->call('openProposal', $commentDraft->id)->set('proposalText', 'The exact content currently displayed.')->call('applyProposal');
        $this->assertSame('The exact content currently displayed.', $commentDraft->fresh()->data['text']);
        $this->assertSame('applied', $commentDraft->fresh()->state);
        $closingReply = 'We could not reproduce this issue during the investigation. There is no confirmed ongoing impact, so I suggest closing it for now. If it happens again, we can reopen it with the time, error message or screenshot, and the steps before the failure.';
        foreach (['Done', 'No Implementation'] as $status) {
            $current = $issue;
            $field = array_replace($issue['customFields'][0], ['value' => ['id' => $status, 'name' => $status]]);
            $paired = Proposal::create(['ticket_id' => $ticket->id, 'kind' => 'comment', 'baseline' => $issue, 'data' => ['text' => $closingReply, 'status_change' => $field]]);
            $statusCalls = 0;
            $api->shouldReceive('fresh')->andReturnUsing(function () use (&$current) {
                return $current;
            });
            $commentPath = 'issues/'.$ticket->remote_id.'/comments?fields=id,text,visibility(permittedGroups(id,name),permittedUsers(id,login))';
            $api->shouldReceive('request')->once()->ordered()->with('POST', $commentPath, ['text' => $closingReply, 'visibility' => ['$type' => 'UnlimitedVisibility']])->andThrow(new RuntimeException('Comment rejected', 422));
            $api->shouldReceive('request')->once()->ordered()->with('POST', $commentPath, ['text' => $closingReply, 'visibility' => ['$type' => 'UnlimitedVisibility']])->andReturnUsing(function () use (&$current, $closingReply, $status) {
                $comment = ['id' => 'decision-'.$status, 'text' => $closingReply, 'visibility' => ['$type' => 'UnlimitedVisibility']];
                $current['comments'][] = $comment;

                return $comment;
            });
            $api->shouldReceive('request')->once()->ordered()->with('POST', 'issues/'.$ticket->remote_id.'?fields=id,idReadable,customFields(id,name,value(id,name))', ['customFields' => [array_replace($field, ['value' => ['id' => $status]])]])->andReturnUsing(function () use (&$current, &$statusCalls, $field) {
                $statusCalls++;
                $current['customFields'][0] = $field;

                return ['id' => $current['id']];
            });
            app(Proposals::class)->apply($paired);
            $this->assertSame('failed', $paired->fresh()->state);
            $this->assertSame('Comment rejected', $paired->result);
            $this->assertSame($issue['customFields'][0], $current['customFields'][0]);
            $this->assertSame([], $current['comments']);
            $this->assertSame(0, $statusCalls);
            app(Proposals::class)->apply($paired);
            $this->assertSame('applied', $paired->fresh()->state);
            $this->assertSame($status, $current['customFields'][0]['value']['id']);
            $this->assertCount(1, $current['comments']);
            $this->assertSame(1, $statusCalls);
            $this->assertArrayNotHasKey('status_pending', json_decode($paired->result, true));
        }
    }

    public function test_manual_reminders_require_send_confirmation_and_support_future_gmail_sending(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-11-09 07:00:00', 'UTC'));
        $this->actingAs(User::factory()->create());
        Integration::create(['name' => 'youtrack', 'status' => 'connected', 'synced_at' => now()]);
        $issue = $this->issue();
        $anchor = ['id' => 'request-1', 'text' => 'Please confirm the affected record.', 'created' => now()->subDays(7)->getTimestampMs(), 'author' => ['id' => 'developer-1']];
        $issue['comments'] = [$anchor];
        $ticket = $this->ticket($issue);
        $desk = Livewire::test(Desk::class, ['section' => 'reminders'])->call('openEmailReminder', $ticket->id)->assertSet('manualSubject', 'REQ-1 Synthetic request 1')->assertSet('manualToName', 'Synthetic Reporter')->assertSee('Copy subject')->assertSee('Copy message')->assertSee('I sent this email');
        $reminderDom = new \DOMDocument;
        @$reminderDom->loadHTML($desk->html());
        $reminderXpath = new \DOMXPath($reminderDom);
        $this->assertSame(1, $reminderXpath->query('//footer[contains(@class,"dialog-actions")]/div/button[@form="email-reminder-form"]')->length);
        $this->assertSame(0, $reminderXpath->query('//footer[contains(@class,"dialog-actions")]/ancestor::form')->length);
        $desk->set('manualVerified', true)->set('manualTicketId', '')->assertSet('manualToEmail', '')->assertSet('manualToName', '')->assertSet('manualSubject', '')->assertSet('manualBody', '')->assertSet('manualVerified', false)->assertSee('Choose a ticket');
        $desk->set('manualTicketId', (string) $ticket->id)->assertSet('manualToEmail', 'reporter@example.test')->assertSet('manualSubject', 'REQ-1 Synthetic request 1');
        $originalDate = $desk->get('manualDueAt');
        $desk->call('useReminderMessage', 'question')->assertSet('manualSubject', 'REQ-1 Synthetic request 1')->assertSet('manualDueAt', $originalDate);
        $this->assertStringContainsString('reply to the open question', $desk->get('manualBody'));
        $this->assertStringContainsString($ticket->sourceUrl(), $desk->get('manualBody'));
        $desk->call('useReminderMessage', 'review');
        foreach ([1, 2, 3] as $days) {
            $desk->call('setReminderDate', $days)->assertSet('manualDueAt', now()->timezone('Africa/Kigali')->addDays($days)->setTime(9, 0)->format('Y-m-d\TH:i'));
        }
        $desk->set('manualToEmail', 'invalid')->call('saveEmailReminder')->assertHasErrors('manualToEmail')->set('manualToEmail', 'reporter@example.test');
        $desk->set('manualSubject', 'Missing ticket identifier')->call('saveEmailReminder')->assertHasErrors('manualVerified')->set('manualSubject', 'REQ-1 Synthetic request 1');
        $desk->call('saveEmailReminder')->assertHasErrors('manualVerified');
        $desk->set('manualVerified', true)->set('manualDueAt', '2026-11-12T09:00')->call('sendEmailReminder')->assertHasNoErrors()->assertSee('Not sent: Gmail sending is not connected yet');
        $rule = ReminderRule::whereJsonContains('channels', 'manual_email')->first();
        $this->assertSame('scheduled', $rule->status);
        $this->assertNull($rule->sent_at);
        $this->assertSame('2026-11-12 07:00', $rule->due_at->format('Y-m-d H:i'));
        $this->assertStringContainsString($ticket->sourceUrl(), $rule->template);
        $this->assertStringContainsString('Best regards,', $rule->template);
        $this->assertStringContainsString('[REQ-1]('.$ticket->sourceUrl().')', $rule->template);
        $this->assertStringContainsString("Best regards,  \nEddy", $rule->template);
        $this->assertDatabaseCount('deliveries', 0);
        $desk->call('openEmailReminder', $ticket->id)->assertSet('emailReminderId', $rule->id);
        $this->assertDatabaseCount('reminder_rules', 1);
        $notifications = Livewire::test(Desk::class)->assertViewHas('unreadReminderIds', fn ($ids) => $ids === []);
        $ticket->update(['version' => 'new-source-version']);
        $notifications->call('$refresh')->assertViewHas('unreadReminderIds', fn ($ids) => $ids === [$rule->id])->assertViewHas('notificationKeys', fn ($keys) => in_array('reminder:'.$rule->id.':'.$rule->fresh()->attentionVersion($ticket->fresh()->version), $keys, true));
        $notifications->call('openEmailReminder', null, $rule->id)->assertViewHas('unreadReminderIds', fn ($ids) => $ids === []);
        $notifications->call('openEmailReminder', null, $rule->id)->assertViewHas('unreadReminderIds', fn ($ids) => $ids === []);
        $this->assertSame('scheduled', $rule->fresh()->status);
        $this->travelTo($rule->due_at->addSecond());
        $notifications->call('$refresh')->assertViewHas('unreadReminderIds', fn ($ids) => $ids === [$rule->id])->assertViewHas('notificationKeys', fn ($keys) => in_array('reminder:'.$rule->id.':'.$rule->fresh()->attentionVersion($ticket->fresh()->version), $keys, true));
        $notifications->call('openEmailReminder', null, $rule->id)->assertViewHas('unreadReminderIds', fn ($ids) => $ids === []);
        $this->travelTo(Carbon::parse('2026-11-09 07:00:00', 'UTC'));
        $this->assertSame(1, (int) Livewire::test(Desk::class)->viewData('emailCounts')->unsent);
        $this->assertEquals(0, app(Reports::class)->summarize(30)['reporter_wait_hours']);
        Livewire::test(Desk::class)->assertSee('Your email follow-ups')->assertSee('Not sent')->assertSee($rule->subject);
        $desk->call('recordManualEmailSent')->assertHasNoErrors();
        $this->assertSame('waiting', $rule->fresh()->status);
        $this->assertNotNull($rule->fresh()->sent_at);
        $this->assertDatabaseHas('deliveries', ['reminder_rule_id' => $rule->id, 'status' => 'manual']);
        $sentMessage = $desk->get('manualBody');
        $desk->call('useReminderMessage', 'question')->assertSet('manualBody', $sentMessage)->assertSee('Its message is preserved');
        $this->assertSame(0, (int) Livewire::test(Desk::class)->viewData('emailCounts')->unsent);
        $rule->update(['due_at' => now()->subMinute()]);
        Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderAudience', 'me')->assertViewHas('manualRules', fn ($items) => $items->total() === 1)
            ->set('reminderAudience', 'assignee')->assertViewHas('manualRules', fn ($items) => $items->isEmpty())->assertViewHas('reminderViewCounts', fn ($counts) => (int) $counts->due === 0)
            ->set('reminderAudience', 'reporter')->assertViewHas('manualRules', fn ($items) => $items->total() === 1)->assertViewHas('reminderViewCounts', fn ($counts) => (int) $counts->due === 1);
        Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderFilter', 'due')->assertViewHas('manualRules', fn ($items) => $items->total() === 1)->assertSee('Due now');
        $desk->call('recordManualEmailSent');
        $this->assertDatabaseCount('deliveries', 1);
        $this->assertSame('Pending', $ticket->fresh()->status);
        $desk->set('manualBody', 'Edited after sending')->call('saveEmailReminder')->assertHasErrors('manualSubject');
        $this->assertNotSame('Edited after sending', $rule->fresh()->template);
        $desk->call('closeEmailReminder', $rule->id, 'reply');
        $this->assertSame('replied', $rule->fresh()->status);
        Livewire::test(Desk::class, ['section' => 'reminders'])->assertViewHas('manualRules', fn ($items) => $items->isEmpty())->set('reminderFilter', 'history')->assertViewHas('manualRules', fn ($items) => $items->total() === 1)
            ->set('reminderSearch', 'no matching reminder')->assertViewHas('manualRules', fn ($items) => $items->isEmpty());
        $replyDesk = Livewire::test(Desk::class)->call('openEmailReminder', $ticket->id)->set('manualVerified', true)->call('saveEmailReminder');
        $replyRule = ReminderRule::orderByDesc('id')->first();
        $this->travel(1)->minutes();
        $ticket->update(['comments' => [$anchor, ['id' => 'reply-1', 'text' => 'I still need more information.', 'created' => now()->getTimestampMs(), 'author' => ['id' => '1-1']]]]);
        Integration::where('name', 'youtrack')->update(['synced_at' => now()]);
        app(Reminders::class)->reviewManualReplies();
        $this->assertSame('review', $replyRule->fresh()->status);
        Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderFilter', 'review')->assertViewHas('manualRules', fn ($items) => $items->first()->id === $replyRule->id);
        $this->assertSame('Pending', $ticket->fresh()->status);
        Integration::create(['name' => 'gmail', 'secrets' => ['token' => ['access_token' => 'synthetic']], 'settings' => ['send_enabled' => true, 'scopes' => [GoogleGmail::GMAIL_READONLY, GoogleGmail::GMAIL_SEND]]]);
        $api = Mockery::mock(YouTrack::class);
        $api->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $api->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $currentIssue = $issue;
        $sourceFails = false;
        $api->shouldReceive('fresh')->andReturnUsing(function () use (&$currentIssue, &$sourceFails) {
            if ($sourceFails) {
                throw new RuntimeException('Synthetic access failure');
            }

            return $currentIssue;
        });
        $this->app->instance(YouTrack::class, $api);
        $gmail = Mockery::mock(Gmail::class)->makePartial();
        $gmail->shouldReceive('send')->once()->andReturn('accepted-1');
        $this->app->instance(Gmail::class, $gmail);
        $replyDesk->call('openEmailReminder', $ticket->id)->assertSet('emailReminderId', $replyRule->id)->call('closeEmailReminder', $replyRule->id, 'stop');
        $sendDesk = Livewire::test(Desk::class)->call('openEmailReminder', $ticket->id)->set('manualVerified', true)->call('sendEmailReminder')->assertHasNoErrors();
        $draftRule = ReminderRule::orderByDesc('id')->first();
        $sendDesk->assertSee('REMINDER_RECENT_SEND')->assertSee('3 days after that send');
        $this->assertNull($draftRule->sent_at);
        $this->assertDatabaseCount('deliveries', 1);
        $this->travelTo($rule->fresh()->sent_at->addDays(3)->subSecond());
        $sendDesk->call('sendEmailReminder')->assertSee('REMINDER_RECENT_SEND');
        $this->travel(1)->seconds();
        $checks = app(Reminders::class);
        foreach (['identity_unverified', 'ticket_resolved', 'reporter_changed', 'name_changed', 'address_changed', 'reporter_replied', 'conversation_changed', 'request_changed', 'source_unavailable'] as $reason) {
            $currentIssue = $issue;
            $sourceFails = $reason === 'source_unavailable';
            $draftRule->update(['status' => 'scheduled', 'identity_verified' => $reason !== 'identity_unverified', 'request_id' => 'manual:guard-case', 'evidence' => 'Local draft']);
            if ($reason === 'ticket_resolved') {
                $currentIssue['resolved'] = now()->getTimestampMs();
            }
            if ($reason === 'reporter_changed') {
                $currentIssue['reporter']['id'] = 'different-reporter';
            }
            if ($reason === 'name_changed') {
                $currentIssue['reporter']['fullName'] = 'Different Familyname';
            }
            if ($reason === 'address_changed') {
                $currentIssue['reporter']['email'] = 'different@example.test';
            }
            if (in_array($reason, ['reporter_replied', 'conversation_changed'], true)) {
                $currentIssue['comments'][] = ['id' => 'guard-comment', 'text' => 'A new response', 'created' => now()->getTimestampMs(), 'author' => ['id' => $reason === 'reporter_replied' ? $draftRule->recipient_id : 'another-developer']];
            }
            if ($reason === 'request_changed') {
                $draftRule->update(['request_id' => 'removed-request']);
            }
            try {
                $checks->checkBeforeSending($draftRule);
                $this->fail('Expected refusal: '.$reason);
            } catch (ReminderBlocked $exception) {
                $this->assertSame($reason, $exception->reasonCode);
                $this->assertStringContainsString('REMINDER_'.strtoupper($reason), $exception->getMessage());
            }
            $this->assertDatabaseCount('deliveries', 1);
        }
        $currentIssue = $issue;
        $sourceFails = false;
        $draftRule->update(['status' => 'scheduled', 'identity_verified' => true, 'request_id' => 'manual:ready']);
        $linkedReply = MailMessage::create(['remote_id' => 'guard-linked-reply', 'thread_id' => 'guard-thread', 'ticket_id' => $ticket->id, 'subject' => 'Synthetic reply', 'sender' => 'Synthetic Reporter <reporter@example.test>', 'body' => 'I replied', 'received_at' => now()]);
        $mailFails = false;
        $gmail->shouldReceive('thread')->with('guard-thread')->twice()->andReturnUsing(function () use (&$mailFails) {
            if ($mailFails) {
                throw new RuntimeException('Synthetic mail access failure');
            }
        });
        foreach (['email_replied', 'mail_unavailable'] as $reason) {
            $draftRule->update(['status' => 'scheduled']);
            $mailFails = $reason === 'mail_unavailable';
            try {
                $checks->checkBeforeSending($draftRule);
                $this->fail('Expected refusal: '.$reason);
            } catch (ReminderBlocked $exception) {
                $this->assertSame($reason, $exception->reasonCode);
            }
        }
        $linkedReply->delete();
        $currentIssue['updated'] = now()->getTimestampMs();
        $draftRule->update(['status' => 'scheduled']);
        $sendDesk->call('checkEmailReminder')->assertSee('Checks passed')->assertSet('problem', '');
        $this->assertDatabaseCount('deliveries', 1);
        $sendDesk->call('sendEmailReminder')->assertSet('problem', '');
        $sentRule = ReminderRule::orderByDesc('id')->first();
        $this->assertNotNull($sentRule->sent_at);
        $this->assertDatabaseHas('deliveries', ['reminder_rule_id' => $sentRule->id, 'status' => 'accepted', 'remote_id' => 'accepted-1']);
        $sendDesk->call('sendEmailReminder');
        $this->assertDatabaseCount('deliveries', 2);
        $sendDesk->call('closeEmailReminder', $sentRule->id, 'stop');
        $this->travel(3)->days();
        $currentIssue['updated'] = now()->getTimestampMs();
        $gmail->shouldReceive('send')->once()->andThrow(new ConnectionException('Synthetic timeout'));
        $uncertainDesk = Livewire::test(Desk::class)->call('openEmailReminder', $ticket->id)->set('manualVerified', true)->call('sendEmailReminder')->assertSee('Send outcome uncertain');
        $uncertain = ReminderRule::orderByDesc('id')->first();
        $this->assertNull($uncertain->sent_at);
        $this->assertDatabaseHas('deliveries', ['reminder_rule_id' => $uncertain->id, 'status' => 'uncertain']);
        $uncertainDesk->call('sendEmailReminder')->call('recordManualEmailSent');
        $this->assertDatabaseCount('deliveries', 3);
        $uncertainDesk->call('closeEmailReminder', $uncertain->id, 'stop')->call('openEmailReminder', $ticket->id)->assertSet('emailReminderId', $uncertain->id);
        $this->assertSame('review', $uncertain->fresh()->status);
        $gmail->shouldReceive('reconcile')->once()->andReturn('reconciled-1');
        $deliveryId = DB::table('deliveries')->where('reminder_rule_id', $uncertain->id)->value('id');
        $uncertainDesk->call('reconcileDelivery', $deliveryId);
        $this->assertDatabaseHas('deliveries', ['id' => $deliveryId, 'status' => 'accepted', 'remote_id' => 'reconciled-1']);
        $this->assertSame('review', $uncertain->fresh()->status);
        $replyDesk->call('closeEmailReminder', $replyRule->id, 'stop');
        $this->assertSame('stopped', $replyRule->fresh()->status);
        $ticket->update(['activities' => [
            ['id' => 'a1', 'timestamp' => now()->subDays(6)->getTimestampMs(), 'field' => ['name' => 'Status'], 'added' => [['name' => 'Confirmed']], 'removed' => [['name' => 'Pending']]],
            ['id' => 'a2', 'timestamp' => now()->subDays(2)->getTimestampMs(), 'field' => ['name' => 'Status'], 'added' => [['name' => 'Done']], 'removed' => [['name' => 'Being handled']]],
            ['id' => 'a3', 'timestamp' => now()->subDay()->getTimestampMs(), 'field' => ['name' => 'Status'], 'added' => [['name' => 'Pending']], 'removed' => [['name' => 'Done']]],
        ]]);
        $metrics = app(Reports::class)->summarize(30);
        $this->assertSame(1, $metrics['confirmed']);
        $this->assertSame(1, $metrics['completed']);
        $this->assertSame(1, $metrics['reopened']);
        $this->assertEquals(96, $metrics['development_hours']);
        $this->assertDatabaseCount('reminder_rules', 4);
        $replyTicket = $this->ticket($this->issue(55));
        $beforeSend = ['id' => 'before-send', 'created' => now()->subMinute()->getTimestampMs(), 'author' => $replyTicket->reporter, 'text' => 'An older answer.'];
        $replyTicket->update(['comments' => [$beforeSend]]);
        $future = ReminderRule::create(['ticket_id' => $replyTicket->id, 'request_id' => 'older-request-anchor', 'requested_at' => now()->subDays(5), 'sent_at' => now(), 'due_at' => now()->addDays(3), 'recipient_id' => $replyTicket->reporter['id'], 'recipient_name' => 'Synthetic Reporter', 'recipient_email' => 'reporter@example.test', 'identity_verified' => true, 'subject' => 'REQ-55', 'template' => 'Sent message '.$replyTicket->sourceUrl(), 'evidence' => 'Synthetic send', 'channels' => ['manual_email'], 'status' => 'waiting']);
        $mail = MailMessage::create(['remote_id' => 'future-check-reply', 'thread_id' => 'future-thread', 'ticket_id' => $replyTicket->id, 'subject' => 'REQ-55', 'sender' => 'Synthetic Reporter <reporter@example.test>', 'body' => 'Older email response.', 'received_at' => now()->subMinute()]);
        Integration::where('name', 'youtrack')->update(['synced_at' => now()]);
        app(Reminders::class)->reviewManualReplies();
        $this->assertSame('waiting', $future->fresh()->status, 'Replies predating this actual send do not trigger early review.');
        $afterSend = array_replace($beforeSend, ['id' => 'after-send', 'created' => now()->addMinute()->getTimestampMs(), 'text' => 'Everything is fine now.']);
        $replyTicket->update(['comments' => [$beforeSend, $afterSend]]);
        app(Reminders::class)->reviewManualReplies();
        $this->assertTrue($future->fresh()->replyReceived());
        $this->assertTrue($future->fresh()->due_at->isFuture());
        $review = Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderSearch', 'REQ-55')->set('reminderFilter', 'review')
            ->assertViewHas('reminderViewCounts', fn ($counts) => (int) $counts->due === 0 && (int) $counts->replies === 1)
            ->assertSee('Follow-up paused')->assertSee('Everything is fine now.')->set('reminderFilter', 'changes')->assertViewHas('manualRules', fn ($rows) => $rows->isEmpty())->set('reminderFilter', 'replies')->assertViewHas('manualRules', fn ($rows) => $rows->total() === 1)->call('readReminderReply', $future->id)->assertSet('ticketId', $replyTicket->id)->assertSet('ticketTab', 'conversation')->assertSet('showEmailReminder', false)
            ->call('openEmailReminder', null, $future->id)->assertSee('Mark reply reviewed')->assertSee('Paused next check');
        $this->assertSame('Pending', $replyTicket->fresh()->status);
        $this->withSession(['locale' => 'de']);
        app()->setLocale('de');
        Livewire::test(Desk::class, ['section' => 'reminders'])->call('openEmailReminder', null, $future->id)
            ->assertSee('Der Melder hat nach der Rückfrage kommentiert. Das Nachfassen ist pausiert; die Abnahme ist eine separate Entscheidung.');
        foreach ([...ReminderRule::REPLY_REASONS, 'Image unavailable', 'Ticket resolution or recipient changed. Review before any further contact.'] as $reason) {
            $this->assertNotSame($reason, __($reason, [], 'de'));
        }
        $this->withSession(['locale' => 'en']);
        app()->setLocale('en');
        $future->update(['due_at' => now()->subMinute()]);
        $review->call('$refresh')->assertSee('A reply has arrived. Read it now or return later; this follow-up is paused while the response awaits review.')
            ->assertDontSee('This reply arrived before your next check.')
            ->assertViewHas('reminderViewCounts', fn ($counts) => (int) $counts->due === 0 && (int) $counts->replies === 1);
        $replyTicket->update(['comments' => [$beforeSend]]);
        $future->refresh()->update(['status' => 'waiting', 'reason' => null]);
        $mail->update(['received_at' => now()->addMinutes(2), 'body' => 'Confirmed by linked email.']);
        app(Reminders::class)->reviewManualReplies();
        $this->assertSame(ReminderRule::REPLY_REASONS['reporter_email'], $future->fresh()->reason);
        $review->call('$refresh')->assertSee('Confirmed by linked email.')->call('closeEmailReminder', $future->id, 'reply');
        $this->assertSame('replied', $future->fresh()->status);
        $review->call('closeEmailReminder', $future->id, 'reply');
        $this->assertSame(1, DB::table('action_events')->where('event_key', 'reminder-closed:'.$future->id.':reply')->count());
        $this->assertSame('Pending', $replyTicket->fresh()->status);
        $doneRule = $future->replicate();
        $doneRule->request_id = 'manual:completed-local-check';
        $doneRule->status = 'waiting';
        $doneRule->reason = null;
        $doneRule->due_at = now()->subMinute();
        $doneRule->save();
        $deliveriesBeforeDone = DB::table('deliveries')->count();
        $review->call('openEmailReminder', null, $doneRule->id)->call('closeEmailReminder', $doneRule->id, 'done')->call('closeEmailReminder', $doneRule->id, 'done')->assertHasNoErrors()
            ->set('reminderFilter', 'history')->assertSee('Follow-up done');
        $this->assertSame('completed', $doneRule->fresh()->status);
        $this->assertSame($future->sent_at->toIso8601String(), $doneRule->fresh()->sent_at->toIso8601String());
        $this->assertSame($deliveriesBeforeDone, DB::table('deliveries')->count());
        $this->assertSame(1, DB::table('action_events')->where('event_key', 'reminder-closed:'.$doneRule->id.':done')->count());
        $this->assertTrue(app(Reports::class)->day(now()->timezone('Africa/Kigali')->toDateString())['events']->contains('action', 'Completed follow-up'));
        $this->assertSame('Pending', $replyTicket->fresh()->status);
        $waitingBefore = app(Reports::class)->summarize(30)['reporter_wait_hours'];
        $metricIssue = $this->issue(56);
        $metricIssue['comments'] = [['id' => 'deleted-response', 'author' => $metricIssue['reporter'], 'created' => now()->subHour()->getTimestampMs(), 'text' => 'Deleted response', 'deleted' => true]];
        $metricTicket = $this->ticket($metricIssue);
        ReminderRule::create(['ticket_id' => $metricTicket->id, 'request_id' => 'manual:waiting-metric', 'template' => 'Synthetic recorded send', 'requested_at' => now()->subDays(5), 'sent_at' => now()->subHours(2), 'due_at' => now()->addDays(3), 'recipient_id' => $metricIssue['reporter']['id'], 'evidence' => 'Draft prepared before sending', 'channels' => ['manual_email'], 'status' => 'waiting']);
        $this->assertEquals(round($waitingBefore + 2, 1), app(Reports::class)->summarize(30)['reporter_wait_hours'], 'Manual waiting starts when sent; a deleted response does not finish the wait.');
        $notificationRules = [];
        foreach (range(1, 100) as $number) {
            $notificationRules[] = ['ticket_id' => $metricTicket->id, 'request_id' => 'manual:performance-'.$number, 'template' => 'Synthetic reminder', 'requested_at' => now()->subHours(3), 'sent_at' => now()->subHours(2), 'due_at' => now()->addDays(3), 'recipient_id' => $metricIssue['reporter']['id'], 'evidence' => 'Synthetic notification batch', 'channels' => json_encode(['manual_email']), 'status' => 'waiting', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('reminder_rules')->insert($notificationRules);
        DB::enableQueryLog();
        app(Reminders::class)->reviewManualReplies();
        $notificationQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();
        $this->assertLessThanOrEqual(20, $notificationQueryCount, 'Reply review must prefetch per chunk rather than query per reminder.');
        $this->assertSame(100, ReminderRule::where('request_id', 'like', 'manual:performance-%')->where('status', 'waiting')->count());
        $ticketReminderCount = ReminderRule::count();
        $this->travelTo(Carbon::parse('2026-11-12T06:59:00Z'));
        $this->get('/follow-ups/new')->assertOk();
        $this->assertDatabaseCount('personal_reminders', 0);
        $personal = Livewire::test(Desk::class, ['workspace' => 'personal', 'reference' => 'new'])
            ->assertSet('personalInterval', 3)->call('savePersonalReminder')->assertHasErrors('personalTitle')
            ->set('personalTitle', 'Clarify accessory request')->set('personalName', 'Reporter Family')
            ->set('personalEmail', 'wrong address')->set('personalSource', 'javascript:alert(1)')->set('personalInterval', 0)
            ->call('savePersonalReminder')->assertHasErrors(['personalEmail', 'personalSource', 'personalInterval']);
        $this->withSession(['locale' => 'de']);
        app()->setLocale('de');
        Livewire::test(Desk::class, ['workspace' => 'personal', 'reference' => 'new'])->set('personalTitle', 'Rückfrage')->set('personalEmail', 'wrong address')
            ->call('savePersonalReminder')->assertHasErrors('personalEmail')->assertSee('Kontakt-E-Mail');
        $this->withSession(['locale' => 'en']);
        app()->setLocale('en');
        $personal->set('personalEmail', 'contact@example.test')->set('personalSource', 'https://mail.google.com/mail/u/0/#inbox/example')
            ->set('personalInterval', 3)->set('personalDueAt', '2026-11-13T09:00')->set('personalMessage', 'Which accessory is affected?')
            ->set('personalNotes', 'Original email: accessory order needs clarification.')->call('savePersonalReminder')->assertHasNoErrors();
        $followup = PersonalReminder::sole();
        $personal->assertNoRedirect()->assertDispatched('desk-workspace-saved', url: $personal->instance()->workspaceUrl('personal', $followup->id));
        $this->assertSame('open', $followup->status);
        $this->assertSame('2026-11-13T07:00:00+00:00', $followup->due_at->toIso8601String());
        $this->get('/follow-ups/'.$followup->id)->assertOk();
        $this->travelTo($followup->due_at->subSecond());
        Livewire::test(Desk::class)->assertViewHas('personalUnreadCount', 0);
        $this->travel(1)->seconds();
        Livewire::test(Desk::class)->assertViewHas('personalUnreadCount', 1)->assertViewHas('personalCounts', fn ($counts) => (int) $counts->due === 1);
        $personal = Livewire::test(Desk::class, ['workspace' => 'personal', 'reference' => (string) $followup->id])
            ->assertSet('personalMessage', 'Which accessory is affected?')->assertViewHas('personalUnreadCount', 0);
        $manualBefore = app(Reports::class)->day(now()->timezone('Africa/Kigali')->toDateString())['manual_sent'];
        $personal->call('savePersonalReminder', 'emailed')->assertHasNoErrors();
        $this->assertSame('waiting', $followup->fresh()->status);
        $this->assertSame('2026-11-16T07:00:00+00:00', $followup->fresh()->due_at->toIso8601String());
        $personal->call('savePersonalReminder', 'emailed');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Recorded manual email')->where('evidence->personal_reminder', $followup->id)->count());
        $this->assertSame($manualBefore + 1, app(Reports::class)->day(now()->timezone('Africa/Kigali')->toDateString())['manual_sent']);
        $this->travelTo($followup->fresh()->due_at);
        Livewire::test(Desk::class)->assertViewHas('personalUnreadCount', 1);
        $this->travel(47)->seconds();
        $personal->call('savePersonalReminder', 'reply')->assertSet('personalDueAt', now()->timezone('Africa/Kigali')->format('Y-m-d\TH:i'));
        $this->assertSame('replied', $followup->fresh()->status);
        $personal->call('savePersonalReminder', 'reply');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Recorded personal reply')->where('evidence->personal_reminder', $followup->id)->count());
        $personalEvents = DB::table('action_events')->where('evidence->personal_reminder', $followup->id)->count();
        $personal->call('savePersonalReminder');
        $this->assertSame($personalEvents, DB::table('action_events')->where('evidence->personal_reminder', $followup->id)->count(), 'Saving unchanged reply work must not record another activity.');
        Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderKind', 'personal')->set('personalFilter', 'replied')->assertViewHas('personalRules', fn ($rows) => $rows->total() === 1)
            ->set('personalSearch', 'no such topic')->assertViewHas('personalRules', fn ($rows) => $rows->isEmpty());
        $draftCount = Proposal::count();
        $personal->call('savePersonalReminder', 'draft')->assertRedirect(route('workspace.request', ['reference' => 'new', 'followup' => $followup->id]));
        $this->get(route('workspace.request', ['reference' => 'new', 'followup' => $followup->id]))->assertOk()->assertSee('Clarify accessory request')->assertSee('contact@example.test');
        $this->assertSame($draftCount, Proposal::count(), 'Preparing the request must not publish or save a proposal before review.');
        $lastContact = $followup->fresh()->last_contacted_at;
        $personal->call('savePersonalReminder', 'later');
        $this->assertTrue($followup->fresh()->last_contacted_at->eq($lastContact));
        $this->assertSame(now()->timezone('Africa/Kigali')->addDays(3)->setTime(9, 0)->utc()->toIso8601String(), $followup->fresh()->due_at->toIso8601String());
        $personal->call('savePersonalReminder', 'tomorrow');
        $this->assertSame(now()->timezone('Africa/Kigali')->addDay()->setTime(9, 0)->utc()->toIso8601String(), $followup->fresh()->due_at->toIso8601String());
        $personal->call('savePersonalReminder', 'done')->call('savePersonalReminder', 'done');
        $this->assertSame('completed', $followup->fresh()->status);
        $this->assertSame(1, DB::table('action_events')->where('action', 'Completed personal reminder')->where('evidence->personal_reminder', $followup->id)->count());
        Livewire::test(Desk::class)->assertViewHas('personalDue', fn ($rows) => $rows->isEmpty());
        $personal->call('savePersonalReminder', 'reopen');
        $this->assertSame('open', $followup->fresh()->status);
        $other = Livewire::test(Desk::class, ['workspace' => 'personal', 'reference' => 'new'])
            ->set('personalTitle', 'Call a manager')->call('savePersonalReminder')->assertHasNoErrors();
        $other->call('savePersonalReminder', 'contacted');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Recorded personal contact')->count());
        $rows = [];
        foreach (range(1, 35) as $index) {
            $rows[] = ['title' => 'Personal task '.$index, 'due_at' => now()->subMinute(), 'notes' => 'Searchable context '.$index, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('personal_reminders')->insert($rows);
        Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderKind', 'personal')->set('personalFilter', 'due')
            ->assertViewHas('personalRules', fn ($rows) => $rows->total() === 35)->assertViewHas('personalUnreadCount', 35)->assertViewHas('personalDue', fn ($rows) => $rows->count() === 8)->assertViewHas('notificationKeys', fn ($keys) => count(array_filter($keys, fn ($key) => str_starts_with($key, 'personal:'))) === 35)
            ->call('setPage', 2, 'personalPage')->assertViewHas('personalRules', fn ($rows) => $rows->currentPage() === 2)
            ->set('personalSearch', 'context 35')->assertViewHas('personalRules', fn ($rows) => $rows->currentPage() === 1 && $rows->total() === 1);
        $this->assertDatabaseCount('reminder_rules', $ticketReminderCount);
        $metricTicket->update(['assignee' => ['id' => 'dev-contact', 'fullName' => 'Developer Contact', 'email' => 'developer-contact@example.test']]);
        $ticketWorkspace = Livewire::test(Desk::class, ['workspace' => 'ticket', 'reference' => $metricTicket->identifier])
            ->assertSee('Remind me to contact reporter')->assertSee('Remind me to contact developer');
        $personalBefore = PersonalReminder::count();
        $deliveriesBefore = DB::table('deliveries')->count();
        $contactDraftsBefore = Proposal::count();
        foreach (['reporter', 'assignee'] as $role) {
            $url = $ticketWorkspace->instance()->ticketFollowupUrl($role);
            parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
            $person = $role === 'reporter' ? $metricTicket->reporter : $metricTicket->assignee;
            $contactReminder = Livewire::withQueryParams($parameters)->test(Desk::class, ['workspace' => 'personal', 'reference' => 'new'])
                ->assertSet('personalName', $person['fullName'])->assertSet('personalEmail', $person['email'])
                ->assertSet('personalOriginKey', 'ticket-contact:'.$role.':'.$metricTicket->id)
                ->assertSet('personalSource', route('workspace.ticket', ['reference' => $metricTicket->identifier]));
            $this->assertDatabaseCount('personal_reminders', $personalBefore);
            $contactReminder->call('savePersonalReminder')->call('savePersonalReminder')->assertHasNoErrors();
            $personalBefore++;
            $this->assertDatabaseCount('personal_reminders', $personalBefore);
            $savedContact = PersonalReminder::where('origin_key', 'ticket-contact:'.$role.':'.$metricTicket->id)->sole();
            $this->assertSame('open', $savedContact->status);
            $this->assertNull($savedContact->last_contacted_at);
            $this->assertStringContainsString('/follow-ups/'.$savedContact->id.'?', $ticketWorkspace->instance()->ticketFollowupUrl($role));
            Livewire::withQueryParams([])->test(Desk::class, ['section' => 'reminders'])->set('reminderKind', 'personal')->set('personalCategory', 'ticket-contact:'.$role.':')
                ->assertViewHas('personalRules', fn ($rows) => $rows->total() === 1 && $rows->first()->id === $savedContact->id);
            $this->assertSame(1, DB::table('action_events')->where('action', 'Saved personal reminder')->where('evidence->personal_reminder', $savedContact->id)->count());
            $contactReminder->call('savePersonalReminder', 'draft')->assertStatus(422);
        }
        $this->assertDatabaseCount('deliveries', $deliveriesBefore);
        $this->assertDatabaseCount('proposals', $contactDraftsBefore);
        $this->app->forgetInstance(Gmail::class);
        Integration::where('name', 'gmail')->delete();
        $sender = app(Gmail::class);
        $this->assertNull($sender->sendingChannel());
        Storage::disk('local')->put('smtp.json', '{broken json');
        Livewire::test(Desk::class, ['section' => 'settings'])->call('checkSmtpConnection')->assertSee('REMINDER_SMTP_CONFIG_INVALID');
        $password = 'abcd efgh ijkl mnop';
        Storage::disk('local')->put('smtp.json', json_encode(['username' => 'eddy@example.test', 'app_password' => $password]));
        $this->assertSame('smtp', $sender->sendingChannel());
        $this->assertSame('abcdefghijklmnop', $sender->smtpSettings()['password']);
        $this->assertSame('smtps', $sender->smtpSettings()['scheme']);
        $this->assertSame(465, $sender->smtpSettings()['port']);
        $transport = new class extends ArrayTransport
        {
            public ?TransportException $failure = null;

            public int $logins = 0;

            public int $disconnects = 0;

            public function start(): void
            {
                $this->logins++;
                if ($this->failure) {
                    throw $this->failure;
                }
            }

            public function stop(): void
            {
                $this->disconnects++;
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                if ($this->failure) {
                    throw $this->failure;
                }

                return parent::send($message, $envelope);
            }
        };
        Mail::extend('smtp', fn ($config) => $transport);
        $smtpSettings = Livewire::test(Desk::class, ['section' => 'settings'])->assertSee('SMTP configured')->assertDontSee($password)->assertDontSee('abcdefghijklmnop');
        $this->assertSame($transport, Mail::build($sender->smtpSettings())->getSymfonyTransport());
        $smtpSettings->call('checkSmtpConnection')->assertSet('problem', '')->assertSet('notice', 'SMTP login succeeded. No email was sent.')->assertSee('SMTP login succeeded.')->assertSee('No email was sent.');
        $this->assertCount(0, $transport->messages());
        $this->assertSame(1, $transport->logins);
        $this->assertSame(1, $transport->disconnects);
        $transport->failure = new TransportException('Synthetic login refusal with private content', 535);
        $smtpSettings->call('checkSmtpConnection')->assertSee('REMINDER_SMTP_CONNECTION_FAILED')->assertSee('535')->assertDontSee('private content');
        $this->assertSame(2, $transport->disconnects);
        $transport->failure = null;
        $image = Workspace::image(UploadedFile::fake()->image('smtp-proof.png'));
        $smtpIssue = $this->issue(80) + ['comments' => []];
        $smtpTicket = $this->ticket($smtpIssue);
        $currentIssue = $smtpIssue;
        $smtpRule = ReminderRule::create(['ticket_id' => $smtpTicket->id, 'request_id' => 'manual:smtp-success', 'requested_at' => now(), 'due_at' => now()->addDays(3), 'recipient_id' => $smtpIssue['reporter']['id'], 'recipient_name' => $smtpIssue['reporter']['fullName'], 'recipient_email' => $smtpIssue['reporter']['email'], 'identity_verified' => true, 'subject' => 'REQ-80 SMTP check', 'template' => '[REQ-80]('.$smtpTicket->sourceUrl().")\n\n![Proof](".$image['url'].")\n\nBest regards,  \nEddy", 'evidence' => 'Synthetic draft', 'channels' => ['manual_email'], 'status' => 'scheduled']);
        $this->assertSame('smtp', app(Reminders::class)->sendManual($smtpRule));
        $this->assertSame('waiting', $smtpRule->fresh()->status);
        $this->assertDatabaseHas('deliveries', ['reminder_rule_id' => $smtpRule->id, 'channel' => 'smtp', 'status' => 'accepted']);
        $email = $transport->messages()->last()->getOriginalMessage();
        $this->assertSame('eddy@example.test', $email->getFrom()[0]->getAddress());
        $this->assertStringContainsString('href="'.$smtpTicket->sourceUrl().'">REQ-80</a>', $email->getHtmlBody());
        $this->assertStringNotContainsString('('.$smtpTicket->sourceUrl().')', $email->getHtmlBody());
        $this->assertStringContainsString($smtpTicket->sourceUrl(), $email->getTextBody());
        $this->assertStringContainsString("Best regards,\nEddy", $email->getTextBody());
        $this->assertStringContainsString('cid:', $email->getHtmlBody());
        $this->assertStringNotContainsString('/media/', $email->toString());
        $this->assertSame('bildau-manual-reminder-'.$smtpRule->id.'@product-desk.local', $email->getHeaders()->get('Message-ID')->getId());
        $this->assertDatabaseHas('action_events', ['event_key' => 'api-email:'.$smtpRule->id, 'result' => 'SMTP accepted']);
        $smtpDay = app(Reports::class)->day(now()->timezone('Africa/Kigali')->toDateString());
        $this->assertTrue($smtpDay['events']->contains('event_key', 'api-email:'.$smtpRule->id));
        $this->assertGreaterThanOrEqual(1, $smtpDay['api_sent']);
        Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderSearch', 'REQ-80')->set('reminderFilter', 'sent_today')->assertSee('SMTP accepted');
        try {
            app(Reminders::class)->sendManual($smtpRule);
            $this->fail('SMTP duplicate was accepted');
        } catch (ReminderBlocked $error) {
            $this->assertSame('recent_send', $error->reasonCode);
        }
        $this->assertCount(1, $transport->messages());
        foreach ([535 => 'smtp_rejected', 0 => 'smtp_uncertain'] as $code => $reason) {
            $number = $code ? 81 : 82;
            $currentIssue = $this->issue($number) + ['comments' => []];
            $newTicket = $this->ticket($currentIssue);
            $attempt = $smtpRule->replicate();
            $attempt->fill(['ticket_id' => $newTicket->id, 'request_id' => 'manual:smtp-'.$code, 'sent_at' => null, 'status' => 'scheduled', 'subject' => 'REQ-'.$number, 'template' => $newTicket->sourceUrl()])->save();
            $transport->failure = new TransportException('Synthetic SMTP failure with secret content', $code);
            try {
                app(Reminders::class)->sendManual($attempt);
                $this->fail('SMTP failure was accepted');
            } catch (ReminderBlocked $error) {
                $this->assertSame($reason, $error->reasonCode);
                $this->assertStringNotContainsString('secret content', $error->getMessage());
            }
            $this->assertNull($attempt->fresh()->sent_at);
            $this->assertDatabaseHas('deliveries', ['reminder_rule_id' => $attempt->id, 'channel' => 'smtp', 'status' => $code ? 'failed' : 'uncertain']);
            if (! $code) {
                $uncertainDelivery = DB::table('deliveries')->where('reminder_rule_id', $attempt->id)->value('id');
                Livewire::test(Desk::class)->call('reconcileDelivery', $uncertainDelivery)->assertSee('SMTP cannot search Sent mail.');
                try {
                    app(Reminders::class)->sendManual($attempt);
                    $this->fail('Uncertain SMTP attempt was retried');
                } catch (ReminderBlocked $error) {
                    $this->assertSame('uncertain_send', $error->reasonCode);
                }
            }
        }
        $this->assertCount(1, $transport->messages());
        Storage::disk('local')->put('smtp.json', json_encode(['username' => 'eddy@example.test', 'app_password' => '']));
        $this->assertNull($sender->sendingChannel());
        $this->travelTo(Carbon::parse('2026-11-20 07:00 UTC'));
        $weekend = Livewire::test(Desk::class)->call('openPersonalReminder')
            ->assertSet('personalDueAt', '2026-11-23T09:00')
            ->set('personalTitle', 'Weekday contact')->set('personalDueAt', '2026-11-21T14:30')
            ->call('savePersonalReminder')->assertHasNoErrors()->assertSet('personalDueAt', '2026-11-23T14:30');
        $weekendReminder = PersonalReminder::where('title', 'Weekday contact')->sole();
        $weekendEmailForm = Livewire::test(Desk::class)->call('openEmailReminder', $ticket->id)->call('setReminderDate', 1)
            ->assertSet('manualDueAt', '2026-11-23T09:00')->set('manualDueAt', '2026-11-22T16:45')
            ->set('manualVerified', true)->call('saveEmailReminder')->assertHasNoErrors()->assertSet('manualDueAt', '2026-11-23T16:45');
        $this->assertSame('2026-11-23 14:45:00', ReminderRule::findOrFail($weekendEmailForm->get('emailReminderId'))->due_at->toDateTimeString());
        $this->assertSame('2026-11-23 09:00', Reminders::workingDate(Carbon::parse('2026-11-19 09:00', 'Africa/Kigali')->addDays(3))->format('Y-m-d H:i'));
        $this->assertSame('2026-11-23 01:00', Reminders::workingDate(Carbon::parse('2026-11-22 23:00 UTC'))->format('Y-m-d H:i'));

        $weekend->call('savePersonalReminder', 'tomorrow')->assertSet('personalDueAt', '2026-11-23T09:00');
        $weekendReminder->refresh()->update(['due_at' => now()->subMinute()]);
        $weekendEmail = $rule->replicate();
        $weekendEmail->fill(['request_id' => 'weekend-followup', 'status' => 'waiting', 'due_at' => now()->subMinute(), 'sent_at' => now()->subDay()])->save();
        $sentAt = $weekendEmail->sent_at;
        foreach (['2026-11-20 22:00 UTC', '2026-11-22 21:59 UTC'] as $date) {
            $this->travelTo(Carbon::parse($date));
            Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderKind', 'personal')->set('personalFilter', 'due')
                ->assertViewHas('personalUnreadCount', 0)->assertViewHas('personalRules', fn ($rows) => $rows->isEmpty())
                ->assertViewHas('personalCounts', fn ($counts) => (int) $counts->due === 0)
                ->assertViewHas('emailCounts', fn ($counts) => (int) $counts->due === 0)
                ->assertViewHas('standupDue', fn ($rows) => $rows->isEmpty())
                ->assertViewHas('notificationKeys', fn ($keys) => ! collect($keys)->contains(fn ($key) => str_starts_with($key, 'personal:') || str_starts_with($key, 'reminder:')));
            $this->assertSame(0, app(Reports::class)->observeDay()->latest['due']);
        }
        $this->travelTo(Carbon::parse('2026-11-23 07:00 UTC'));
        Livewire::test(Desk::class, ['section' => 'reminders'])->set('reminderKind', 'personal')->set('personalSearch', 'Weekday contact')->set('personalFilter', 'due')->assertViewHas('personalRules', fn ($rows) => $rows->total() === 1);
        $this->assertTrue(ReminderRule::whereKey($weekendEmail->id)->due()->exists());
        $this->assertTrue($weekendEmail->fresh()->sent_at->eq($sentAt));
        $this->assertSame('2026-11-22 23:00', Reminders::workingDate(Carbon::parse('2026-11-22 23:00 UTC'))->utc()->format('Y-m-d H:i'), 'Monday in Kigali must not be moved again.');
        Http::assertNothingSent();
    }

    public function test_scheduled_reminders_use_reviewed_owners_and_never_repeat_before_the_interval_or_after_replies(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        $this->travelTo(Carbon::parse('2026-11-10 07:00:00 UTC'));
        $issues = [];
        $tickets = [];
        $developer = ['id' => '1-2', 'fullName' => 'Synthetic Developer', 'email' => 'dev@example.test'];
        foreach ([90 => 'Waiting for review', 91 => 'Confirmed', 92 => 'Being handled', 93 => 'IT verification', 94 => 'Examination'] as $number => $status) {
            $issue = $this->issue($number);
            $issue['updated'] = now()->subDays(5)->getTimestampMs();
            $issue['customFields'][0]['value']['name'] = $status;
            $issue['customFields'][] = ['name' => 'Assignee', 'value' => $developer];
            $issue['comments'] = [['id' => 'request-'.$number, 'text' => 'Please add an update.', 'created' => now()->subDays(5)->getTimestampMs(), 'author' => ['id' => 'owner', 'fullName' => 'Eddy']]];
            $issue['tags'] = [];
            $issues[$issue['idReadable']] = $issue;
            $tickets[$number] = $this->ticket($issue);
        }
        $pauseDuringSource = null;
        $sourceCalls = 0;
        $source = Mockery::mock(YouTrack::class)->makePartial();
        $source->shouldReceive('fresh')->andReturnUsing(function ($id) use (&$issues, &$pauseDuringSource, &$sourceCalls) {
            $sourceCalls++;
            if ($pauseDuringSource) {
                $pauseDuringSource();
                $pauseDuringSource = null;
            }

            return $issues[$id];
        });
        $this->app->instance(YouTrack::class, $source);
        $mailbox = ['account' => 'eddy@example.test', 'messages' => []];
        $failure = false;
        $pauseDuringRead = null;
        $gmail = Mockery::mock(Gmail::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $gmail->shouldReceive('reminderMailboxHeaders')->andReturnUsing(function () use (&$mailbox, &$failure, &$pauseDuringRead) {
            if ($failure) {
                throw new ReminderBlocked('schedule_mail_unavailable');
            }

            if ($pauseDuringRead) {
                $pauseDuringRead();
                $pauseDuringRead = null;
            }

            return $mailbox;
        });
        $this->app->instance(Gmail::class, $gmail);
        Storage::disk('local')->put('smtp.json', json_encode(['username' => 'eddy@example.test', 'app_password' => 'synthetic-app-password']));
        $transport = new ArrayTransport;
        Mail::extend('smtp', fn () => $transport);
        $service = app(Reminders::class);
        $ids = array_map(fn ($ticket) => $ticket->id, $tickets);
        $ui = Livewire::test(ReminderSchedules::class)->call('newSchedule')
            ->set('name', 'Reporter and developer follow-up')->set('purpose', 'Check the unanswered next step')
            ->set('ticketIds', array_values($ids))->call('previewSchedule')->assertHasNoErrors();
        $preview = $ui->get('preview');
        $this->assertTrue($preview[$ids[90]]['eligible']);
        $this->assertSame('reporter', $preview[$ids[90]]['role']);
        foreach ([91, 92, 93] as $number) {
            $this->assertSame('assignee', $preview[$ids[$number]]['role']);
            $this->assertTrue($preview[$ids[$number]]['eligible']);
        }
        $this->assertFalse($preview[$ids[94]]['eligible']);
        $this->assertStringContainsString('SCHEDULE_OWNER_UNKNOWN', $preview[$ids[94]]['reason']);
        $ui->call('saveSchedule')->assertHasErrors(['verified']);
        $ui->set('ticketIds', [$ids[90]])->call('previewSchedule')->set('verified', true)->call('saveSchedule')->assertHasNoErrors()->assertSet('editing', false);
        $schedule = ReminderSchedule::firstOrFail();
        $this->assertTrue($schedule->enabled);
        $this->assertSame('prepare', $schedule->mode);
        $this->assertSame(0, $transport->messages()->count());
        $this->assertSame('2026-11-11 07:00:00', $schedule->next_run_at->toDateTimeString());
        $schedule->update(['next_run_at' => now()]);
        $this->assertTrue($service->runSchedule($schedule));
        $rule = ReminderRule::where('reminder_schedule_id', $schedule->id)->firstOrFail();
        $this->assertNull($rule->sent_at);
        $this->assertSame('Check the unanswered next step', $rule->evidence);
        $schedule->update(['next_run_at' => now()]);
        $service->runSchedule($schedule);
        $this->assertDatabaseCount('reminder_rules', 1);
        $this->assertStringContainsString('SCHEDULE_PENDING', $schedule->fresh()->outcomes[$ids[90]]['reason']);
        $service->recordManualSent($rule);
        $schedule->update(['next_run_at' => now()]);
        $service->runSchedule($schedule);
        $this->assertDatabaseCount('reminder_rules', 1);
        $this->assertNull(ReminderRule::whereKey($rule->id)->value('reason'));
        $this->travel(3)->days();
        $schedule->update(['next_run_at' => now()]);
        $service->runSchedule($schedule);
        $this->assertSame(2, ReminderRule::count(), json_encode($schedule->fresh()->outcomes));
        $second = ReminderRule::latest('id')->first();
        $this->assertNotEquals($rule->id, $second->id);
        $this->assertSame($rule->template, $second->template);
        $this->assertSame(0, $transport->messages()->count());
        $service->sendManual($second);
        $this->assertSame(1, $transport->messages()->count());
        $this->assertDatabaseHas('deliveries', ['reminder_rule_id' => $second->id, 'channel' => 'smtp', 'status' => 'accepted']);
        $this->assertDatabaseHas('action_events', ['event_key' => 'api-email:'.$second->id]);
        $schedule->update(['mode' => 'send']);
        $this->travel(3)->days();
        $schedule->update(['next_run_at' => now()]);
        $service->runSchedule($schedule);
        $this->assertSame(2, $transport->messages()->count(), 'An explicitly approved recurring schedule may repeat after silence.');
        $schedule->update(['next_run_at' => now()]);
        $service->runSchedule($schedule);
        $this->assertSame(2, $transport->messages()->count(), 'The exact repeat interval applies across repeated job execution.');
        $this->travel(3)->days();
        $mailbox['messages'] = [['from' => 'reporter@example.test', 'at' => now()->subHour()->timestamp]];
        $schedule->update(['next_run_at' => now()]);
        $service->runSchedule($schedule);
        $this->assertSame(2, $transport->messages()->count());
        $this->assertStringContainsString('RECIPIENT_EMAIL_REPLIED', $schedule->fresh()->outcomes[$ids[90]]['reason']);
        $blocked = ReminderRule::latest('id')->first();
        $blocked->update(['status' => 'stopped']);
        $schedule->update(['next_run_at' => now()]);
        $service->runSchedule($schedule);
        $this->assertStringContainsString('SCHEDULE_FOLLOWUP_CLOSED', $schedule->fresh()->outcomes[$ids[90]]['reason']);
        $this->assertSame(2, $transport->messages()->count());
        $mailbox['messages'] = [['from' => 'Eddy <eddy@example.test>', 'at' => now()->subDay()->timestamp]];
        try {
            $gmail->checkReminderMailbox($tickets[90], 'reporter@example.test', now()->subDays(5), 3);
            $this->fail('Mail sent outside the dashboard must stop duplicate contact.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('schedule_mail_sent', $error->reasonCode);
        }
        $failure = true;
        try {
            $gmail->checkReminderMailbox($tickets[90], 'reporter@example.test', now()->subDays(5), 3);
            $this->fail('An unavailable mailbox must stop scheduled sending.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('schedule_mail_unavailable', $error->reasonCode);
        }
        $failure = false;
        $mailbox['messages'] = [];
        $ui->call('newSchedule', $schedule->id)->call('previewSchedule')->set('verified', true)->call('saveSchedule')->assertSet('problem', '');
        $issues['REQ-90']['comments'][] = ['id' => 'new-reply', 'text' => 'We still need a correction.', 'created' => now()->getTimestampMs(), 'author' => $issues['REQ-90']['reporter']];
        $schedule->refresh()->update(['next_run_at' => now()]);
        $service->runSchedule($schedule);
        $this->assertStringContainsString('SCHEDULE_CONTEXT_CHANGED', $schedule->fresh()->outcomes[$ids[90]]['reason']);
        $this->assertSame(2, $transport->messages()->count());
        $ui->call('pauseSchedule', $schedule->id)->assertSee('Schedule paused');
        $schedule->refresh();
        $this->assertFalse($schedule->enabled);
        $this->assertTrue($service->runSchedule($schedule));
        $this->assertDatabaseCount('deliveries', 3);
        $this->assertTrue(Ticket::whereKey($ids[90])->reminderActivity('new')->exists(), 'New source activity returns reminded tickets to actionable lists.');
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertSame(0, DB::table('ai_reviews')->count(), 'Scheduled checks consume no AI tokens.');
        $background = app(Reports::class)->day('2026-11-16');
        $this->assertTrue($background['scheduled_events']->contains('action', 'Sent confirmation email'));
        $this->assertStringContainsString('Scheduled follow-up activity', app(Reports::class)->dailySummary($background));
        $responses = new MockHandler([
            new Response(200, [], json_encode(['emailAddress' => 'eddy@example.test'])),
            new Response(200, [], json_encode(['messages' => []])),
            new Response(200, [], json_encode(['emailAddress' => 'eddy@example.test'])),
            new Response(200, [], json_encode(['messages' => [['id' => 'mail-reply']]])),
            new Response(200, [], json_encode(['internalDate' => (string) now()->getTimestampMs(), 'payload' => ['headers' => [['name' => 'From', 'value' => 'reporter@example.test']]]])),
            new Response(503, [], '{}'),
        ]);
        $requests = [];
        $stack = HandlerStack::create($responses);
        $stack->push(Middleware::history($requests));
        $client = new Client;
        $client->setHttpClient(new HttpClient(['handler' => $stack]));
        $api = new GoogleGmail($client);
        $oauth = Mockery::mock(Gmail::class)->makePartial();
        $oauth->shouldReceive('service')->andReturn($api);
        $oauth->shouldReceive('sendingChannel')->andReturn('gmail');
        Storage::disk('local')->delete('smtp.json');
        $oauth->checkReminderMailbox($tickets[90], 'reporter@example.test', now()->subDays(5), 3);
        try {
            $oauth->checkReminderMailbox($tickets[90], 'reporter@example.test', now()->subDays(5), 3);
            $this->fail('The Gmail read connection must refuse a fresh recipient reply.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('recipient_email_replied', $error->reasonCode);
        }
        try {
            $oauth->checkReminderMailbox($tickets[90], 'reporter@example.test', now()->subDays(5), 3);
            $this->fail('A Google API failure must not be treated as no reply.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('schedule_mail_unavailable', $error->reasonCode);
        }
        foreach ($requests as $request) {
            $this->assertSame('GET', $request['request']->getMethod());
        }
        $this->assertStringContainsString('after%3A', (string) $requests[1]['request']->getUri());
        $this->assertStringContainsString('format=metadata', (string) $requests[4]['request']->getUri());
        Integration::updateOrCreate(['name' => 'gmail'], ['settings' => ['email' => 'eddy@example.test']]);
        $responses->append(new Response(200, [], json_encode(['emailAddress' => 'different@example.test'])));
        try {
            $oauth->checkReminderReadConnection();
            $this->fail('The read connection must match the configured sending account.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('schedule_mail_unavailable', $error->reasonCode);
        }

        $ui->call('newSchedule')->set('name', 'Internal developer follow-up')->set('ticketIds', [$ids[92], $ids[93]])->call('previewSchedule')->set('verified', true)->call('saveSchedule')->assertHasNoErrors();
        $cohort = ReminderSchedule::latest('id')->first();
        $cohort->update(['next_run_at' => now()]);
        $before = ReminderRule::count();
        (new RunReminderSchedule($cohort->id))->handle($service);
        $this->assertSame(1, $cohort->fresh()->cursor, 'A completed ticket is checkpointed before the next job reservation.');
        $this->assertSame($before + 1, ReminderRule::count());
        (new RunReminderSchedule($cohort->id))->handle($service);
        $this->assertSame(0, $cohort->fresh()->cursor);
        $this->assertTrue($cohort->fresh()->next_run_at->isFuture());
        $this->assertSame($before + 2, ReminderRule::count());
        (new RunReminderSchedule($cohort->id))->handle($service);
        $this->assertSame($before + 2, ReminderRule::count(), 'Restarting the completed job must not replay that day.');
        Queue::fake([RunReminderSchedule::class]);
        $cohort->refresh()->update(['next_run_at' => now()]);
        (new SyncWorkspace)->handle($source, $gmail, $service);
        Queue::assertPushed(RunReminderSchedule::class, fn ($job) => $job->scheduleId === $cohort->id);
        $this->assertLessThan(config('queue.connections.database.retry_after'), (new RunReminderSchedule($cohort->id))->timeout);
        Storage::disk('local')->put('smtp.json', json_encode(['username' => 'eddy@example.test', 'app_password' => 'synthetic-password', 'imap_read_enabled' => true, 'imap_mailbox' => "invalid}\n"]));
        try {
            (new Gmail)->checkReminderReadConnection();
            $this->fail('An invalid IMAP folder must be refused without connecting.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('schedule_mail_unavailable', $error->reasonCode);
        }

        $prototype = array_diff_key($cohort->getAttributes(), ['id' => true]);
        DB::table('reminder_schedules')->insert(array_map(fn ($number) => [...$prototype, 'name' => 'Global pause '.$number, 'enabled' => $number !== 11], range(1, 11)));
        $personal = PersonalReminder::create(['title' => 'Keep my personal follow-up', 'due_at' => now()->addDay()]);
        $rulesBeforePause = ReminderRule::count();
        $deliveriesBeforePause = DB::table('deliveries')->count();
        $pauseUi = Livewire::test(ReminderSchedules::class)->assertViewHas('activeScheduleCount', 11)->call('pauseAllSchedules')
            ->assertSet('problem', '')->assertSee('All schedules paused (11).')->assertViewHas('activeScheduleCount', 0);
        $this->assertSame(0, ReminderSchedule::where('enabled', true)->count(), 'Global pause includes schedules beyond the current page.');
        $this->assertSame($rulesBeforePause, ReminderRule::count());
        $this->assertSame($deliveriesBeforePause, DB::table('deliveries')->count());
        $this->assertSame('open', $personal->fresh()->status);
        $this->assertSame(1, DB::table('action_events')->where('action', 'Paused all reminder schedules')->count());
        $pauseUi->call('pauseAllSchedules')->assertSee('There are no active schedules to pause.');
        $this->assertSame(1, DB::table('action_events')->where('action', 'Paused all reminder schedules')->count(), 'Repeated pause is a no-op.');
        (new RunReminderSchedule($cohort->id))->handle($service);
        $this->assertSame($rulesBeforePause, ReminderRule::count(), 'An already queued job cannot prepare a draft after global pause.');
        $attempt = ReminderRule::where('reminder_schedule_id', $cohort->id)->whereNull('sent_at')->firstOrFail();
        try {
            $service->checkBeforeSending($attempt);
            $this->fail('A paused schedule must explain why sending is unavailable.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('schedule_paused', $error->reasonCode);
        }
        $cohort->refresh()->update(['enabled' => true]);
        Storage::disk('local')->put('smtp.json', json_encode(['username' => 'eddy@example.test', 'app_password' => 'synthetic-password']));
        $pauseDuringRead = fn () => $pauseUi->call('pauseAllSchedules');
        $capturedBeforePause = $transport->messages()->count();
        try {
            $service->sendManual($attempt);
            $this->fail('Pausing while the inbox check is running must prevent the dispatch claim.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('schedule_paused', $error->reasonCode);
        }
        $this->assertSame($capturedBeforePause, $transport->messages()->count());
        $this->assertSame($deliveriesBeforePause, DB::table('deliveries')->count());
        $this->assertNull($attempt->fresh()->sent_at);

        $ui->call('newSchedule')->set('name', 'Pause during source check')->set('ticketIds', [$ids[91]])
            ->call('previewSchedule')->set('verified', true)->call('saveSchedule')->assertHasNoErrors();
        $checking = ReminderSchedule::where('name', 'Pause during source check')->firstOrFail();
        $checking->update(['next_run_at' => now()]);
        $pauseDuringSource = fn () => $pauseUi->call('pauseAllSchedules');
        $service->runSchedule($checking);
        $this->assertSame($rulesBeforePause, ReminderRule::count(), 'Pausing during a source check prevents a new draft.');
        $this->assertFalse($checking->fresh()->enabled);
        $this->assertStringContainsString('SCHEDULE_PAUSED', $checking->fresh()->outcomes[$ids[91]]['reason']);
        $this->assertSame($deliveriesBeforePause, DB::table('deliveries')->count());
        $checking->refresh()->update(['enabled' => true, 'next_run_at' => Carbon::parse('2026-11-13 07:00 UTC'), 'cursor' => 0]);
        $beforeWeekendCalls = $sourceCalls;
        $outcomes = $checking->fresh()->outcomes;
        $checks = $checking->fresh()->checked_at;
        $this->travelTo(Carbon::parse('2026-11-13 22:01 UTC'));
        $this->assertTrue(now()->timezone('Africa/Kigali')->isWeekend());
        $this->assertTrue($checking->fresh()->enabled);
        $this->assertFalse($checking->fresh()->next_run_at->isFuture(), now()->toIso8601String().' / '.$checking->fresh()->next_run_at->toIso8601String());
        $this->assertTrue($service->runSchedule($checking));
        $this->assertSame('2026-11-16', $checking->fresh()->next_run_at->timezone('Africa/Kigali')->toDateString());
        $this->assertSame($beforeWeekendCalls, $sourceCalls, 'Weekend deferral must happen before any source lookup.');
        $this->assertSame($outcomes, $checking->fresh()->outcomes);
        $this->assertSame($capturedBeforePause, $transport->messages()->count());
        $this->assertTrue($checking->fresh()->checked_at->eq($checks));
        $this->assertSame(0, $checking->fresh()->cursor);
        $this->assertSame($rulesBeforePause, ReminderRule::count());
        $this->assertSame($deliveriesBeforePause, DB::table('deliveries')->count());
        $checking->update(['next_run_at' => Carbon::parse('2026-11-15 07:00 UTC')]);
        $this->assertSame('2026-11-16 07:00', $checking->fresh()->next_run_at->utc()->format('Y-m-d H:i'));
        try {
            $service->assertSchedule($attempt, $tickets[91], $issues['REQ-91']);
            $this->fail('Scheduled sending on a Kigali weekend must be refused.');
        } catch (ReminderBlocked $error) {
            $this->assertSame('schedule_weekend', $error->reasonCode);
        }
    }

    public function test_qa_handoffs_and_imports_keep_merge_prerequisites_and_compute_required_check_verdicts(): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $issue = $this->issue();
        $issue['comments'] = [
            ['id' => 'requirement', 'text' => 'Highlight the default option. See annotated evidence.png.', 'attachments' => [['id' => 'file-1', 'name' => 'evidence.png']]],
            ['id' => 'deleted', 'text' => 'Obsolete expectation', 'deleted' => true],
        ];
        $ticket = $this->ticket($issue);
        $service = app(Handoffs::class);
        $prompt = $service->prepare($ticket, 'acceptance', 'Verify production behavior.');
        foreach (['REQ-1', 'Windows App', 'Start with local verification', 'optional read-only PROD', 'global qa-ticket skill', 'merge', 'does not inherit'] as $phrase) {
            $this->assertStringContainsString($phrase, $prompt);
        }
        $this->assertStringStartsWith('$qa-ticket', $prompt);
        foreach (['last resort', 'A missing tool, local record or permission is a tooling gap, not a reporter question', 'Do not require another reporter reply for a clear routine fix', 'pending, close, clarify', 'Use very easy English'] as $rule) {
            $this->assertStringContainsString($rule, $prompt);
        }
        foreach (['headless browser', 'references/local-database-snapshots.md', 'references/database.md', 'references/local-write-verification.md', 'keep the authorized remote source read-only and retain its actual environment label', "starting it requires the owner's request", 'runtime permissions'] as $phrase) {
            $this->assertStringContainsString($phrase, $prompt);
        }
        parse_str(parse_url($service->codexLink($ticket, 'acceptance', 'Verify locally.'), PHP_URL_QUERY), $handoffParameters);
        $this->assertStringStartsWith('$qa-ticket', $handoffParameters['prompt']);
        $this->assertStringContainsString('headless browser', $handoffParameters['prompt']);
        $this->assertStringContainsString('remote DEV data imports', $handoffParameters['prompt']);
        foreach (['intake' => 'Blocked', 'acceptance' => 'Local Pass', 'analysis' => 'Analysis recorded'] as $mode => $expectedVerdict) {
            $handoff = $service->prepare($ticket, $mode, 'Verify the annotated requirement.');
            preg_match_all('/```json\n(.*?)\n```/s', $handoff, $blocks);
            $source = json_decode($blocks[1][0], true, flags: JSON_THROW_ON_ERROR);
            $template = json_decode($blocks[1][1], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([$issue['comments'][0]], $source['conversation']);
            $this->assertSame($mode, $template['mode']);
            $this->assertSame($mode === 'intake', array_key_exists('classification', $template));
            if ($mode !== 'analysis') {
                $template['host'] = 'http://local.example.test';
                $template['observed_at'] = now()->toIso8601String();
                $template['role'] = 'Synthetic active user';
                $template['checks'][0] = ['criterion' => 'Annotated default option', 'required' => true, 'status' => 'Pass', 'expected' => 'Default stands out', 'actual' => 'Default stands out', 'evidence' => 'Synthetic browser observation'];
            }
            $this->assertSame($expectedVerdict, $service->import($ticket, $template)->verdict);
        }
        Workspace::put('dashboard_host_path', '/Users/test/Product Desk');
        parse_str(parse_url($service->codexLink($ticket, 'acceptance', 'Verify locally.'), PHP_URL_QUERY), $savedParameters);
        $this->assertStringNotContainsString('# Reference evidence', $savedParameters['prompt']);
        $this->assertCount(2, Storage::disk('local')->files('handoffs'));
        $savedInputs = array_map(fn ($path) => Storage::disk('local')->get($path), Storage::disk('local')->files('handoffs'));
        $this->assertContains($service->prepare($ticket, 'acceptance', 'Verify locally.', QaReport::where('ticket_id', $ticket->id)->where('mode', 'notes')->latest('id')->first()), $savedInputs);
        $this->assertStringContainsString('/Users/test/Product Desk/storage/app/private/handoffs/', $savedParameters['prompt']);
        $this->assertStringContainsString('references/investigation-workflow.md', $savedParameters['prompt']);
        $report = ['mode' => 'acceptance', 'host' => 'https://prod.example.test', 'observed_at' => now()->toIso8601String(), 'role' => 'Synthetic QA role', 'provenance' => 'Mocked observations', 'checks' => [
            ['criterion' => 'Required behavior', 'required' => true, 'status' => 'Pass', 'expected' => 'Expected result', 'actual' => 'Expected result', 'evidence' => 'Synthetic observation'],
            ['criterion' => 'Required boundary', 'required' => true, 'status' => 'Not verified', 'expected' => 'Boundary behavior', 'actual' => 'Blocked by role', 'evidence' => 'Synthetic blocker'],
        ]];
        $result = $service->import($ticket, $report);
        $this->assertSame('Blocked', $result->verdict);
        $this->assertTrue($result->report['acceptance_verdict_withheld']);
        $report['merge_evidence'] = ['confirmed' => true, 'author' => 'Developer', 'text' => 'The relevant PR merged.', 'url' => 'https://github.com/example/project/pull/1'];
        $report['checks'][0]['status'] = 'Fail';
        $this->assertSame('Fail', $service->import($ticket, $report)->verdict);
        $report['checks'][0]['status'] = 'Pass';
        $this->assertSame('Blocked', $service->import($ticket, $report)->verdict);
        $report['checks'][1]['status'] = 'Pass';
        $this->assertSame('Pass', $service->import($ticket, $report)->verdict);
        $local = $report;
        $local['environment'] = 'local';
        $local['host'] = 'http://local.example.test';
        unset($local['merge_evidence']);
        $this->assertSame('Local Pass', $service->import($ticket, $local)->verdict);
        $priorTask = $service->prepare($ticket, 'intake', 'Use existing findings first.');
        $this->assertStringContainsString('previous_finding', $priorTask);
        $this->assertStringContainsString('Local Pass', $priorTask);
        $ticket->load('latestFinding');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame($priorTask, $service->prepare($ticket, 'intake', 'Use existing findings first.'));
        $findingQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'from "qa_reports"'));
        DB::disableQueryLog();
        $this->assertCount(0, $findingQueries);
        $ticket->unsetRelation('latestFinding');
        $this->assertStringContainsString('context_url', $priorTask);
        $local['checks'][0]['status'] = 'Fail';
        $this->assertSame('Local Fail', $service->import($ticket, $local)->verdict);
        $local['checks'][0]['status'] = 'Not verified';
        $this->assertSame('Local Blocked', $service->import($ticket, $local)->verdict);
        Workspace::put('local_agent_token_hash', hash('sha256', 'synthetic-findings-token'));
        $investigation = QaReport::create(['ticket_id' => $ticket->id, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => ['title' => 'Original question', 'text' => 'Keep my working notes', 'question' => 'Verify default option', 'purpose' => 'reassess', 'batch_id' => 'synthetic-batch']]);
        $callback = '/local-agent/investigations/'.$investigation->id.'/findings';
        $this->postJson($callback, ['text' => 'Local findings'])->assertUnauthorized();
        $headers = ['Authorization' => 'Bearer synthetic-findings-token'];
        $payload = ['text' => 'Measured local styling; native Windows not verified.', 'report' => $local, 'suggested_reply' => 'Please check the remaining default-option styling.', 'images' => [UploadedFile::fake()->image('local-evidence.png')]];
        $this->post($callback, $payload, array_merge($headers, ['Origin' => 'http://localhost']))->assertForbidden();
        $receipt = $this->post($callback, $payload, $headers)->assertOk()->assertJsonPath('published', false)->json();
        $this->assertStringEndsWith('/investigations/'.$receipt['id'], $receipt['url']);
        $this->post($callback, $payload, $headers)->assertOk()->assertJsonPath('id', $receipt['id']);
        $this->assertSame('Keep my working notes', $investigation->fresh()->report['text']);
        $this->assertDatabaseCount('draft_images', 1);
        $notifications = Livewire::test(Desk::class)->assertViewHas('unreadInvestigationCount', 1)->assertViewHas('notificationKeys', fn ($keys) => in_array('investigation:'.$receipt['id'], $keys, true))->assertSee('Investigation ready');
        $notifications->call('openInvestigation', $receipt['id'])->assertViewHas('unreadInvestigationCount', 0);
        Livewire::test(Desk::class)->assertViewHas('unreadInvestigationCount', 0);
        $this->get('/investigations/'.$receipt['id'])->assertOk()->assertSee('Short ticket message')->assertSee('Saved in Investigations');
        $notifications->call('closeTicket');
        $findings = QaReport::findOrFail($receipt['id']);
        $this->assertCount(1, $findings->report['screenshots']);
        $this->assertSame('Local Blocked', $findings->verdict);
        $this->assertSame('reassess', $findings->report['purpose']);
        $this->assertSame('synthetic-batch', $findings->report['batch_id']);
        $this->get('/desk/qa?investigationBatch=synthetic-batch')->assertOk()->assertSee('Selected investigation batch');
        $this->assertDatabaseCount('proposals', 0);
        $invalidRecommendation = array_diff_key($payload, ['images' => true]);
        $invalidRecommendation['report']['recommended_action'] = 'delete-ticket';
        $this->postJson($callback, $invalidRecommendation, $headers)->assertUnprocessable();
        $invalidRecommendation['report']['recommended_action'] = 'clarify';
        $this->postJson($callback, $invalidRecommendation, $headers)->assertUnprocessable();
        $invalidRecommendation['report']['recommendation_reason'] = 'The expected behavior is not defined.';
        $clarification = $this->postJson($callback, $invalidRecommendation, $headers)->assertOk()->assertJsonPath('published', false)->json();
        $this->assertSame('clarify', QaReport::findOrFail($clarification['id'])->report['recommended_action']);
        $notifications->call('openInvestigation', $clarification['id'])->call('prepareInvestigationStatus')->assertSee('A Pending draft needs a clear issue and completed required checks. Check the saved evidence and developer notes first.');
        $this->assertDatabaseCount('proposals', 0);
        $notifications->call('openInvestigation', $receipt['id']);
        $invalid = $payload;
        $invalid['report']['checks'][0]['status'] = 'Assumed pass';
        $this->postJson($callback, array_diff_key($invalid, ['images' => true]), $headers)->assertUnprocessable();
        $invalid = array_diff_key($payload, ['images' => true]);
        $invalid['report']['record_ids'] = [['unreadable' => 123]];
        $this->postJson($callback, $invalid, $headers)->assertUnprocessable()->assertJsonValidationErrors('record_ids.0');
        $this->assertDatabaseCount('draft_images', 1);
        Integration::updateOrCreate(['name' => 'youtrack'], ['settings' => ['tags' => [['id' => 'continue', 'name' => 'Processing can continue - review done'], ['id' => 'peer', 'name' => 'Review by peers required']]]]);
        $this->withSession(['locale' => 'de']);
        app()->setLocale('de');
        Livewire::test(Desk::class, ['section' => 'qa'])->call('openInvestigation', $findings->id)->assertSee('Lokal blockiert')->assertSee('Bestanden');
        foreach (['Local Pass', 'Local Fail', 'Local Blocked', 'Passed', 'Analysis recorded'] as $label) {
            $this->assertNotSame($label, __($label, [], 'de'));
        }
        $this->withSession(['locale' => 'en']);
        app()->setLocale('en');
        $originalStatus = $ticket->status;
        $originalActivities = $ticket->activities;
        $originalCreated = $ticket->source_created_at;
        $heldAt = Carbon::parse('2025-02-03 22:30:00', 'UTC');
        $transition = fn ($date, $status) => ['field' => ['name' => 'Status'], 'timestamp' => $date->getTimestampMs(), 'added' => [['name' => $status]]];
        $ticket->update(['source_created_at' => Carbon::parse('2024-01-01'), 'status' => 'On Hold', 'activities' => [
            $transition($heldAt, 'On Hold'),
            $transition($heldAt->copy()->subMonths(3), 'On Hold'),
            $transition($heldAt->copy()->subDay(), 'Examination'),
            ['field' => ['name' => 'Priority'], 'timestamp' => now()->getTimestampMs(), 'added' => [['name' => 'Major']]],
            $transition(now()->addYear(), 'On Hold'),
        ]]);
        $templates = Livewire::test(Desk::class, ['section' => 'qa'])->call('openInvestigation', $investigation->id)
            ->assertSee('Prepare a ticket message')->set('feedbackText', 'Keep my custom reply')
            ->set('feedbackAction', 'continue')->set('feedbackIncludeEvidence', true)
            ->call('useInvestigationMessage', 'relevance')->assertHasNoErrors()
            ->assertSet('feedbackAction', 'comment')->assertSet('feedbackIncludeEvidence', false)->assertSet('feedbackProposalId', null);
        $this->assertStringContainsString('on hold since 04 February 2025', $templates->get('feedbackText'));
        $this->assertStringContainsString('Is this work still needed?', $templates->get('feedbackText'));
        $this->assertStringNotContainsString($ticket->source_created_at->format('d M Y'), $templates->get('feedbackText'));
        $templates->call('prepareInvestigationFeedback')->assertSee('Exact feedback preview');
        $messageDraft = Proposal::findOrFail($templates->get('feedbackProposalId'));
        $this->assertSame('comment', $messageDraft->data['review_action']);
        $this->assertArrayNotHasKey('review_tag', $messageDraft->data);
        $this->assertSame('draft', $messageDraft->state);
        foreach (['clarify' => 'What should happen', 'example' => 'one recent order', 'developer' => 'What work is left', 'closure' => 'one business decision'] as $kind => $phrase) {
            $templates->call('useInvestigationMessage', $kind)->assertSet('feedbackProposalId', null)->assertSet('feedbackAction', 'comment');
            $this->assertStringContainsString($phrase, $templates->get('feedbackText'));
        }
        $this->assertSame('Keep my working notes', $investigation->fresh()->report['text']);
        $this->assertSame($messageDraft->data, $messageDraft->fresh()->data);
        $ticket->update(['activities' => []]);
        $templates->call('useInvestigationMessage', 'relevance');
        $this->assertStringStartsWith('This ticket is currently on hold.', $templates->get('feedbackText'));
        $this->assertStringNotContainsString('since', $templates->get('feedbackText'));
        $ticket->update(['activities' => [$transition($heldAt, 'On Hold'), $transition($heldAt->copy()->addDay(), 'Pending')]]);
        $templates->call('useInvestigationMessage', 'relevance');
        $this->assertStringNotContainsString('since', $templates->get('feedbackText'));
        $ticket->update(['status' => 'Examination']);
        $templates->call('useInvestigationMessage', 'relevance');
        $this->assertStringNotContainsString('on hold', $templates->get('feedbackText'));
        $ticket->update(['status' => 'On Hold_02', 'activities' => [$transition($heldAt, 'On Hold_02')]]);
        $this->withSession(['locale' => 'de']);
        app()->setLocale('de');
        $german = Livewire::test(Desk::class, ['section' => 'qa'])->call('openInvestigation', $findings->id)->assertSee('Noch relevant?');
        foreach (array_keys(Desk::INVESTIGATION_MESSAGE_TEMPLATES) as $kind) {
            $german->call('useInvestigationMessage', $kind)->assertHasNoErrors();
            $this->assertStringNotContainsString('Could you', $german->get('feedbackText'));
        }
        $german->call('useInvestigationMessage', 'relevance');
        $this->assertStringContainsString('04 Februar 2025', $german->get('feedbackText'));
        $this->withSession(['locale' => 'en']);
        app()->setLocale('en');
        $integration = Integration::findOrFail('youtrack');
        $settings = $integration->settings;
        $settings['fields'] = [['field' => ['name' => 'Status'], 'bundle' => ['values' => [['id' => 'state-confirmed', 'name' => 'Confirmed']]]]];
        $integration->update(['settings' => $settings]);
        $confirmed = $service->import($ticket, ['mode' => 'analysis', 'provenance' => 'Synthetic comparison with linked accepted work', 'recommended_action' => 'confirmed', 'recommendation_reason' => 'The existing example covers the issue. One clear development step remains.', 'suggested_reply' => 'Please use the existing example to check the remaining rule.']);
        Livewire::test(Desk::class, ['workspace' => 'investigation', 'reference' => (string) $confirmed->id])->call('useInvestigationRecommendation')->assertHasNoErrors()->assertSet('feedbackStatus', 'state-confirmed')->assertSet('feedbackAction', 'comment')->assertSet('feedbackText', 'Please use the existing example to check the remaining rule.');
        Http::assertNothingSent();
        $ticket->update(['source_created_at' => $originalCreated, 'status' => $originalStatus, 'activities' => $originalActivities]);
        $this->assertDatabaseCount('proposals', 1);
        $messageDraft->delete();
        $templates->call('useInvestigationMessage', 'unknown')->assertStatus(422);
        $publicMessage = 'On [quote AB123](https://tp.example.test/tp/angebot_new.php?angebot_id=123#gesamtkosten), the default truck needs to stand out.';
        $feedbackBody = $publicMessage."\n\n".$findings->report['screenshots'][0]['markdown'];
        $feedback = $service->prepareFeedback($findings, $feedbackBody, 'continue');
        $this->assertSame($feedback->id, $service->prepareFeedback($findings, $feedbackBody, 'continue')->id);
        $this->assertSame([], $feedback->data['review_tag']['remove_ids']);
        $ui = Livewire::test(Desk::class, ['section' => 'qa'])->call('openInvestigation', $findings->id)->assertSee('Reply with test findings')->assertSet('feedbackAction', 'comment')->assertSee('Verification is incomplete.')
            ->set('feedbackText', $publicMessage)->set('feedbackAction', 'continue')->call('prepareInvestigationFeedback')->assertSee('Exact feedback preview');
        foreach (['http://127.0.0.1:8096/tp/123', 'http://tp.local/tp/123', 'http://localhost/tp/123', 'http://local.example.test/tp/123'] as $localUrl) {
            $ui->set('feedbackText', 'Please check [the quote]('.$localUrl.').')->call('prepareInvestigationFeedback')->assertHasErrors('feedbackText');
        }
        $this->assertDatabaseCount('proposals', 1);
        $ui->set('feedbackText', $publicMessage)->call('prepareInvestigationFeedback')->assertHasNoErrors();
        $this->assertSame($feedbackBody, Proposal::findOrFail($ui->get('feedbackProposalId'))->data['text']);
        $ui->set('feedbackIncludeEvidence', false)->call('publishInvestigationFeedback')->assertSee('Prepare the preview again', false);
        $ui->set('feedbackIncludeEvidence', true);
        $ui->set('feedbackText', 'Changed after preview')->call('publishInvestigationFeedback')->assertSee('Prepare the preview again', false);
        $this->assertSame('draft', $feedback->fresh()->state);
        $freshSource = $ticket->payload;
        $freshSource['summary'] = 'A genuine concurrent edit';
        $feedbackApi = Mockery::mock(YouTrack::class);
        $feedbackApi->shouldReceive('importSnapshots')->byDefault()->andReturnNull();
        $feedbackApi->shouldReceive('importMatches')->byDefault()->andReturnNull();
        $feedbackApi->shouldReceive('fresh')->once()->andReturn($freshSource);
        $this->app->instance(YouTrack::class, $feedbackApi);
        $ui->set('feedbackText', $publicMessage)->call('publishInvestigationFeedback')
            ->assertSee('Nothing was posted. Review the source changes below')
            ->assertSee('A genuine concurrent edit')->assertDontSee('&quot;current&quot;', false);
        $this->assertSame('conflict', $feedback->fresh()->state);
        $this->assertSame($feedback->id, $service->prepareFeedback($findings, $feedbackBody, 'continue')->id);
        $savedFeedback = $feedback->fresh()->data;
        $feedbackApi->shouldReceive('fresh')->once()->andThrow(new RuntimeException('Synthetic unavailable source'));
        $ui->call('rebaseProposal', $feedback->id)->assertSee('Publishing remains blocked.');
        $this->assertSame('conflict', $feedback->fresh()->state);
        $feedbackApi->shouldReceive('fresh')->once()->andReturn($freshSource);
        $ui->call('rebaseProposal', $feedback->id)->assertSee('Review the proposed change again before publishing.');
        $this->assertSame('draft', $feedback->fresh()->state);
        $this->assertSame($savedFeedback, $feedback->fresh()->data);
        $this->assertSame($freshSource, $feedback->fresh()->baseline);
        $feedback->update(['state' => 'uncertain']);
        $ui->call('rebaseProposal', $feedback->id);
        $this->assertSame('uncertain', $feedback->fresh()->state);
        $newReceipt = $this->postJson($callback, ['text' => 'A new check is ready.', 'report' => $local, 'suggested_reply' => 'Please fix the popup position.'], $headers)->assertOk()->json();
        $this->assertNotSame($receipt['id'], $newReceipt['id']);
        Livewire::test(Desk::class)->assertViewHas('unreadInvestigationCount', 1)->assertViewHas('readyInvestigations', fn ($rows) => $rows->pluck('id')->all() === [$newReceipt['id']]);
        Http::assertNothingSent();
        $report['mode'] = 'intake';
        $report['classification'] = 'Needs clarification';
        $this->assertSame('Needs clarification', $service->import($ticket, $report)->verdict);
        $this->assertSame('Pending', $ticket->fresh()->status);
        $this->assertDatabaseCount('proposals', 1);
        Http::assertNothingSent();
        $analysis = $service->import($ticket, ['mode' => 'analysis', 'provenance' => 'Synthetic product analysis', 'observations' => 'Feature request needs product validation.', 'limitations' => ['No runtime observation claimed.']]);
        $this->assertSame('Analysis recorded', $analysis->verdict);
        $reader = Livewire::test(Desk::class, ['section' => 'qa'])->call('openInvestigation', $analysis->id)->assertSet('ticketTab', 'qa')->assertSee('Saved QA evidence')->assertSee('Feature request needs product validation.')
            ->call('savePastedReport')->assertSee('Saved QA results are read-only');
        $reader->call('newInvestigation')->assertSet('investigationId', null)->assertSet('pastedReport', '');
        $practical = $local;
        $practical['checks'] = [
            ['criterion' => 'Reported result', 'required' => true, 'status' => 'Pass', 'expected' => 'The requested behavior works', 'actual' => 'The requested behavior works', 'evidence' => 'Synthetic targeted UI observation'],
            ['criterion' => 'Unrelated optional style note', 'required' => false, 'status' => 'Not verified', 'expected' => 'Not required for this request', 'actual' => 'Outside the reported change', 'evidence' => 'Private optional note, not a reason to contact the reporter'],
        ];
        $practical['recommended_action'] = 'close';
        $practical['recommendation_reason'] = 'The reported work is done. No important work remains.';
        $practical['reporter_acceptance'] = 'Unknown';
        $decision = $service->import($ticket, $practical);
        $this->assertSame('Local Pass', $decision->verdict);
        $this->assertSame('close', $decision->report['recommended_action']);
        $this->assertSame('Unknown', $decision->report['reporter_acceptance']);
        $this->assertSame('Not verified', $decision->report['checks'][1]['status']);
        $this->assertDatabaseCount('proposals', 1);
        unset($practical['recommendation_reason']);
        try {
            $service->import($ticket, $practical);
            $this->fail('A closure recommendation needs a reason.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('recommendation_reason', $exception->errors());
        }
        $report['checks'][0]['status'] = 'Looks good';
        $this->expectException(ValidationException::class);
        $service->import($ticket, $report);
    }
}
