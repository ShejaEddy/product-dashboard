<?php

namespace App\Models;

use App\Services\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Ticket extends Model
{
    use SoftDeletes;

    public const REVIEW_LABELS = ['blue' => 'Reply requested - waiting for reporter', 'green' => 'Processing can continue - review done', 'peer' => 'Review by peers required'];

    public const STATUS_ACTORS = ['IT verification' => 'Developer', 'Waiting for review' => 'Reporter', 'Confirmed' => 'Developer', 'Being handled' => 'Developer'];

    public const VERIFICATION_EXPECTED_DAYS = 10;

    public const STANDUP_SIGNALS = [
        'changes' => ['changes were requested', 'changes requested', 'requests changes'],
        'blocked' => ["i'm blocked", 'i am blocked', "we're blocked", 'we are blocked', 'cannot proceed until', 'cannot finish until'],
        'clarify' => ['question to the dev team', 'what exactly am i supposed to review', 'what should i review', 'what should i test'],
        'feedback' => ['still there', 'still fails', 'not working', 'not fixed', 'does not work', 'couldn\'t see any change', 'funktioniert nicht'],
        'scope' => ['we agreed', 'supersedes', 'latest requirement', 'we will not import', 'already approved', 'should not get implemented'],
    ];

    private const REPORTED_SHORTFALLS = ['*[0-9]*, but only [0-9]*', '*expected [0-9]*, got [0-9]*', '*expected [0-9]*, actual [0-9]*'];

    public const WORKFLOW = 'Status guides ownership for all tickets. IT verification means internal testing and peer review. Waiting for review means the change is on PROD and ready for reporter testing; wait for reporter feedback. Confirmed means requirements or reviewed feedback are ready for developer action. Being handled means a developer has picked up the work. Confirmed to Being handled is normal developer pickup, not an inconsistency by itself. Being handled to IT verification is normal progress into internal testing, not an inconsistency by itself. An older Being handled reply is not a mismatch when the current status is IT verification, and an older Confirmed reply is not a mismatch after developer pickup. Normal progress alone is not a stand-up topic. Use genuine review problems, urgency or evidenced stalled work; account for recent developer pickup and healthy internal-testing updates. Critical or Show-stopper priority alone does not override a recent developer pickup, status progress or developer reply. A reply older than the latest status change describes an earlier state, not a current problem or mismatch. A question mark alone is not a failed review. Routine staging notices and ordinary acceptance checks are normal progress, not discussion triggers. Stand-up suggestions require developer-owned work. Waiting for review is reporter-owned and never joins the developer agenda, even after manual selection, a PR-review notification or an urgent priority. Examination and On Hold require a recorded Developer next step with nonempty evidence on the current source version; assignment or silence alone is insufficient. IT verification needs more than five working days in that status and the selected quiet interval without a recent reply; genuine current review problems remain independent. An automated PR-review notice needs quoted requested changes after the last status transition and the selected quiet interval. A bare link, staging update or release notice does not become a meeting topic with age; a current failed finding, missing urgent owner or explicit priority review is separate evidence. An overdue verification age never overrides a healthy recent update. Consider only current authored comment text, not quoted email history or PR titles in routine staging/release notices. A quiet Confirmed backlog ticket needs evidence such as a return from review, an outstanding review request or an explicit developer blocker. A current contradictory handoff by the assignee merits clarification. Suggestions never enroll tickets; the owner explicitly selects topics. Preserve past decisions after ownership changes without carrying them into the active developer meeting. Unassigned tickets qualify only for Critical or Show-stopper urgency and are listed last. When reporter feedback needs more work, propose Confirmed; the developer selects Being handled when resuming. A reporter reply is not acceptance, completion or closure. Reply requested and Processing can continue are optional tags; missing or stale tags never determine ownership or block an action. Peer review belongs under IT verification without a required tag. Status and tags are workflow signals, never verified deployment, merge or QA evidence. Historical inconsistencies need exact conversation evidence and an owner-reviewed proposal, never automatic correction.';

    protected $guarded = [];

    protected function nextActor(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => self::STATUS_ACTORS[$this->status] ?? $value,
            set: fn ($value) => self::STATUS_ACTORS[$this->status] ?? $value,
        );
    }

    public function scopeActor(Builder $query, array $actors): Builder
    {
        $statuses = array_keys(array_filter(self::STATUS_ACTORS, fn ($actor) => in_array($actor, $actors, true)));

        return $query->where(fn ($part) => $part->whereIn('status', $statuses)->orWhere(fn ($manual) => $manual->where(fn ($status) => $status->whereNotIn('status', array_keys(self::STATUS_ACTORS))->orWhereNull('status'))->whereIn('next_actor', $actors)));
    }

    public static function refreshWorkflow(): void
    {
        self::whereIn('status', array_keys(self::STATUS_ACTORS))->whereRaw("(next_actor IS NULL OR next_actor != CASE status WHEN 'Waiting for review' THEN 'Reporter' ELSE 'Developer' END)")
            ->update(['next_actor' => DB::raw("CASE status WHEN 'Waiting for review' THEN 'Reporter' ELSE 'Developer' END")]);
    }

    protected function reporter(): Attribute
    {
        return Attribute::get(function ($value) {
            $reporter = $value ? json_decode($value, true) : null;
            $names = app('product-desk.reporter-names');
            if (isset($names[$reporter['id'] ?? ''])) {
                $reporter['fullName'] = $names[$reporter['id']];
            }

            return $reporter;
        });
    }

    protected function casts(): array
    {
        return [
            'reporter' => 'array', 'assignee' => 'array', 'tags' => 'array', 'payload' => 'array',
            'comments' => 'array', 'activities' => 'array', 'impact' => 'array', 'resolved' => 'boolean',
            'priority_review' => 'boolean', 'source_created_at' => 'immutable_datetime',
            'source_updated_at' => 'immutable_datetime', 'synced_at' => 'immutable_datetime', 'reviewed_at' => 'immutable_datetime',
        ];
    }

    public function latestSourceActivityMs(?array $issue = null): int
    {
        return max($issue['updated'] ?? $this->payload['updated'] ?? 0, $this->source_updated_at?->getTimestampMs() ?? 0, $issue['created'] ?? $this->source_created_at?->getTimestampMs() ?? 0,
            collect($issue['comments'] ?? $this->comments ?? [])->reject(fn ($comment) => $comment['deleted'] ?? false)->max(fn ($comment) => max($comment['created'] ?? 0, $comment['updated'] ?? 0)) ?? 0);
    }

    public static function lastReminderActivitySql(): string
    {
        return "(SELECT MAX(COALESCE(json_extract(e.evidence,'$.reminder_activity_ms'), MAX(COALESCE(CAST(strftime('%s',r.sent_at) AS INTEGER)*1000+999,0),COALESCE(CAST(strftime('%s',d.delivered_at) AS INTEGER)*1000+999,0)))) FROM reminder_rules r LEFT JOIN deliveries d ON d.reminder_rule_id=r.id AND d.status IN ('accepted','manual') LEFT JOIN action_events e ON e.event_key IN ('manual-email:'||r.id,'api-email:'||r.id,'reconciled-email:'||r.id) WHERE r.ticket_id=tickets.id AND (r.sent_at IS NOT NULL OR d.delivered_at IS NOT NULL))";
    }

    public function scopeReminderActivity(Builder $query, string $state = 'actionable'): Builder
    {
        $sent = self::lastReminderActivitySql();
        $activity = "MAX(COALESCE(json_extract(tickets.payload,'$.updated'),0),COALESCE(CAST(strftime('%s',tickets.source_updated_at) AS INTEGER)*1000,0),COALESCE(CAST(strftime('%s',tickets.source_created_at) AS INTEGER)*1000,0),COALESCE((SELECT MAX(MAX(COALESCE(json_extract(reply.value,'$.created'),0),COALESCE(json_extract(reply.value,'$.updated'),0))) FROM json_each(tickets.comments) reply WHERE COALESCE(json_extract(reply.value,'$.deleted'),0)=0),0))";

        return match ($state) {
            'waiting' => $query->whereRaw("$sent IS NOT NULL AND $activity <= $sent"),
            'new' => $query->whereRaw("$sent IS NOT NULL AND $activity > $sent"),
            'never' => $query->whereRaw("$sent IS NULL"),
            default => $query->whereRaw("($sent IS NULL OR $activity > $sent)"),
        };
    }

    public function scopeQueue(Builder $query, string $queue, int $followupDays = 3, bool $includeReminded = false): Builder
    {
        if (! $includeReminded) {
            $query->reminderActivity();
        }

        return match ($queue) {
            'closure' => $query->closureCandidates(),
            'standup' => $query->standup(),
            'mine' => $query->actor(['Product manager']),
            'pending' => $query->where('status', 'Pending'),
            'followup' => $query->where('resolved', false)->quiet($followupDays)->where(fn ($part) => $part->whereNull('status')->orWhere('status', '!=', 'IT verification')->orWhere(fn ($verification) => $verification->inVerificationFor(self::VERIFICATION_EXPECTED_DAYS))),
            'unreviewed' => $query->where(fn ($q) => $q->whereNull('reviewed_version')->orWhereColumn('version', '!=', 'reviewed_version')),
            'review' => $query->where('status', 'Waiting for review'),
            'new' => $query->where('status', 'Pending')->whereNull('reviewed_version'),
            'replies' => $query->whereNotNull('reviewed_version')->whereColumn('version', '!=', 'reviewed_version'),
            'priority' => $query->where('priority_review', true),
            'reporter' => $query->actor(['Reporter']),
            'qa' => $query->where('status', 'IT verification'),
            'development' => $query->whereIn('status', ['Confirmed', 'Being handled']),
            'stale' => $query->where(fn ($q) => $q->whereIn('status', self::decisionStatuses())->orWhere('source_updated_at', '<', now()->subDays(30))),
            'unclear' => $query->whereNotIn('status', array_keys(self::STATUS_ACTORS))->where(fn ($q) => $q->where('next_actor', 'Unclear')->orWhereColumn('action_version', '!=', 'version')),
            default => $query,
        };
    }

    public function scopeReviewLabel(Builder $query, array $states): Builder
    {
        $has = "EXISTS (SELECT 1 FROM json_each(tickets.tags) label WHERE json_extract(label.value,'$.name') = ?)";

        return $query->where(function ($part) use ($states, $has) {
            foreach ($states as $state) {
                $part->orWhere(function ($condition) use ($state, $has) {
                    if ($state === 'peer') {
                        $condition->whereRaw($has, [self::REVIEW_LABELS['peer']]);
                    } else {
                        $condition->whereRaw(in_array($state, ['blue', 'both'], true) ? $has : 'NOT '.$has, [self::REVIEW_LABELS['blue']])
                            ->whereRaw(in_array($state, ['green', 'both'], true) ? $has : 'NOT '.$has, [self::REVIEW_LABELS['green']]);
                    }
                });
            }
        });
    }

    public function scopeClosureCandidates(Builder $query): Builder
    {
        $last = "SELECT json_extract(reply.value,'$.author.id') AS author, LOWER(COALESCE(json_extract(reply.value,'$.text'),'')) AS text FROM json_each(tickets.comments) reply WHERE COALESCE(json_extract(reply.value,'$.deleted'),0)=0 AND COALESCE(json_extract(reply.value,'$.text'),'') NOT LIKE '[Automatic Message]%' ORDER BY CAST(json_extract(reply.value,'$.created') AS INTEGER) DESC,json_extract(reply.value,'$.id') DESC LIMIT 1";
        $affirmations = ['works now', 'working now', 'works fine', 'working fine', 'works correctly', 'everything works', 'everything is fine now', 'all working', 'successfully tested', 'tested successfully', 'can be closed', 'please close', 'you can close', 'request is fulfilled', 'issue is resolved', 'problem is solved', 'funktioniert jetzt', 'funktioniert einwandfrei', 'alles funktioniert', 'kann geschlossen werden', 'tout fonctionne', 'ça fonctionne', 'vous pouvez fermer'];
        $unresolved = ['?', 'not ', "n't", 'still ', 'remaining', 'but ', 'however', 'only ', 'except', 'need', 'waiting', 'pending', 'blocked', 'partly', 'partially', 'nicht', 'noch ', 'fehlt', 'aber ', 'nur ', 'außer', 'teilweise', 'pas ', 'mais ', 'manque', 'sauf'];

        return $query->where('resolved', false)->whereNotIn('status', ['Confirmed', 'Being handled', 'IT verification'])->whereRaw('COALESCE('.self::standupSignalSql().",'') != 'changes'")->whereRaw("EXISTS (SELECT 1 FROM ($last) last_reply WHERE last_reply.author = json_extract(tickets.reporter,'$.id') AND (".implode(' OR ', array_fill(0, count($affirmations), 'last_reply.text LIKE ?')).') AND '.implode(' AND ', array_fill(0, count($unresolved), 'last_reply.text NOT LIKE ?')).')', array_map(fn ($phrase) => '%'.$phrase.'%', [...$affirmations, ...$unresolved]));
    }

    public static function decisionStatuses(?string $family = null): array
    {
        $field = collect(Integration::find('youtrack')?->settings['fields'] ?? [])->firstWhere('field.name', 'Status');

        return collect(['On Hold', 'Examination'])->merge(collect($field['bundle']['values'] ?? [])->pluck('name'))
            ->merge(self::query()->whereNotNull('status')->distinct()->pluck('status'))
            ->filter(fn ($status) => preg_match('/^(On Hold|Examination)(?:_\d+)?$/i', $status) && ($family === null || preg_match('/^'.preg_quote($family, '/').'(?:_\d+)?$/i', $status)))
            ->unique()->values()->all();
    }

    public function latestFinding(): HasOne
    {
        return $this->hasOne(QaReport::class)->ofMany(['id' => 'max'], fn ($query) => $query->where(fn ($finding) => $finding->where('mode', '!=', 'notes')->orWhereNotNull('report->callback_hash')));
    }

    public static function standupSettings(): array
    {
        return array_replace(['tags' => [], 'include_development' => true, 'include_examination' => true, 'quiet_days' => 3], Workspace::preference('standup_view', []));
    }

    public static function standupSignalSql(string $table = 'tickets'): string
    {
        $body = "LOWER(COALESCE(json_extract(reply.value,'$.text'),''))";
        $markers = ["\n>", '<blockquote', '<p id="reply-intro"', "<p id='reply-intro'"];
        $ends = array_map(fn ($marker) => "COALESCE(NULLIF(INSTR($body,'".str_replace("'", "''", $marker)."'),0),LENGTH($body)+1)", $markers);
        $text = "SUBSTR($body,1,MIN(".implode(',', $ends).')-1)';
        $routine = "$text LIKE '[automatic message]%the code for % is now in staging:%' OR $text LIKE '[automatic message]%the requested changes % have been released%' OR $text LIKE '[automatic message]%relevant pull requests for %'";
        $claim = "SUBSTR(TRIM($body),1,80)";
        foreach (['i’m ' => 'i am ', "i'm " => 'i am ', 'we’re ' => 'i am ', "we're " => 'i am ', 'we are ' => 'i am ', 'moving ' => 'setting ', 'the ticket ' => 'this ticket ', 'ticket back ' => 'ticket ', 'ticket in ' => 'ticket to '] as $from => $to) {
            $claim = "REPLACE($claim,'".str_replace("'", "''", $from)."','$to')";
        }
        $cases = [];
        foreach (array_keys(self::STATUS_ACTORS) as $stated) {
            $compatible = match ($stated) {
                'Being handled' => "'Being handled','IT verification','Confirmed'",
                'Confirmed', 'IT verification' => "'$stated','Being handled'",
                default => "'$stated'",
            };
            $prefix = 'i am setting this ticket to '.strtolower($stated);
            $cases[] = "WHEN tickets.status NOT IN ($compatible) AND json_extract(reply.value,'$.author.id') = json_extract(tickets.assignee,'$.id') AND ($claim = '$prefix' OR $claim GLOB '{$prefix}[^a-z0-9_]*') THEN 'mismatch'";
        }
        foreach (self::STANDUP_SIGNALS as $kind => $phrases) {
            $match = '('.implode(' OR ', array_map(fn ($phrase) => "$text LIKE '%".str_replace("'", "''", $phrase)."%'", $phrases)).')';
            if ($kind === 'feedback') {
                $match = '('.$match.' OR '.implode(' OR ', array_map(fn ($pattern) => "$text GLOB '$pattern'", self::REPORTED_SHORTFALLS)).')';
            }
            $status = match ($kind) {
                'blocked' => "tickets.status IN ('Confirmed','Being handled','IT verification') AND json_extract(reply.value,'$.author.id') = json_extract(tickets.assignee,'$.id')",
                'clarify' => "tickets.status IN ('Confirmed','Being handled','IT verification','Waiting for review')",
                'feedback' => "tickets.status IN ('Confirmed','Being handled','IT verification','Waiting for review') AND json_extract(reply.value,'$.author.id') = json_extract(tickets.reporter,'$.id')",
                'scope' => "(tickets.status IN ('Confirmed','Being handled','On Hold','Examination') OR tickets.status GLOB 'Examination_[0-9]*' OR tickets.status GLOB 'On Hold_[0-9]*')",
                default => "tickets.status IN ('Confirmed','Being handled','IT verification','Waiting for review')",
            };
            $human = $kind === 'changes' ? '' : " AND $body NOT LIKE '[automatic message]%'";
            $cases[] = "WHEN ($status)$human AND $match THEN '$kind'";
        }

        $statusChanged = "(SELECT MAX(CAST(json_extract(change.value,'$.timestamp') AS INTEGER)) FROM json_each(tickets.activities) change WHERE json_extract(change.value,'$.field.name')='Status' AND CAST(json_extract(change.value,'$.timestamp') AS INTEGER) <= ".now()->getTimestampMs().')';
        $unknownHistory = "CASE WHEN COALESCE(json_type(tickets.activities),'null')='null' THEN CAST(strftime('%s',tickets.source_updated_at) AS INTEGER)*1000 END";
        $last = "SELECT value FROM json_each(tickets.comments) WHERE COALESCE(json_extract(value,'$.deleted'),0)=0 ORDER BY CAST(json_extract(value,'$.created') AS INTEGER) DESC,json_extract(value,'$.id') DESC LIMIT 1";

        return str_replace('tickets.', $table.'.', "(SELECT CASE WHEN CAST(json_extract(reply.value,'$.created') AS INTEGER) < COALESCE($statusChanged,$unknownHistory,0) OR ($routine) THEN NULL ".implode(' ', $cases)." END FROM ($last) reply)");
    }

    public function scopeDiscussionSignal(Builder $query): Builder
    {
        return $query->where(fn ($part) => $part->whereRaw(self::standupSignalSql().' IS NOT NULL')
            ->orWhereHas('latestFinding', fn ($finding) => $finding->where('verdict', 'Local Fail')->whereColumn('qa_reports.report->source_version', 'tickets.version')));
    }

    public function scopeInVerificationFor(Builder $query, int $workingDays): Builder
    {
        $cutoff = now()->timezone('Africa/Kigali')->startOfDay();
        if ($cutoff->isWeekend()) {
            $cutoff = $cutoff->previousWeekday();
        }
        $entered = "(SELECT CASE WHEN EXISTS (SELECT 1 FROM json_each(change.value,'$.added') added WHERE json_extract(added.value,'$.name')='IT verification') THEN json_extract(change.value,'$.timestamp') END FROM json_each(tickets.activities) change WHERE json_extract(change.value,'$.field.name')='Status' AND CAST(json_extract(change.value,'$.timestamp') AS INTEGER) BETWEEN 1 AND ? ORDER BY CAST(json_extract(change.value,'$.timestamp') AS INTEGER) DESC LIMIT 1)";

        return $query->where('status', 'IT verification')->whereRaw($entered.' < ?', [now()->getTimestampMs(), $cutoff->subWeekdays($workingDays - 1)->getTimestampMs()]);
    }

    public function scopeQuiet(Builder $query, int $days): Builder
    {
        return $query->whereRaw("COALESCE((SELECT MAX(CAST(json_extract(reply.value, '$.created') AS INTEGER)) FROM json_each(tickets.comments) AS reply WHERE COALESCE(json_extract(reply.value, '$.deleted'), 0) = 0), CAST(strftime('%s', tickets.source_created_at) AS INTEGER) * 1000) <= ?", [now()->subDays(max(1, $days))->getTimestampMs()]);
    }

    public function scopeStandupEligible(Builder $query): Builder
    {
        $quietDays = (int) self::standupSettings()['quiet_days'];

        return $query->standupOwned()->where(fn ($part) => $part->whereRaw("NULLIF(json_extract(tickets.assignee,'$.id'),'') IS NOT NULL")->orWhereIn('priority', ['Critical', 'Show-stopper']))
            ->where(fn ($part) => $part->where('priority_review', true)->orWhereNull('assignee->id')
                ->orWhereHas('latestFinding', fn ($finding) => $finding->where('verdict', 'Local Fail')->whereColumn('qa_reports.report->source_version', 'tickets.version'))
                ->orWhereRaw("COALESCE((SELECT CASE WHEN LOWER(LTRIM(json_extract(reply.value,'$.text'))) NOT LIKE '[automatic message]%' THEN 1 ELSE CAST(json_extract(reply.value,'$.created') AS INTEGER) <= ? AND LOWER(json_extract(reply.value,'$.text')) LIKE '%requested changes:%' || CHAR(10) || '> _%' END FROM json_each(tickets.comments) reply WHERE COALESCE(json_extract(reply.value,'$.deleted'),0)=0 ORDER BY CAST(json_extract(reply.value,'$.created') AS INTEGER) DESC,json_extract(reply.value,'$.id') DESC LIMIT 1),1)", [now()->subDays($quietDays)->getTimestampMs()]))
            ->where(fn ($part) => $part->where('status', '!=', 'IT verification')->orWhere(fn ($signal) => $signal->discussionSignal())->orWhere(fn ($age) => $age->inVerificationFor(6)))
            ->where(fn ($part) => $part->whereNull('status')->orWhere('status', '!=', 'IT verification')->orWhere('priority_review', true)->orWhereRaw("NULLIF(json_extract(tickets.assignee,'$.id'),'') IS NULL")
                ->orWhere(fn ($signal) => $signal->discussionSignal())->orWhere(fn ($quiet) => $quiet->quiet($quietDays)))
            ->where(fn ($part) => $part->whereNull('status')->orWhere('status', '!=', 'Being handled')->orWhere('priority_review', true)->orWhereRaw("NULLIF(json_extract(tickets.assignee,'$.id'),'') IS NULL")
                ->orWhere(fn ($signal) => $signal->discussionSignal())
                ->orWhereRaw("NOT EXISTS (SELECT 1 FROM json_each(tickets.activities) change, json_each(change.value,'$.added') added WHERE json_extract(change.value,'$.field.name')='Status' AND json_extract(added.value,'$.name')='Being handled' AND CAST(json_extract(change.value,'$.timestamp') AS INTEGER) > ? AND CAST(json_extract(change.value,'$.timestamp') AS INTEGER) <= ?)", [now()->subDays($quietDays)->getTimestampMs(), now()->getTimestampMs()]));
    }

    public function scopeStandupOwned(Builder $query): Builder
    {
        return $query->where('resolved', false)->where(fn ($part) => $part->whereIn('status', ['Confirmed', 'Being handled', 'IT verification'])
            ->orWhere(fn ($decision) => $decision->where(fn ($status) => $status->whereIn('status', ['On Hold', 'Examination'])->orWhereRaw("status GLOB 'Examination_[0-9]*' OR status GLOB 'On Hold_[0-9]*'"))
                ->where('next_actor', 'Developer')->whereColumn('action_version', 'version')->whereRaw("TRIM(COALESCE(action_evidence,'')) != ''")));
    }

    public function scopeUrgent(Builder $query, int $days): Builder
    {
        $since = now()->subDays(max(1, $days))->getTimestampMs();

        return $query->whereIn('priority', ['Critical', 'Show-stopper'])->whereRaw("NOT EXISTS (SELECT 1 FROM json_each(tickets.activities) change, json_each(change.value,'$.added') added WHERE json_extract(change.value,'$.field.name')='Status' AND json_extract(added.value,'$.name') IN ('Being handled','IT verification') AND CAST(json_extract(change.value,'$.timestamp') AS INTEGER) > ? AND CAST(json_extract(change.value,'$.timestamp') AS INTEGER) <= ?)", [$since, now()->getTimestampMs()])
            ->whereRaw("NOT EXISTS (SELECT 1 FROM json_each(tickets.comments) reply WHERE COALESCE(json_extract(reply.value,'$.deleted'),0)=0 AND json_extract(reply.value,'$.author.id') = json_extract(tickets.assignee,'$.id') AND CAST(json_extract(reply.value,'$.created') AS INTEGER) > ?)", [$since]);
    }

    public function scopeMeetingState(Builder $query, array $states, string $day): Builder
    {
        $rows = fn (string $alias, string $where) => "EXISTS (SELECT 1 FROM standup_items $alias JOIN standup_meetings {$alias}m ON {$alias}m.id = $alias.meeting_id WHERE $alias.ticket_id = tickets.id AND $where)";
        $latest = 'NOT EXISTS (SELECT 1 FROM standup_items n JOIN standup_meetings nm ON nm.id = n.meeting_id WHERE n.topic_key = i.topic_key AND nm.day > im.day AND nm.day <= ?)';
        $quietDays = (int) self::standupSettings()['quiet_days'];

        return $query->where(function ($part) use ($states, $day, $rows, $latest, $quietDays) {
            foreach ($states as $state) {
                match ($state) {
                    'urgent' => $part->orWhere(fn ($q) => $q->urgent($quietDays)),
                    'blocker' => $part->orWhere(fn ($q) => $q->discussionSignal()->orWhereRaw($rows('i', "im.day <= ? AND i.outcome = 'blocked' AND $latest"), [$day, $day])),
                    'stalled' => $part->orWhere(fn ($q) => $q->quiet($quietDays)),
                    'verification' => $part->orWhere(fn ($q) => $q->inVerificationFor(self::VERIFICATION_EXPECTED_DAYS)),
                    'ownership' => $part->orWhereRaw("NULLIF(json_extract(tickets.assignee,'$.id'),'') IS NULL"),
                    'pending' => $part->orWhereRaw($rows('i', "im.day < ? AND i.discussed_at IS NOT NULL AND i.outcome != 'done' AND NOT EXISTS (SELECT 1 FROM standup_items n JOIN standup_meetings nm ON nm.id = n.meeting_id WHERE n.topic_key = i.topic_key AND n.outcome = 'done' AND nm.day >= im.day AND nm.day <= ?)"), [$day, $day]),
                    'overdue' => $part->orWhereRaw($rows('i', "im.day <= ? AND i.outcome != 'done' AND i.due_at < ? AND $latest"), [$day, $day, $day]),
                    'discussed' => $part->orWhereRaw($rows('i', 'im.day < ? AND i.discussed_at IS NOT NULL'), [$day]),
                    'repeated' => $part->orWhereRaw('(SELECT COUNT(*) FROM standup_items i JOIN standup_meetings im ON im.id = i.meeting_id WHERE i.ticket_id = tickets.id AND im.day <= ? AND i.discussed_at IS NOT NULL) >= 2', [$day]),
                    default => null,
                };
            }
        });
    }

    public function scopeStandup(Builder $query, ?string $day = null): Builder
    {
        $settings = self::standupSettings();
        $today = now()->timezone('Africa/Kigali')->toDateString();
        $hidden = ($day ?? $today) === $today ? collect(Workspace::preference('standup_deferred', []))->filter(fn ($row) => ($row['until'] ?? '') > $today)->keys()->all() : [];

        return $query->standupEligible()->whereNotIn('id', $hidden)->whereNotExists(function ($done) use ($day, $today) {
            $done->selectRaw('1')->from('standup_items as finished')->join('standup_meetings as meeting', 'meeting.id', '=', 'finished.meeting_id')
                ->whereColumn('finished.ticket_id', 'tickets.id')->where('meeting.day', '<=', $day ?? $today)->where('finished.outcome', 'done')->whereColumn('finished.source->version', 'tickets.version');
        })->where(function ($attention) use ($settings) {
            $attention->where(fn ($stalled) => $stalled->quiet((int) ($settings['quiet_days'] ?? 3))
                ->where(fn ($owned) => $owned->where('status', '!=', 'Confirmed')
                    ->orWhereRaw("(SELECT json_extract(change.value,'$.added[0].name') = 'Confirmed' AND json_extract(change.value,'$.removed[0].name') IN ('Waiting for review','IT verification','Done') AND CAST(json_extract(change.value,'$.timestamp') AS INTEGER) <= ? FROM json_each(tickets.activities) change WHERE json_extract(change.value,'$.field.name') = 'Status' AND CAST(json_extract(change.value,'$.timestamp') AS INTEGER) <= ? ORDER BY CAST(json_extract(change.value,'$.timestamp') AS INTEGER) DESC LIMIT 1)", [now()->subDays((int) $settings['quiet_days'])->getTimestampMs(), now()->getTimestampMs()])))
                ->orWhere(fn ($part) => $part->discussionSignal())
                ->orWhereNull('assignee->id')->orWhere(fn ($part) => $part->urgent((int) ($settings['quiet_days'] ?? 3)))->orWhere('priority_review', true);
        })->where(function ($part) use ($settings) {
            $part->where('status', 'IT verification');
            if ($settings['include_development'] ?? true) {
                $part->orWhereIn('status', ['Confirmed', 'Being handled']);
            }
            if ($settings['include_examination'] ?? true) {
                $part->orWhereIn('status', self::decisionStatuses());
            }
        })->when($settings['tags'] ?? [], fn ($part, $tags) => $part->whereRaw("EXISTS (SELECT 1 FROM json_each(tickets.tags) AS tag WHERE json_extract(tag.value,'$.id') IN (".implode(',', array_fill(0, count($tags), '?')).'))', $tags));
    }

    public function standupHint(): array
    {
        $kind = preg_match('/^Examination(?:_\d+)?$/i', $this->status ?? '') ? 'examination' : ($this->status === 'IT verification' ? 'peer' : ($this->status === 'Confirmed' ? 'continue' : 'development'));
        $finding = $this->relationLoaded('latestFinding') ? $this->latestFinding : null;
        if ($finding?->verdict === 'Local Pass' && $kind === 'examination') {
            $kind = 'reviewed';
        }
        $last = collect($this->comments ?? [])->reject(fn ($comment) => $comment['deleted'] ?? false)->sortBy([['created', 'desc'], ['id', 'desc']])->first();
        $signal = $this->getAttribute('standup_signal');
        $lastChange = collect($this->activities ?? [])->filter(fn ($change) => ($change['field']['name'] ?? null) === 'Status' && ($change['timestamp'] ?? 0) <= now()->getTimestampMs())->sortByDesc('timestamp')->first();
        $statusChanged = $lastChange['timestamp'] ?? ($this->activities === null ? $this->source_updated_at?->getTimestampMs() : 0) ?? 0;
        $reopened = $this->status === 'Confirmed' && ($lastChange['added'][0]['name'] ?? '') === 'Confirmed' && in_array($lastChange['removed'][0]['name'] ?? '', ['Waiting for review', 'IT verification', 'Done'], true);
        $currentReply = $last && ($last['created'] ?? 0) >= $statusChanged;
        $text = preg_split('/\n>|<blockquote|<p id=[\x{0022}\x{0027}]reply-intro[\x{0022}\x{0027}]/iu', $last['text'] ?? '', 2)[0];
        $routine = preg_match('/^\[Automatic Message\].*(?:The code for .* is now in staging:|The requested changes .* have been released|Relevant pull requests for )/isu', $text);
        $enteredVerification = $this->status === 'IT verification' ? collect($this->activities ?? [])->filter(fn ($change) => ($change['field']['name'] ?? null) === 'Status' && collect($change['added'] ?? [])->contains('name', 'IT verification') && ($change['timestamp'] ?? 0) <= now()->getTimestampMs())->max('timestamp') : null;
        $verificationDays = $enteredVerification ? (int) Carbon::createFromTimestampMs($enteredVerification)->timezone('Africa/Kigali')->startOfDay()->diffInWeekdays(now()->timezone('Africa/Kigali')->startOfDay()) : null;
        $overdueVerification = $verificationDays >= self::VERIFICATION_EXPECTED_DAYS;
        if ($currentReply && ! $routine && ! array_key_exists('standup_signal', $this->getAttributes())) {
            foreach (self::STANDUP_SIGNALS as $candidate => $phrases) {
                $eligible = match ($candidate) {
                    'blocked' => in_array($this->status, ['Confirmed', 'Being handled', 'IT verification'], true) && ($last['author']['id'] ?? null) === ($this->assignee['id'] ?? ''),
                    'clarify' => isset(self::STATUS_ACTORS[$this->status]),
                    'feedback' => isset(self::STATUS_ACTORS[$this->status]) && ($last['author']['id'] ?? null) === ($this->reporter['id'] ?? ''),
                    'scope' => in_array($this->status, ['Confirmed', 'Being handled']) || preg_match('/^(On Hold|Examination)(?:_\d+)?$/i', $this->status ?? ''),
                    default => in_array($this->status, array_keys(self::STATUS_ACTORS)),
                };
                $matches = collect($phrases)->contains(fn ($phrase) => str_contains(strtolower($text), $phrase))
                    || ($candidate === 'feedback' && collect(self::REPORTED_SHORTFALLS)->contains(fn ($pattern) => fnmatch($pattern, strtolower($text))));
                if ($eligible && ($candidate === 'changes' || ! str_starts_with(strtolower(ltrim($text)), '[automatic message]')) && $matches) {
                    $signal = $candidate;
                    break;
                }
            }
        }
        $recent = $last && ! str_starts_with(strtolower(ltrim($last['text'] ?? '')), '[automatic message]') && ($last['author']['id'] ?? '') === ($this->assignee['id'] ?? null) && $last['created'] >= now()->subDays(3)->getTimestampMs();
        $attention = match (true) {
            ! ($this->assignee['id'] ?? null) => 'Agree a developer owner.',
            $finding?->verdict === 'Local Fail' && ($finding->report['source_version'] ?? null) === $this->version => 'The latest saved checks found an issue on this ticket version.',
            $this->priority_review => 'Priority was flagged for review.',
            in_array($this->priority, ['Critical', 'Show-stopper'], true) => 'Urgent issue. Agree the next developer step and target date.',
            $overdueVerification => __('In IT verification for :days working days, longer than the expected two weeks.', ['days' => $verificationDays]),
            $this->status === 'IT verification' && $verificationDays > 5 => 'Internal verification has taken more than 5 working days.',
            $reopened => 'This ticket returned to development after review or completion.',
            (bool) $last => trans_choice('No reply for :count day. Last reply by :name.|No reply for :count days. Last reply by :name.', $days = (int) floor((now()->getTimestampMs() - $last['created']) / 86400000), ['count' => $days, 'name' => $last['author']['fullName'] ?? $last['author']['login'] ?? __('Unknown author')]),
            $statusChanged > 0 => __('No replies since it moved to :status on :date.', ['status' => __($this->status), 'date' => Carbon::createFromTimestampMs($statusChanged)->timezone('Africa/Kigali')->translatedFormat('d M')]),
            default => 'No replies yet. Agree the first concrete step.',
        };
        $discussion = match ($signal) {
            'blocked' => ['The developer reported a blocker.', 'What is blocking this work, and who can unblock the next step?'],
            'changes' => ['The latest PR review requests changes.', 'What changes remain, who owns them, and does the current status match the next step?'],
            'clarify' => ['A colleague needs review steps or a developer explanation.', 'What answer or test steps does this colleague need before the review can continue?'],
            'feedback' => ['The reporter reported a problem or asked a review question.', 'Answer the latest feedback using the existing example. Is more development needed, or what exactly should the reporter test?'],
            'scope' => ['The latest reply changes or clarifies the agreed scope.', 'Confirm the latest agreed scope, what is already covered, and who owns the remaining work.'],
            default => null,
        };
        if ($signal === 'feedback' && preg_match('/\b(\d+(?:[.,]\d+)*)\s*(?:[\p{L}]+\s*)?,\s*(?:but only|got|actual)\s+(\d+(?:[.,]\d+)*)\b/iu', $text, $quantities)) {
            $discussion[1] = __('Where does the result change from :expected to :actual in the reported example?', ['expected' => $quantities[1], 'actual' => $quantities[2]]);
        }
        $reviewPoint = null;
        if ($signal === 'changes' && preg_match('/^\[Automatic Message\].*?Requested changes:\s*\n(?<review>>.*)/is', trim($last['text'] ?? ''), $review)
            && preg_match('/^>\s*\*\*(?:\d+[.)]\s*)?([^*\r\n]+)\*\*/m', $review['review'], $heading)) {
            $reviewPoint = (string) Str::of(strip_tags($heading[1]))->squish()->limit(140);
            $discussion[1] = __('What remains to address “:issue”, and who owns the next step?', ['issue' => $reviewPoint]);
        }
        if ($discussion) {
            $attention = $discussion[0];
        }
        $why = $discussion ? match ($signal) {
            'blocked' => 'The assigned developer explicitly said work cannot continue. Agree the dependency and the person who can resolve it.',
            'changes' => 'Developers need to agree which review changes remain and who will make them before testing can continue.',
            'clarify' => 'The review cannot move forward without clear steps or an explanation from the developer.',
            'feedback' => 'The reporter has raised a problem or question. Developers should check it before asking the reporter to test again.',
            'scope' => 'The agreed work may have changed. Developers need to confirm what to build and avoid doing work that is no longer needed.',
        } : match (true) {
            ! ($this->assignee['id'] ?? null) => 'There is no assigned developer. Agree who will own the next step so this issue can move forward.',
            $finding?->verdict === 'Local Fail' && ($finding->report['source_version'] ?? null) === $this->version => 'A saved check failed on this ticket version. Review the finding and agree the fix or the next check.',
            $kind === 'reviewed' => 'Local checks passed, but that alone does not settle any remaining work. Agree whether there is anything left for a developer.',
            $this->priority_review => 'The priority was flagged for review. Compare the actual impact before deciding whether it should change.',
            in_array($this->priority, ['Critical', 'Show-stopper'], true) => 'This ticket has Critical or Show-stopper priority. Confirm the impact, owner and next step.',
            $overdueVerification => 'Internal testing should finish within two weeks. Agree what blocks it, who will finish the checks, and when.',
            $this->status === 'IT verification' && $verificationDays > 5 => 'Internal testing has stayed open for more than 5 working days. Agree what blocks it, who will finish the checks, and when.',
            $kind === 'examination' => 'A developer decision is still needed. Use the existing examples to decide whether work can start or whether the request is no longer needed.',
            default => 'Agree the next step, owner and date. Check progress before treating a quiet ticket as blocked.',
        };
        $mismatch = $currentReply && preg_match('/^(?:I am|I\x{2019}m|I\x{0027}m|We are|We\x{2019}re|We\x{0027}re) (?:setting|moving) (?:this|the) ticket (?:back )?(?:to|in) (IT verification|Waiting for review|Confirmed|Being handled)\b/iu', trim($last['text'] ?? ''), $statedStatus) && strcasecmp($statedStatus[1], $this->status ?? '') !== 0;
        $mismatch = $mismatch && ! ((in_array($this->status, ['Confirmed', 'IT verification'], true) && strcasecmp($statedStatus[1], 'Being handled') === 0) || ($this->status === 'Being handled' && in_array(strtolower($statedStatus[1]), ['confirmed', 'it verification'], true)));
        if ($mismatch) {
            if (($last['author']['id'] ?? null) === ($this->assignee['id'] ?? '')) {
                $signal = 'mismatch';
            }
            $attention = __('Current status: :current. The latest reply says it is moving to :mentioned.', ['current' => __($this->status), 'mentioned' => __($statedStatus[1])]);
            $why = 'Agree the actual next step and its owner, then review the status if needed. The reply alone does not justify an automatic status change.';
            $discussion = [$attention, 'Which step is actually next, who owns it, and does the status need updating?'];
        }

        return ['kind' => $kind, 'attention' => $attention, 'why' => $why, 'mismatch' => (bool) $mismatch, 'reason' => match ($kind) {
            'reviewed' => 'The latest saved local checks passed. Agree whether any separate follow-up work remains.',
            'examination' => 'This ticket is waiting for a developer decision in Examination.',
            'peer' => 'Peer review needs an owner and a decision.', 'continue' => 'The next step depends on development.', default => 'Agree the next developer step and target date.'
        }, 'question' => $discussion ? $discussion[1] : ($recent ? 'Your latest update is recent. Does it resolve this item, or which owner and target date still need agreement?' : match ($kind) {
            'reviewed' => 'Can we close the reported issue, or who will handle the separate follow-up work?',
            'examination' => 'What did we find, what work remains, and can this move to Confirmed or be closed?',
            'peer' => 'Who will complete the peer review, what remains to check, and when can it finish?',
            'continue' => $reopened ? 'What still needs changing after review, and who is picking it up?' : 'Who will take the next step, what work remains, and by when?',
            default => 'What remains to finish, what is blocked, and what is the next committed date?'
        }), 'review_point' => $reviewPoint, 'last' => $last, 'recent_developer_reply' => $recent, 'overdue_verification' => $overdueVerification, 'verification_days' => $verificationDays, 'finding' => $finding, 'signal' => $signal];
    }

    public function suggestedAction(): array
    {
        if ($this->resolved) {
            return ['label' => 'Review the outcome', 'reason' => 'YouTrack marks this ticket resolved. Check the result before deciding whether anything remains.', 'mode' => 'acceptance'];
        }
        if (! isset(self::STATUS_ACTORS[$this->status]) && $this->next_actor === 'Reporter' && $this->action_evidence) {
            return ['label' => 'Check reporter feedback', 'reason' => $this->action_evidence, 'mode' => 'analysis'];
        }
        if ($this->status === 'Waiting for review') {
            return ['label' => 'Check reporter feedback', 'reason' => 'The status says the change is on PROD and ready for reporter testing. Read the latest feedback before preparing a reminder. Deployment and QA evidence are recorded separately.', 'mode' => 'analysis'];
        }
        if ($this->status === 'IT verification') {
            return ['label' => 'Review internal testing', 'reason' => 'Internal testing and peer review are next. Verify the result; this status alone does not prove deployment or a QA pass.', 'mode' => 'acceptance'];
        }
        if ($this->status === 'Confirmed') {
            return ['label' => 'Ready for development', 'reason' => 'Requirements or reviewed feedback are ready for developer action. The developer moves this ticket to Being handled when picking it up.', 'mode' => 'analysis'];
        }
        if ($this->status === 'Being handled') {
            return ['label' => 'Check progress and blockers', 'reason' => 'The developer has picked up this ticket. Review progress, blockers and the next step.', 'mode' => 'analysis'];
        }

        return ['label' => 'Investigate and suggest a next step', 'reason' => 'Use the current ticket and conversation to clarify the request, reproduce a reported issue, or identify missing information.', 'mode' => 'intake'];
    }

    public function reminderRoleAllowed(string $role): bool
    {
        return ! isset(self::STATUS_ACTORS[$this->status]) || ($role === 'reporter' ? $this->status === 'Waiting for review' : self::STATUS_ACTORS[$this->status] === 'Developer');
    }

    public function sourceUrl(): string
    {
        return 'https://bildaudigital.youtrack.cloud/issue/'.rawurlencode($this->identifier);
    }
}
