<?php

use App\Models\AgentRun;
use App\Models\DailyEntry;
use App\Models\Integration;
use App\Models\MailMessage;
use App\Models\Proposal;
use App\Models\QaReport;
use App\Models\ReminderRule;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AiReviews;
use App\Services\Reminders;
use App\Services\Workspace;
use App\Services\YouTrack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/bootstrap.php';
Artisan::call('migrate:fresh', ['--force' => true]);
Storage::disk('local')->delete('smtp.json');
User::create(['name' => 'Eddy Test', 'email' => 'owner@example.test', 'password' => Hash::make('browser-test-password')]);
$fields = [];
foreach (['Status' => ['Pending', 'Waiting for review', 'IT verification', 'Being handled', 'Done'], 'Priority' => ['Show-stopper', 'Normal', 'Major'], 'Request type' => ['Issue request', 'Feature request'], 'Area(s)' => ['TP', 'CSP']] as $name => $values) {
    $fields[] = ['id' => 'field-'.strtolower(str_replace(' ', '-', $name)), 'field' => ['name' => $name], 'issue_type' => $name === 'Status' ? 'StateIssueCustomField' : 'SingleEnumIssueCustomField', 'bundle' => ['values' => array_map(fn ($value) => ['id' => $value, 'name' => $value], $values)]];
}
$schema = ['properties' => collect($fields)->mapWithKeys(fn ($field) => [$field['field']['name'] => ['enum' => array_column($field['bundle']['values'], 'name'), 'items' => ['enum' => array_column($field['bundle']['values'], 'name')]]])->all()];
Integration::create(['name' => 'youtrack', 'status' => 'connected', 'synced_at' => now(), 'secrets' => ['token' => 'synthetic-browser-token'], 'settings' => ['fields' => $fields, 'schema' => $schema, 'tags' => [['id' => 'waiting', 'name' => 'Awaiting reporter', 'color' => ['background' => '#3366cc']]]]]);
foreach (range(1, 25) as $number) {
    $status = $number <= 3 ? 'Waiting for review' : ($number === 4 ? 'IT verification' : 'Pending');
    $comments = [['id' => 'comment-'.$number, 'text' => 'Please review the completed result.', 'created' => now()->subDays(5)->getTimestampMs(), 'author' => ['id' => '1-2', 'fullName' => 'Synthetic Developer']]];
    $payload = ['id' => '2-'.$number, 'idReadable' => 'REQ-E2E-'.$number, 'summary' => 'Synthetic request '.$number, 'description' => "**Required result**\n\nRead [the record](https://example.test/record).", 'created' => now()->subDays(15)->getTimestampMs(), 'updated' => now()->subDays(4)->getTimestampMs(), 'resolved' => null,
        'reporter' => ['id' => 'reporter-'.$number, 'fullName' => 'Reporter Family '.$number, 'email' => 'reporter'.$number.'@example.test'], 'customFields' => [['id' => 'field-status', 'name' => 'Status', '$type' => 'StateIssueCustomField', 'value' => ['id' => $status, 'name' => $status]], ['id' => 'field-priority', 'name' => 'Priority', '$type' => 'SingleEnumIssueCustomField', 'value' => ['id' => 'Normal', 'name' => 'Normal']]], 'tags' => [['id' => 'waiting', 'name' => 'Awaiting reporter', 'color' => ['background' => '#3366cc']]], 'comments' => $comments, 'attachments' => [], 'links' => []];
    Ticket::create(['remote_id' => $payload['id'], 'identifier' => $payload['idReadable'], 'summary' => $payload['summary'], 'description' => $payload['description'], 'status' => $status, 'priority' => 'Normal', 'reporter' => $payload['reporter'], 'tags' => $payload['tags'], 'comments' => $comments, 'payload' => $payload, 'version' => YouTrack::version($payload), 'source_created_at' => now()->subDays(15), 'source_updated_at' => now()->subDays(4), 'synced_at' => now()]);
}
Workspace::put('codex_models', [['id' => 'codex-test', 'name' => 'Codex test'], ['id' => 'codex-other', 'name' => 'Codex other']]);
Workspace::put('codex_model', 'codex-test');
Workspace::put('codex_workspace_path', '/tmp/synthetic-workspace');
Workspace::put('agent_status', ['mode' => 'service', 'authenticated' => true, 'heartbeat' => now()->toIso8601String(), 'skills' => ['qa-ticket']]);
Workspace::put('local_agent_token_hash', hash('sha256', 'synthetic-browser-companion'));

