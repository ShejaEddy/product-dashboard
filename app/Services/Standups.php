<?php

namespace App\Services;

use App\Models\PersonalReminder;
use App\Models\Ticket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Standups
{
    public const DEVELOPERS = [
        '1-218' => ['Fred Shema', 'Fred', 'fred.shema'],
        '1-4' => ['Yves Niyobuhungiro', 'Yves', 'yves.niyobuhungiro'],
        '1-2' => ['Stanimir Stoyanov', 'Stan', 'Stanimir', 'stanimir.stoyanov'],
        '1-3' => ['Vainqueur Bihame', 'Vainqueur', 'Bihame Vainqueur', 'vainqueur.bihame'],
    ];

    private const CURRENT_TOPIC = "(i.ticket_id IS NULL OR json_extract(i.source,'$.version') = t.version
        OR i.outcome IN ('blocked','done') OR i.discussed_at IS NOT NULL
        OR i.due_at IS NOT NULL OR NULLIF(TRIM(i.decision),'') IS NOT NULL)";

    public static function developerName(array|string|null $person): ?string
    {
        if (is_array($person)) {
            return self::DEVELOPERS[$person['id'] ?? ''][0] ?? null;
        }
        $name = Str::lower(preg_replace('/\s+/u', ' ', trim($person ?? '')));
        foreach (self::DEVELOPERS as $aliases) {
            if (in_array($name, array_map(Str::lower(...), $aliases), true)) {
                return $aliases[0];
            }
        }

        return null;
    }

    public function prepare(string $day, iterable $tickets, array $explicitIds = []): void
    {
        DB::transaction(function () use ($day, $tickets, $explicitIds) {
            DB::table('standup_meetings')->insertOrIgnore(['day' => $day, 'agenda' => '', 'created_at' => now(), 'updated_at' => now()]);
            $meeting = DB::table('standup_meetings')->where('day', $day)->first();
            $tickets = collect($tickets);
            $ownedIds = Ticket::whereKey($tickets->pluck('id'))->standupOwned()->pluck('id')->all();
            $explicitIds = array_values(array_intersect($explicitIds, $ownedIds));
            $rows = [];
            $settled = [];
            $existing = DB::table('standup_items as i')->leftJoin('tickets as t', 't.id', '=', 'i.ticket_id')->where('i.meeting_id', $meeting->id)
                ->get(['i.id', 'i.topic_key', 'i.ticket_id', 'i.outcome', 'i.source', DB::raw(self::CURRENT_TOPIC.' as current_topic')]);
            $today = now()->timezone('Africa/Kigali')->toDateString();
            $hidden = $day === $today ? collect(Workspace::preference('standup_deferred', []))->filter(fn ($row) => ($row['until'] ?? '') > $today)->keys()->all() : [];
            $carry = DB::table('standup_items as i')->join('standup_meetings as m', 'm.id', '=', 'i.meeting_id')->where('m.day', '<', $day)
                ->leftJoin('tickets as t', 't.id', '=', 'i.ticket_id')
                ->where(fn ($part) => $part->whereNull('i.ticket_id')->orWhere('i.source->explicit', true)->orWhereNotNull('i.discussed_at'))
                ->where(fn ($part) => $part->whereNull('i.ticket_id')->orWhereIn('t.id', Ticket::standupOwned()->select('id')))
                ->when($hidden, fn ($q) => $q->where(fn ($part) => $part->whereNull('i.ticket_id')->orWhereNotIn('i.ticket_id', $hidden)))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('standup_items as newer')->join('standup_meetings as nm', 'nm.id', '=', 'newer.meeting_id')->whereColumn('newer.topic_key', 'i.topic_key')->whereColumn('nm.day', '>', 'm.day')->where('nm.day', '<', $day))
                ->whereRaw(self::CURRENT_TOPIC)->select('i.*')->get();
            foreach ($carry as $item) {
                if ($item->outcome === 'done') {
                    $settled[$item->ticket_id][] = json_decode($item->source ?: '{}', true)['version'] ?? null;

                    continue;
                }
                if ($item->ticket_id && $item->discussed_at) {
                    $item->source = json_encode(array_merge(json_decode($item->source ?: '{}', true), ['explicit' => true]));
                }
                $rows[$item->topic_key] = ['meeting_id' => $meeting->id, 'topic_key' => $item->topic_key, 'ticket_id' => $item->ticket_id, 'title' => $item->title, 'owner' => $item->owner, 'question' => $item->question, 'decision' => $item->decision, 'outcome' => $item->outcome, 'due_at' => $item->due_at, 'source' => $item->source, 'created_at' => now(), 'updated_at' => now()];
            }
            foreach ($existing->where('outcome', 'done') as $item) {
                $settled[$item->ticket_id][] = json_decode($item->source ?: '{}', true)['version'] ?? null;
            }
            $pending = $existing->where('current_topic', true)->where('outcome', '!=', 'done');
            $carriedIds = array_merge(array_column($rows, 'ticket_id'), $pending->pluck('ticket_id')->all());
            foreach ($tickets as $ticket) {
                if (! in_array($ticket->id, $explicitIds) || in_array($ticket->id, $carriedIds) || in_array($ticket->id, $hidden) || in_array($ticket->version, $settled[$ticket->id] ?? [], true)) {
                    continue;
                }
                $key = 'ticket:'.$ticket->id;
                if ($existing->contains('topic_key', $key)) {
                    $key .= ':'.$ticket->version;
                }
                $hint = $ticket->standupHint();
                $rows[$key] ??= ['meeting_id' => $meeting->id, 'topic_key' => $key, 'ticket_id' => $ticket->id, 'title' => $ticket->identifier.' · '.$ticket->summary,
                    'owner' => $ticket->assignee['fullName'] ?? $ticket->assignee['login'] ?? 'Owner needed', 'question' => ! in_array($ticket->status, ['Confirmed', 'Being handled', 'IT verification']) && ! $hint['signal'] ? __('What needs a decision on this ticket, who can help, and what is the next step?') : __($hint['question']), 'decision' => null, 'outcome' => 'pending', 'due_at' => null,
                    'source' => json_encode(['version' => $ticket->version, 'status' => $ticket->status, 'priority' => $ticket->priority, 'url' => $ticket->sourceUrl(), 'reason' => __('Explicitly added for discussion; review the current evidence.'), 'explicit' => true, 'last' => $hint['last'] ? ['name' => $hint['last']['author']['fullName'] ?? $hint['last']['author']['login'] ?? __('Unknown author'), 'at' => $hint['last']['created']] : null]), 'created_at' => now(), 'updated_at' => now()];
            }
            $added = 0;
            if ($rows) {
                $added = DB::table('standup_items')->insertOrIgnore(array_values($rows));
            }
            $selected = $pending->whereIn('ticket_id', $explicitIds)->pluck('id');
            if ($selected->isNotEmpty()) {
                $added += DB::table('standup_items')->whereIn('id', $selected)
                    ->where(fn ($part) => $part->whereNull('source->explicit')->orWhere('source->explicit', false))
                    ->update(['source' => DB::raw("json_set(COALESCE(source,'{}'),'$.explicit',json('true'))"), 'updated_at' => now()]);
            }
            if ($added) {
                DB::table('standup_meetings')->where('id', $meeting->id)->update(['agenda' => '', 'updated_at' => now()]);
                Workspace::record('Prepared stand-up meeting', $day, __('Meeting prepared. Pending topics were carried forward; nothing was sent.'), ['meeting_day' => $day], 'standup-prepare:'.$meeting->id.':'.hash('sha256', json_encode([array_keys($rows), $explicitIds])));
            }
        });
    }

    public function data(string $day): array
    {
        $meeting = DB::table('standup_meetings')->where('day', $day)->first();
        $history = DB::table('standup_items as i')->join('standup_meetings as m', 'm.id', '=', 'i.meeting_id')->where('m.day', '<=', $day)->whereNotNull('i.discussed_at')
            ->groupBy('i.topic_key')->selectRaw('i.topic_key, COUNT(*) as discussions, MAX(m.day) as last_discussed, MAX(i.discussed_at) as last_discussed_at')->get()->keyBy('topic_key');
        $today = now()->timezone('Africa/Kigali')->toDateString();
        $items = $meeting ? DB::table('standup_items as i')->leftJoin('tickets as t', 't.id', '=', 'i.ticket_id')->where('meeting_id', $meeting->id)
            ->when($day >= $today, fn ($q) => $q->whereRaw(self::CURRENT_TOPIC))
            ->select(['i.*', 't.identifier', 't.summary as current_summary', 't.version as current_version', 't.status as current_status', 't.priority as current_priority', 't.comments as current_comments', 't.assignee as current_assignee', 't.reporter as current_reporter', 't.source_updated_at as current_updated_at', 't.synced_at as current_synced_at'])->selectRaw(Ticket::standupSignalSql('t').' as current_signal')->orderByRaw("CASE i.outcome WHEN 'done' THEN 1 ELSE 0 END")->orderBy('i.owner')->orderBy('i.id')->get() : collect();
        $hidden = $day === $today ? collect(Workspace::preference('standup_deferred', []))->filter(fn ($row) => ($row['until'] ?? '') > $today)->keys()->all() : [];
        $eligibleTickets = Ticket::whereIn('id', $items->pluck('ticket_id')->filter())->standupOwned()->select(['id', 'status', 'priority', 'assignee', 'version', 'priority_review', 'activities', 'source_updated_at'])
            ->with(['latestFinding' => fn ($query) => $query->select('qa_reports.id', 'qa_reports.ticket_id', 'qa_reports.verdict')->selectRaw("json_object('source_version', json_extract(qa_reports.report, '$.source_version')) as report")])->get()->keyBy('id');
        $items = $items->reject(fn ($item) => $item->ticket_id && (! $eligibleTickets->has($item->ticket_id) || ($day >= $today && ! $item->discussed_at && ! (json_decode($item->source ?: '{}', true)['explicit'] ?? false))))->values();
        $items = $items->reject(fn ($item) => $item->outcome === 'done' || ($item->ticket_id && in_array($item->ticket_id, $hidden)))->values();
        $reminders = PersonalReminder::whereIn('origin_key', $items->map(fn ($item) => 'standup-topic:'.$item->topic_key)->all())->get(['id', 'origin_key', 'status', 'due_at'])->keyBy('origin_key');
        foreach ($items as $item) {
            $item->unassigned = $item->ticket_id && empty(json_decode($item->current_assignee ?: '{}', true)['id']);
            $item->last_reply = collect(json_decode($item->current_comments ?: '[]', true))->reject(fn ($comment) => $comment['deleted'] ?? false)->sortBy([['created', 'desc'], ['id', 'desc']])->first();
            $item->reminder = $reminders->get('standup-topic:'.$item->topic_key);
            $item->overdue = $item->outcome !== 'done' && $item->due_at && $item->due_at < $today;
            $discussedAt = isset($history[$item->topic_key]) ? Carbon::parse($history[$item->topic_key]->last_discussed_at)->getTimestampMs() : null;
            $item->since_discussion = null;
            if ($item->ticket_id && $discussedAt) {
                $change = collect($eligibleTickets->get($item->ticket_id)->activities ?? [])->filter(fn ($change) => ($change['field']['name'] ?? null) === 'Status' && ($change['timestamp'] ?? 0) >= $discussedAt && ($change['timestamp'] ?? 0) <= now()->getTimestampMs())->sortByDesc('timestamp')->first();
                $item->since_discussion = ['day' => $history[$item->topic_key]->last_discussed, 'reply' => ($item->last_reply['created'] ?? 0) >= $discussedAt ? $item->last_reply : null,
                    'status' => $change ? ['from' => $change['removed'][0]['name'] ?? null, 'to' => $change['added'][0]['name'] ?? null, 'at' => $change['timestamp']] : null];
            }
            $item->discussion = $item->ticket_id ? $eligibleTickets->get($item->ticket_id)->fill(['comments' => $item->last_reply ? [$item->last_reply] : [], 'standup_signal' => $item->current_signal])->standupHint() : null;
            unset($item->current_comments);
            if ($item->ticket_id && $item->identifier) {
                $item->title = $item->identifier.' · '.$item->current_summary;
            }
            if ($item->ticket_id && ! $item->discussed_at && ! (json_decode($item->source ?: '{}', true)['explicit'] ?? false)) {
                $assignee = json_decode($item->current_assignee ?: '{}', true);
                $item->owner = trim($assignee['fullName'] ?? '') ?: (trim($assignee['login'] ?? '') ?: 'Owner needed');
            }
            $assignee = json_decode($item->current_assignee ?: '{}', true);
            $item->developer = $item->ticket_id && in_array($item->owner, [$assignee['fullName'] ?? null, $assignee['login'] ?? null], true) ? self::developerName($assignee) !== null : self::developerName($item->owner) !== null;
            $item->audience = $item->developer || ($item->unassigned && $item->owner === 'Owner needed') ? 'developers' : 'agents';
        }
        $items = $items->sortBy('unassigned')->values();
        $stats = DB::table('standup_items as i')->join('standup_meetings as m', 'm.id', '=', 'i.meeting_id')->leftJoin('tickets as t', 't.id', '=', 'i.ticket_id')->whereBetween('m.day', [Carbon::parse($day)->subDays(29)->toDateString(), $day])
            ->when($day >= $today, fn ($q) => $q->where(fn ($part) => $part->where('i.outcome', 'done')->orWhereNull('i.ticket_id')->orWhere('i.source->explicit', true)->orWhereNotNull('i.discussed_at')))
            ->when($day >= $today, fn ($q) => $q->where(fn ($part) => $part->where('i.outcome', 'done')->orWhereNull('i.ticket_id')->orWhereIn('t.id', Ticket::standupOwned()->select('id'))))
            ->when($day >= $today, fn ($q) => $q->whereRaw(self::CURRENT_TOPIC))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('standup_items as discussed')->join('standup_meetings as dm', 'dm.id', '=', 'discussed.meeting_id')->whereColumn('discussed.topic_key', 'i.topic_key')->whereNotNull('discussed.discussed_at')->whereBetween('dm.day', [Carbon::parse($day)->subDays(29)->toDateString(), $day]))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('standup_items as newer')->join('standup_meetings as nm', 'nm.id', '=', 'newer.meeting_id')->whereColumn('newer.topic_key', 'i.topic_key')->whereColumn('nm.day', '>', 'm.day')->where('nm.day', '<=', $day))
            ->groupBy('i.owner')->selectRaw("i.owner, COUNT(*) as topics, SUM(CASE WHEN i.outcome = 'done' AND i.discussed_at IS NOT NULL THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN i.outcome = 'blocked' THEN 1 ELSE 0 END) as blocked, SUM(CASE WHEN t.resolved = 1 THEN 1 ELSE 0 END) as tickets_resolved")->orderBy('i.owner')->get();

        $developerOwners = $items->where('developer', true)->pluck('owner');
        $stats = $stats->filter(fn ($stat) => self::developerName($stat->owner) !== null || $developerOwners->contains($stat->owner))->values();

        return compact('meeting', 'items', 'history', 'stats');
    }

    public function agenda(string $day, ?array $meetingData = null): string
    {
        $data = $meetingData ?? $this->data($day);
        $text = '# '.__('Daily Dev Meeting — Ticket Follow-up Summary')."\n\n";
        foreach ($data['items']->where('developer', true)->groupBy(fn ($item) => mb_strtolower(trim($item->owner))) as $items) {
            $owner = $items->first()->owner;
            $text .= '## '.($owner === 'Owner needed' ? __('Owner needed — assign a developer before the meeting') : '@'.$owner)."\n";
            foreach ($items as $item) {
                $source = json_decode($item->source ?: '{}', true);
                if ($item->ticket_id) {
                    $last = $item->last_reply;
                    $source['last'] = $last ? ['name' => $last['author']['fullName'] ?? $last['author']['login'] ?? __('Unknown author'), 'at' => $last['created']] : null;
                }
                $text .= "\n**".preg_replace('/([\\\\`*{}\[\]()#+.!_>~-])/', '\\\\$1', $item->title)."**  \n";
                if ($source['status'] ?? null) {
                    $text .= __('Status').': '.__($item->current_status ?: $source['status']).' · '.__('Priority').': '.__($item->current_priority ?: ($source['priority'] ?? 'Normal'))."  \n";
                }
                $text .= '**'.__('Discuss').':** '.($item->discussion ? __($item->discussion['attention']) : ($source['reason'] ?? __('Team topic')))."  \n";
                if ($item->discussion) {
                    $text .= '**'.__('Why discuss with devs').':** '.__($item->discussion['why'])."  \n";
                    if ($item->discussion['mismatch']) {
                        $text .= '**'.__('Latest reply').':** '.preg_replace('/\s+/', ' ', Str::limit($item->last_reply['text'] ?? '', 280))."  \n";
                    }
                }
                $text .= '**'.__('Ask').':** '.$item->question."  \n";
                if ($item->unassigned && $item->owner !== 'Owner needed') {
                    $text .= '**'.__('Responsible person').':** '.$item->owner."  \n";
                }
                if ($item->decision) {
                    $text .= '**'.__('Previous decision').':** '.$item->decision.($item->due_at ? ' · '.__('Next check').': '.$item->due_at.($item->overdue ? ' ('.__('overdue').')' : '') : '')."  \n";
                }
                if ($times = $data['history'][$item->topic_key]->discussions ?? 0) {
                    $text .= __('Discussed :count times; still pending.', ['count' => $times])."  \n";
                }
                $text .= '**'.__('Last reply').':** '.(isset($source['last']) ? $source['last']['name'].' · '.Carbon::createFromTimestampMs($source['last']['at'])->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i').' Kigali' : __('No replies yet'))."  \n";
                if ($source['url'] ?? null) {
                    $text .= $source['url']."\n";
                }
            }
            if (str_contains($owner, '.') || $owner === 'Owner needed') {
                $text .= "\n".__('Confirm the Teams display name for :name.', ['name' => $owner])."\n";
            }
        }
        if ($data['meeting'] && $data['meeting']->agenda !== $text) {
            DB::table('standup_meetings')->where('day', $day)->update(['agenda' => $text, 'updated_at' => now()]);
            $data['meeting']->agenda = $text;
        }

        return $text;
    }

    public function context(string $day, array $ids): array
    {
        validator(['ids' => $ids], ['ids' => 'required|array|min:1|max:10', 'ids.*' => 'integer|distinct'])->validate();
        $data = $this->data($day);
        $items = $data['items']->where('developer', true)->whereIn('id', $ids);
        abort_unless($items->count() === count($ids), 422);
        $tickets = Ticket::whereIn('id', $items->pluck('ticket_id')->filter())->get(['id', 'identifier', 'version', 'status', 'priority', 'summary', 'description', 'comments', 'assignee', 'reporter'])->keyBy('id');
        $topics = [];
        foreach ($items as $item) {
            $ticket = $tickets->get($item->ticket_id);
            $topics[] = ['key' => $item->topic_key, 'item_id' => $item->id, 'version' => $ticket?->version, 'updated_at' => $item->updated_at, 'title' => $item->title, 'owner' => $item->owner, 'question' => $item->question, 'decision' => $item->decision, 'outcome' => $item->outcome, 'due_at' => $item->due_at, 'discussions' => $data['history'][$item->topic_key]->discussions ?? 0, 'ticket' => $ticket?->attributesToArray()];
        }

        return ['day' => $day, 'topics' => $topics];
    }

    public function apply(array $context, array $result): void
    {
        DB::transaction(function () use ($context, $result) {
            $data = $this->data($context['day']);
            abort_unless($data['meeting'], 409, __('This meeting or ticket changed. Generate a fresh stand-up review before applying suggestions.'));
            $topics = collect($context['topics'])->keyBy('key');
            foreach ($topics as $topic) {
                $item = $data['items']->firstWhere('id', $topic['item_id']);
                $sameContent = $item && $item->developer && ! collect(['title', 'owner', 'question', 'decision', 'outcome', 'due_at'])->contains(fn ($field) => (string) $item->$field !== (string) $topic[$field]);
                abort_unless($sameContent && $item->updated_at === $topic['updated_at'] && $item->current_version === $topic['version'] && ($data['history'][$item->topic_key]->discussions ?? 0) === $topic['discussions'], 409, __('This meeting or ticket changed. Generate a fresh stand-up review before applying suggestions.'));
            }
            $changes = [];
            foreach ($result['parts'] as $part) {
                $topic = $topics[$part['title']];
                $item = $data['items']->firstWhere('id', $topic['item_id']);
                $changes[] = ['id' => $item->id, 'meeting_id' => $item->meeting_id, 'topic_key' => $item->topic_key, 'title' => $item->title, 'owner' => $item->owner, 'question' => $part['content'], 'outcome' => $item->outcome, 'updated_at' => now()];
            }
            if ($changes) {
                DB::table('standup_items')->upsert($changes, ['id'], ['question', 'updated_at']);
            }
            $this->agenda($context['day']);
        });
    }

    public function ensureSharingReminder(): void
    {
        $settings = Workspace::preference('standup_sharing', []);
        $day = now()->timezone('Africa/Kigali');
        if (! ($settings['enabled'] ?? false) || ! $day->isWeekday()) {
            return;
        }
        PersonalReminder::firstOrCreate(['origin_key' => 'standup-share:'.$day->toDateString()], [
            'title' => __('Share the dev meeting agenda'), 'notes' => __('Copy the saved agenda to the dev group before the meeting so everyone can prepare.'),
            'due_at' => $day->copy()->setTimeFromTimeString($settings['time'])->utc(), 'source_url' => route('dashboard', ['queue' => 'standup', 'standupDay' => $day->toDateString()]), 'status' => 'open',
        ]);
    }

    public function remind(string $key, string $title, string $message, Carbon $date, ?string $url = null): PersonalReminder
    {
        return PersonalReminder::updateOrCreate(['origin_key' => $key], ['title' => mb_substr($title, 0, 255), 'notes' => $message, 'due_at' => $date->utc(), 'source_url' => $url, 'status' => 'open']);
    }
}