if (in_array($argv[1] ?? '', ['bulk', 'visual'], true)) {
    $tags = [['id' => '7-39', 'name' => 'Processing can continue - review done', 'color' => ['background' => '#4f8a46']], ['id' => '7-46', 'name' => 'Review by peers required', 'color' => ['background' => '#604075']]];
    $integration = Integration::findOrFail('youtrack');
    $integration->update(['settings' => array_merge($integration->settings, ['tags' => array_merge($integration->settings['tags'], $tags)])]);
    foreach (Ticket::whereIn('id', [1, 2, 3])->get() as $ticket) {
        $developer = ['id' => '1-2', 'fullName' => 'Synthetic Developer', 'email' => 'developer@example.test'];
        $payload = $ticket->payload;
        $payload['customFields'][] = ['name' => 'Assignee', 'value' => $developer];
        $payload['tags'] = $ticket->id === 3 ? $tags : [$tags[$ticket->id - 1]];
        if ($ticket->id === 3) {
            $payload['comments'][0]['author'] = $ticket->reporter;
        }
        $ticket->update(['assignee' => $developer, 'tags' => $payload['tags'], 'payload' => $payload, 'comments' => $payload['comments'], 'version' => YouTrack::version($payload)]);
    }
    Ticket::where('status', 'IT verification')->update(['activities' => json_encode([['field' => ['name' => 'Status'], 'timestamp' => now()->subWeekdays(6)->getTimestampMs(), 'added' => [['name' => 'IT verification']]]])]);
    if (($argv[1] ?? '') === 'bulk') {
        Ticket::where('status', 'IT verification')->update(['priority' => 'Critical']);
        foreach (Ticket::whereIn('id', [24, 25])->get() as $ticket) {
            $payload = $ticket->payload;
            $payload['customFields'][] = ['name' => 'Assignee', 'value' => $developer];
            $payload['tags'] = [$tags[$ticket->id - 24]];
            $payload['comments'][0]['created'] = now()->subDay()->getTimestampMs();
            $payload['comments'][0]['author'] = $ticket->id === 24 ? $developer : $ticket->reporter;
            $ticket->update(['assignee' => $developer, 'tags' => $payload['tags'], 'comments' => $payload['comments'], 'payload' => $payload, 'version' => YouTrack::version($payload)]);
        }
    }
}

if (($argv[1] ?? '') === 'visual') {
    $ticket = Ticket::firstOrFail();
    app(AiReviews::class)->manual([$ticket->id], ['Status' => 'Done', 'Priority' => 'Major'], 'Synthetic owner-reviewed evidence for the visual fixture.');
    $report = QaReport::create(['ticket_id' => $ticket->id, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => ['title' => 'Accessory invoice investigation', 'question' => 'Does order completion issue exactly one invoice?', 'text' => "## Local evidence\n\nOne synthetic order was inspected. Reporter acceptance remains unverified."]]);
    AgentRun::create(['id' => '00000000-0000-4000-8000-000000000001', 'qa_report_id' => $report->id, 'purpose' => 'investigation', 'state' => 'completed', 'model' => 'codex-test', 'workspace' => '/tmp/synthetic-workspace', 'prompt' => 'Synthetic local investigation.', 'progress' => ['Local fixture inspected'], 'result' => 'Local evidence saved. Ask the reporter to verify the business outcome.']);
    foreach (['scheduled', 'waiting', 'review'] as $index => $state) {
        $source = Ticket::findOrFail($index + 1);
        $rule = ReminderRule::create(['ticket_id' => $source->id, 'request_id' => 'manual:visual-'.$index, 'requested_at' => now()->subDays(5), 'recipient_id' => $source->reporter['id'], 'recipient_name' => $source->reporter['fullName'], 'recipient_email' => $source->reporter['email'], 'identity_verified' => true, 'subject' => $source->identifier.' '.$source->summary, 'template' => $source->reporter['fullName'].",\n\nPlease review the ticket and add your response.\n\n".$source->sourceUrl()."\n\nEddy", 'channels' => ['manual_email'], 'status' => $state, 'due_at' => $state === 'scheduled' ? now()->addDays(3) : now()->subHour(), 'sent_at' => $state === 'scheduled' ? null : now()->subDays(4), 'evidence' => 'Synthetic reminder state.']);
        if ($state !== 'scheduled') {
            DB::table('deliveries')->insert(['reminder_rule_id' => $rule->id, 'cycle' => 1, 'channel' => 'gmail', 'status' => 'manual', 'detail' => 'Synthetic external-send attestation.', 'delivered_at' => now()->subDays(4), 'created_at' => now()->subDays(4), 'updated_at' => now()->subDays(4)]);
        }
    }
    if (($argv[2] ?? '') === 'linked-mail') {
        MailMessage::create(['remote_id' => 'mail-navigation', 'thread_id' => 'thread-navigation', 'subject' => 'Cached ticket discussion', 'sender' => 'Reporter Family 1 <reporter1@example.test>', 'body' => 'Saved local discussion for this ticket.', 'received_at' => now()->subDays(10), 'ticket_id' => $ticket->id]);
    }
    DailyEntry::insert([
        ['ticket_id' => $ticket->id, 'title' => 'Clarified accessory acceptance', 'kind' => 'call', 'outcome' => 'done', 'notes' => 'Recorded expected invoice behavior.', 'occurred_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()],
        ['ticket_id' => null, 'title' => 'Confirm the remaining business question', 'kind' => 'work', 'outcome' => 'blocked', 'notes' => 'Awaiting clarification.', 'occurred_at' => now()->subDay(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()],
    ]);
}

if (($argv[1] ?? '') === 'conversation') {
    Workspace::put('tag_mapping', ['blue' => 'waiting', 'green' => 'review-done', 'confirmed' => true]);
    $integration = Integration::findOrFail('youtrack');
    $integration->update(['settings' => array_merge($integration->settings, ['tags' => [...$integration->settings['tags'], ['id' => 'schedule', 'name' => 'Needs scheduling'], ['id' => 'review-done', 'name' => 'Processing can continue - review done']]])]);
}

if (in_array($argv[1] ?? '', ['conversation', 'visual'], true)) {
    $ticket = Ticket::firstOrFail();
    $developer = ['id' => '1-2', 'fullName' => 'Synthetic Developer', 'email' => 'developer@example.test'];
    $image = ['id' => 'conversation-image', 'name' => 'order-evidence.png', 'mimeType' => 'image/png', 'url' => '/api/files/order-evidence.png', 'size' => 31589];
    $imageCopy = array_replace($image, ['id' => 'conversation-image-copy', 'url' => '/api/files/order-evidence-copy.png']);
    $comments = [
        ['id' => 'latest-reply', 'created' => now()->subDays(5)->getTimestampMs(), 'author' => $ticket->reporter, 'text' => "The invoice is still missing.\n\n**Expected:** one invoice after completion.\n\nPlease check [order evidence](https://example.test/order/101).", 'attachments' => [$image, $imageCopy]],
        ['id' => 'developer-reply', 'created' => now()->subDays(6)->getTimestampMs(), 'author' => $developer, 'text' => "Please review the completed result.\n\n- Completion now triggers the invoice.\n- Retrying should preserve the original invoice.\n\n---\nKind regards,\nSynthetic Developer"],
        ['id' => 'empty-reply', 'created' => now()->subDays(7)->getTimestampMs(), 'author' => $developer, 'text' => ''],
        ['id' => 'deleted-reply', 'created' => now()->subDay()->getTimestampMs(), 'author' => $developer, 'text' => 'Deleted confidential message', 'deleted' => true],
    ];
    if (($argv[1] ?? '') === 'visual') {
        $comments[0]['author'] = $developer;
        $comments[1]['author'] = $ticket->reporter;
    }
    $payload = $ticket->payload;
    $payload['attachments'] = [$image, $imageCopy];
    $payload['customFields'] = array_merge($payload['customFields'], [
        ['name' => 'Request type', 'value' => ['name' => 'Issue request']],
        ['name' => 'Area(s)', 'value' => [['name' => 'TP']]],
        ['name' => 'Environment', 'value' => null],
    ]);
    if (($argv[1] ?? '') === 'conversation') {
        $payload['description'] .= "\n\n![Original evidence](order-evidence.png)";
    }
    $payload['comments'] = $comments;
    $ticket->update(['description' => $payload['description'], 'comments' => $comments, 'assignee' => $developer, 'payload' => $payload, 'version' => YouTrack::version($payload)]);
}

if (($argv[1] ?? '') === 'conversation') {
    $ticket = Ticket::findOrFail(2);
    $payload = $ticket->payload;
    $payload['description'] = 'see comment';
    $payload['comments'][] = ['id' => 'first-request', 'created' => now()->subDays(10)->getTimestampMs(), 'text' => '**Original request in the first comment** with a [record](https://example.test/request).', 'author' => $ticket->reporter];
    $ticket->update(['description' => 'see comment', 'comments' => $payload['comments'], 'payload' => $payload, 'version' => YouTrack::version($payload)]);
}

if (($argv[1] ?? '') === 'conversation') {
    $integration = Integration::findOrFail('youtrack');
    $integration->update(['settings' => array_merge($integration->settings, ['tags' => [...$integration->settings['tags'], ['id' => 'schedule', 'name' => 'Needs scheduling'], ['id' => 'review-done', 'name' => 'Processing can continue - review done']]])]);
}

if (in_array($argv[1] ?? '', ['conversation', 'visual'], true)) {
    $ticket = Ticket::findOrFail(3);
    $payload = $ticket->payload;
    $payload['description'] = '<html><head><style>.hidden{display:none}</style></head><body><p><b>Source HTML request</b></p><p>Order 459115 has incorrect HEIGHT_FPS. Show 900 in technical data and the production PDF.</p><p><img src="![](order-evidence.png)" onerror="alert(1)"></p><script>alert(1)</script></body></html>';
    $payload['attachments'] = [['id' => 'conversation-image', 'name' => 'order-evidence.png', 'mimeType' => 'image/png', 'url' => '/api/files/order-evidence.png', 'size' => 31589]];
    $ticket->update(['description' => $payload['description'], 'payload' => $payload, 'version' => YouTrack::version($payload)]);
    $longTag = [['id' => 'long-tag', 'name' => str_repeat('Long workflow tag without clipped text ', 4)]];
    Ticket::whereKey(25)->update(['tags' => json_encode($longTag)]);
    $ticket = Ticket::findOrFail(5);
    $payload = $ticket->payload;
    $payload['comments'][] = ['id' => 'reporter-acceptance', 'text' => 'Everything works now. Please close this ticket.', 'created' => now()->subDay()->getTimestampMs(), 'author' => $ticket->reporter];
    $ticket->update(['comments' => $payload['comments'], 'payload' => $payload, 'version' => YouTrack::version($payload)]);
}

if (in_array($argv[1] ?? '', ['reply', 'visual'], true)) {
    $ticket = Ticket::findOrFail(($argv[1] ?? '') === 'visual' ? 3 : 1);
    $payload = $ticket->payload;
    $payload['comments'][] = ['id' => 'post-send-reply', 'text' => 'Everything is fine now. Thank you for the reminder.', 'created' => now()->subMinute()->getTimestampMs(), 'author' => $ticket->reporter];
    $ticket->update(['comments' => $payload['comments'], 'payload' => $payload, 'version' => YouTrack::version($payload)]);
    if (($argv[1] ?? '') === 'reply') {
        $rule = ReminderRule::create(['ticket_id' => $ticket->id, 'request_id' => 'manual:reply-fixture', 'requested_at' => now()->subMinutes(2), 'sent_at' => now()->subMinutes(2), 'due_at' => now()->addDays(3)->setTime(7, 0), 'recipient_id' => $ticket->reporter['id'], 'recipient_name' => $ticket->reporter['fullName'], 'recipient_email' => $ticket->reporter['email'], 'identity_verified' => true, 'subject' => $ticket->identifier.' '.$ticket->summary, 'template' => 'Saved sent reminder '.$ticket->sourceUrl(), 'evidence' => 'Synthetic external send', 'channels' => ['manual_email'], 'status' => 'waiting']);
        DB::table('deliveries')->insert(['reminder_rule_id' => $rule->id, 'cycle' => 1, 'channel' => 'gmail', 'status' => 'manual', 'detail' => 'Synthetic manual send', 'delivered_at' => now()->subMinutes(2), 'created_at' => now()->subMinutes(2), 'updated_at' => now()->subMinutes(2)]);
        app(Reminders::class)->reviewManualReplies();
    } else {
        ReminderRule::where('ticket_id', $ticket->id)->update(['reason' => ReminderRule::REPLY_REASONS['reporter_comment']]);
    }
}

if (in_array($argv[1] ?? '', ['reply', 'visual'], true)) {
    $parent = QaReport::first() ?? QaReport::create(['ticket_id' => 1, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => ['title' => 'Synthetic investigation', 'question' => 'Check the result.', 'text' => 'Original working notes.']]);
    QaReport::create(['ticket_id' => $parent->ticket_id, 'mode' => 'analysis', 'verdict' => 'Local Blocked', 'report' => ['checks' => [['criterion' => 'Verify the reported invoice completion', 'required' => true, 'status' => 'Not verified', 'actual' => 'The matching record is unavailable in this synthetic fixture.']], 'limitations' => ['The reported order and matching role are not available in this synthetic fixture.'], 'title' => 'Synthetic completed investigation', 'callback_hash' => 'synthetic-completion', 'parent_investigation_id' => $parent->id, 'text' => 'Saved synthetic evidence. Reporter acceptance is still unverified.', 'suggested_reply' => 'Please check that completed accessory orders issue exactly one invoice.']]);
}

if (($argv[1] ?? '') === 'conflict') {
    $ticket = Ticket::findOrFail(1);
    $payload = $ticket->payload;
    $payload['idReadable'] = 'REQ-E2E-CONFLICT';
    $ticket->update(['identifier' => 'REQ-E2E-CONFLICT', 'payload' => $payload]);
    QaReport::create(['ticket_id' => $ticket->id, 'mode' => 'analysis', 'verdict' => 'Local Blocked', 'report' => ['title' => 'Conflict recovery', 'callback_hash' => 'synthetic-conflict', 'text' => 'Saved private evidence.', 'suggested_reply' => 'Please keep the invoice controls visible when scrolling.']]);
}

if (in_array($argv[1] ?? '', ['review-labels', 'review-labels-refresh-failure'], true)) {
    if (($argv[1] ?? '') === 'review-labels-refresh-failure') {
        Workspace::put('browser_refresh_failure', '2-1');
    }
    $tags = [
        ['id' => 'review-blue', 'name' => Ticket::REVIEW_LABELS['blue'], 'color' => ['background' => '#3574f0']],
        ['id' => 'review-green', 'name' => Ticket::REVIEW_LABELS['green'], 'color' => ['background' => '#1f8039']],
        ['id' => 'review-peer', 'name' => Ticket::REVIEW_LABELS['peer'], 'color' => ['background' => '#b95716']],
        ['id' => 'unrelated', 'name' => 'Keep this tag'],
    ];
    $integration = Integration::findOrFail('youtrack');
    $integration->update(['settings' => array_merge($integration->settings, ['tags' => $tags])]);
    foreach (Ticket::where('id', '<=', 8)->get() as $ticket) {
        $payload = $ticket->payload;
        $payload['customFields'][0]['value'] = ['id' => 'Waiting for review', 'name' => 'Waiting for review'];
        $payload['tags'] = match ($ticket->id) {
            2 => [$tags[0]], 3 => [$tags[1]], 4 => [$tags[0], $tags[1], $tags[3]], 6 => [$tags[2]], default => []
        };
        $payload['comments'][0]['author'] = $ticket->id === 5 ? $ticket->reporter : ['id' => '1-2', 'fullName' => 'Synthetic Developer'];
        $payload['comments'][0]['text'] = 'Please check this result and decide who owes the next action.';
        if ($ticket->id === 8) {
            $payload['idReadable'] = 'REQ-E2E-STALE-LABEL';
        }
        $ticket->update(['identifier' => $payload['idReadable'], 'status' => 'Waiting for review', 'payload' => $payload, 'tags' => $payload['tags'], 'comments' => $payload['comments'], 'version' => YouTrack::version($payload)]);
        if ($ticket->id === 7) {
            Proposal::create(['ticket_id' => $ticket->id, 'kind' => 'tag', 'state' => 'uncertain', 'data' => ['operation' => 'add', 'tag_id' => 'review-blue'], 'baseline' => $payload]);
        }
    }
}

if (($argv[1] ?? '') === 'ai-history') {
    $rows = [];
    foreach (range(1, 25) as $number) {
        $rows[] = ['id' => (string) Str::uuid(), 'provider' => 'codex', 'state' => 'prepared', 'input' => json_encode(['purpose' => 'filters', 'locale' => 'en', 'model' => 'codex-test', 'question' => 'Synthetic saved task '.$number, 'context' => ['catalog' => [], 'filters' => [], 'search' => '', 'queue' => 'all', 'section' => 'actions', 'status' => '']]), 'created_at' => now()->subMinutes($number), 'updated_at' => now()->subMinutes($number)];
    }
    DB::table('ai_reviews')->insert($rows);
}

if (($argv[1] ?? '') === 'large') {
    $prototype = Ticket::findOrFail(1);
    $rows = $rules = $proposals = [];
    foreach (range(1, 1000) as $number) {
        $id = 10000 + $number;
        $payload = array_merge($prototype->payload, ['id' => '2-volume-'.$number, 'idReadable' => 'REQ-VOLUME-'.$number, 'summary' => 'Volume fixture '.$number, 'updated' => now()->getTimestampMs()]);
        $payload['customFields'][0]['value'] = ['id' => 'Pending', 'name' => 'Pending'];
        $rows[] = array_merge($prototype->getAttributes(), ['id' => $id, 'remote_id' => $payload['id'], 'identifier' => $payload['idReadable'], 'summary' => $payload['summary'], 'status' => 'Pending', 'source_updated_at' => now(), 'payload' => json_encode($payload), 'version' => YouTrack::version($payload)]);
        $rules[] = ['ticket_id' => $id, 'request_id' => 'manual:volume-'.$number, 'evidence' => 'Synthetic volume request', 'requested_at' => now()->subDays(2), 'due_at' => now()->addDays(3), 'sent_at' => now()->subDay(), 'channels' => json_encode(['manual_email']), 'status' => 'waiting', 'recipient_id' => $payload['reporter']['id'], 'recipient_name' => $payload['reporter']['fullName'], 'recipient_email' => $payload['reporter']['email'], 'subject' => $payload['idReadable'].' Volume fixture', 'template' => 'Synthetic volume message', 'created_at' => now(), 'updated_at' => now()];
        $proposals[] = ['ticket_id' => $id, 'kind' => 'update', 'state' => 'draft', 'baseline' => json_encode($payload), 'data' => json_encode(['origin' => 'manual-action', 'field' => 'Status', 'previous' => 'Pending', 'suggested' => 'Done', 'reason' => 'Synthetic volume proposal', 'confidence' => 'manual', 'customFields' => [['id' => 'field-status', 'name' => 'Status', '$type' => 'StateIssueCustomField', 'value' => ['id' => 'Done', 'name' => 'Done']]]]), 'created_at' => now(), 'updated_at' => now()];
    }
    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('tickets')->insert($chunk);
    }
    foreach (array_chunk($rules, 100) as $chunk) {
        DB::table('reminder_rules')->insert($chunk);
    }
    foreach (array_chunk($proposals, 100) as $chunk) {
        DB::table('proposals')->insert($chunk);
    }
}

if (($argv[1] ?? '') === 'investigation-layout') {
    $records = [
        ['title' => 'Link-rich saved findings', 'suggested_reply' => '**Additional display issue:** On [order 101](https://example.test/order/101), the shipping controls need to remain visible.

Read the full evidence before changing the ticket.', 'callback_hash' => 'layout-findings', 'text' => 'Private evidence remains saved.', 'checks' => [], 'limitations' => []],
        ['title' => str_repeat('Versandkosten und Auftragsprüfung ', 7), 'question' => 'Review **the next step** and [the supporting record](https://example.test/record).', 'text' => 'Original working notes.'],
        ['title' => 'Escaped preview content', 'suggested_reply' => 'A **bold** result with &amp; details and [a readable link](https://example.test/link). <img src=x onerror=alert(1)>', 'callback_hash' => 'layout-escaped', 'checks' => [], 'limitations' => []],
        ['title' => 'Empty saved result', 'callback_hash' => 'layout-empty', 'checks' => [], 'limitations' => []],
    ];
    foreach ($records as $index => $report) {
        QaReport::create(['ticket_id' => 1, 'mode' => $index === 1 ? 'notes' : 'analysis', 'verdict' => $index === 0 ? 'Local Fail' : 'Local Blocked', 'report' => $report]);
    }
}

if (($argv[1] ?? '') === 'reassessment') {
    $integration = Integration::findOrFail('youtrack');
    $settings = $integration->settings;
    foreach ($settings['fields'] as &$field) {
        if ($field['field']['name'] === 'Status') {
            $field['bundle']['values'][] = ['id' => 'On Hold', 'name' => 'On Hold'];
            $field['bundle']['values'][] = ['id' => 'Examination', 'name' => 'Examination'];
        }
    }
    unset($field);
    $integration->update(['settings' => $settings]);
    foreach (Ticket::whereIn('id', [1, 2, 3])->get() as $ticket) {
        $status = $ticket->id === 2 ? 'Examination' : 'On Hold';
        $payload = $ticket->payload;
        $payload['customFields'][0]['value'] = ['id' => $status, 'name' => $status];
        $ticket->update(['status' => $status, 'payload' => $payload, 'version' => YouTrack::version($payload)]);
    }
}

if (($argv[1] ?? '') === 'standup-decisions') {
    Ticket::findOrFail(4)->update(['priority' => 'Critical', 'activities' => [['field' => ['name' => 'Status'], 'timestamp' => now()->subWeekdays(6)->getTimestampMs(), 'added' => [['name' => 'IT verification']]]]]);
    foreach ([7 => 'Examination_02', 8 => 'Examination_03', 9 => 'On Hold_02', 10 => 'Examination', 11 => 'Examination_02'] as $id => $status) {
        $ticket = Ticket::findOrFail($id);
        $payload = $ticket->payload;
        $payload['customFields'][0]['value'] = ['id' => $status, 'name' => $status];
        $payload['comments'][0]['created'] = ($id === 10 ? now() : now()->subDays(8))->getTimestampMs();
        $payload['assignee'] = $id === 11 ? null : ['id' => '1-2', 'fullName' => 'Synthetic Developer'];
        $ticket->update(['status' => $status, 'payload' => $payload, 'assignee' => $payload['assignee'], 'comments' => $payload['comments'], 'version' => YouTrack::version($payload)]);
    }
}
