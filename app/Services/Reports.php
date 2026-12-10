<?php

namespace App\Services;

use App\Models\DailyEntry;
use App\Models\DailyReview;
use App\Models\Proposal;
use App\Models\ReminderRule;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Reports
{
    public function observeDay(): DailyReview
    {
        $snapshot = [
            'observed_at' => now()->toIso8601String(),
            'review' => Ticket::queue('review')->where('resolved', false)->count(),
            'mine' => Ticket::queue('mine')->where('resolved', false)->count(),
            'followup' => Ticket::queue('followup')->count(),
            'unsent' => ReminderRule::where('status', 'scheduled')->whereNull('sent_at')->count(),
            'due' => ReminderRule::where('status', 'waiting')->due()->count(),
            'drafts' => Proposal::where('state', 'draft')->count(),
        ];
        $snapshot['items'] = Ticket::reminderActivity()->where('resolved', false)->where(fn ($query) => $query->where(fn ($q) => $q->queue('review'))->orWhere(fn ($q) => $q->actor(['Product manager']))->orWhere(fn ($q) => $q->queue('followup')))->orderBy('identifier')->get(['id', 'identifier', 'summary', 'status', 'next_actor'])->toArray();
        $review = DailyReview::firstOrCreate(['day' => now()->timezone('Africa/Kigali')->toDateString()], ['opening' => $snapshot]);
        $review->update(['latest' => $snapshot]);

        return $review;
    }

    public function day(string $day): array
    {
        validator(['day' => $day], ['day' => ['required', 'date_format:Y-m-d']])->validate();
        $start = CarbonImmutable::parse($day, 'Africa/Kigali')->startOfDay()->utc();
        $end = $start->addDay();
        $owner = auth()->user()?->email;
        $events = DB::table('action_events')->where('actor', $owner)->where('created_at', '>=', $start)->where('created_at', '<', $end)->orderBy('created_at')->orderBy('id')->get();
        $scheduled = DB::table('action_events')->where('actor', 'Local scheduler')->whereNotNull('evidence->schedule')->where('created_at', '>=', $start)->where('created_at', '<', $end)->orderBy('id')->get();
        $events = $events->unique(function ($event) {
            $evidence = json_decode($event->evidence ?? '{}', true);

            return $event->event_key ?? match ($event->action) {
                'Reviewed activity' => $event->action.'|'.$event->subject.'|'.($evidence['version'] ?? $event->id),
                'Saved email reminder' => $event->action.'|'.($evidence['rule'] ?? $event->id),
                default => 'event:'.$event->id,
            };
        })->values();
        $entries = DailyEntry::where('occurred_at', '>=', $start)->where('occurred_at', '<', $end)->orderBy('occurred_at')->get();
        $identifiers = $events->flatMap(function ($event) {
            preg_match_all('/\bREQ-[A-Za-z0-9-]+\b/', $event->subject ?? '', $matches);

            return $matches[0];
        })->filter()->merge(Ticket::whereIn('id', $entries->pluck('ticket_id')->filter())->pluck('identifier'))->unique()->values();
        $tickets = Ticket::whereIn('identifier', $identifiers)->get(['id', 'identifier', 'summary'])->keyBy('identifier');
        $timeline = $events->map(function ($event) use ($tickets) {
            preg_match('/\bREQ-[A-Za-z0-9-]+\b/', $event->subject ?? '', $match);

            $summary = json_decode($event->evidence ?? '{}', true)['summary'] ?? '';

            return ['time' => CarbonImmutable::parse($event->created_at), 'title' => __($event->action), 'text' => $event->subject.($summary ? "\n".$summary : ''), 'outcome' => __($event->result), 'ticket_id' => $tickets->get($match[0] ?? '')?->id, 'entry' => null];
        })->concat($entries->map(fn ($entry) => ['time' => $entry->occurred_at, 'title' => $entry->title, 'text' => $entry->notes, 'outcome' => __(['done' => 'Completed', 'blocked' => 'Blocked', 'planned' => 'Planned'][$entry->outcome]), 'ticket_id' => $entry->ticket_id, 'entry' => $entry]))->sortBy('time')->values();
        $counts = $events->countBy('action');
        $review = DailyReview::where('day', $day)->first();
        $activity = DB::table('action_events')->where('actor', $owner)->selectRaw("created_at AS occurred_at, 'action:' || COALESCE(event_key, id) AS identity")->unionAll(DB::table('daily_entries')->selectRaw("occurred_at, 'entry:' || id AS identity"));

        return [
            'date' => $day, 'scheduled_events' => $scheduled, 'events' => $events, 'entries' => $entries, 'tickets' => $identifiers, 'timeline' => $timeline, 'ticket_records' => $tickets->keyBy('id'),
            'carry_over' => DailyEntry::where('occurred_at', '<', $start)->where('outcome', '!=', 'done')->orderByDesc('occurred_at')->paginate(10, ['id', 'title', 'outcome', 'occurred_at'], 'carryPage'),
            'review' => $review, 'counts' => $counts, 'version' => hash('sha256', json_encode([$events, $scheduled, $entries, collect($review?->latest ?? [])->except('observed_at')->all()])),
            'manual_sent' => $counts->get('Recorded manual email', 0),
            'reviews' => $counts->get('Reviewed activity', 0),
            'published' => $events->where('result', 'Remote accepted')->count(),
            'drafts' => $events->whereIn('action', ['Prepared ticket draft', 'Prepared change proposals'])->sum(fn ($event) => json_decode($event->evidence ?? '{}', true)['draft_count'] ?? 1),
            'api_sent' => $events->whereIn('action', ['Sent confirmation email', 'Delivery reconciled'])->whereIn('result', ['Gmail accepted', 'gmail accepted', 'SMTP accepted', 'smtp accepted'])->count(),
            'investigations' => $counts->only(['Saved investigation', 'Imported QA evidence', 'Saved investigation findings'])->sum(),
            'ai_reviewed' => $counts->get('Reviewed AI suggestion', 0),
            'blockers_resolved' => $counts->get('Resolved blocker', 0),
            'week_total' => DB::query()->fromSub($activity, 'activity')->where('occurred_at', '>=', $start->subDays(6))->where('occurred_at', '<', $end)->count(DB::raw('DISTINCT identity')),
            'trend' => DB::query()->fromSub($activity, 'activity')->where('occurred_at', '>=', $start->subDays(29))->where('occurred_at', '<', $end)
                ->selectRaw("date(occurred_at, '+2 hours') AS day, COUNT(DISTINCT identity) AS total")->groupByRaw("date(occurred_at, '+2 hours')")->orderBy('day')->get(),
        ];
    }

    public function dailySummary(array $day): string
    {
        $lines = ['# '.__('Daily summary').' · '.$day['date'], '', '## '.__('Recorded activity')];
        foreach ($day['events'] as $event) {
            $summary = json_decode($event->evidence ?? '{}', true)['summary'] ?? '';
            $lines[] = '- '.__($event->action).' · '.$event->subject.': '.__($event->result).($summary ? ' — '.$summary : '');
        }
        foreach ($day['entries']->where('outcome', 'done') as $entry) {
            $lines[] = '- '.$entry->title.($entry->notes ? ': '.$entry->notes : '');
        }
        if (! $day['events']->count() && ! $day['entries']->where('outcome', 'done')->count()) {
            $lines[] = __('No completed work was recorded for this day.');
        }
        $lines[] = '';
        if ($day['scheduled_events']->isNotEmpty()) {
            $lines[] = '## '.__('Scheduled follow-up activity');
            foreach ($day['scheduled_events'] as $event) {
                $lines[] = '- '.__($event->action).' · '.$event->subject.': '.__($event->result);
            }
            $lines[] = '';
        }
        $lines[] = '## '.__('Blockers and next steps');
        foreach ($day['entries']->where('outcome', '!=', 'done') as $entry) {
            $lines[] = '- '.__($entry->outcome).': '.$entry->title.($entry->notes ? ': '.$entry->notes : '');
        }
        if ($day['review']?->latest) {
            $lines[] = __('Observed workload').': '.collect($day['review']->latest)->except(['observed_at', 'items'])->map(fn ($count, $label) => __(['review' => 'Recorded review queue', 'mine' => 'My next actions', 'followup' => 'Needs follow-up', 'unsent' => 'Emails to send', 'due' => 'Follow-ups due', 'drafts' => 'Drafts'][$label] ?? $label).' '.$count)->implode(', ');
        }
        if ($day['review']?->priorities) {
            $lines[] = $day['review']->priorities;
        }
        $lines[] = '';
        $lines[] = __('Based on recorded activity only. A saved draft is not a published change; manual sending is owner-attested.');

        return implode("\n", $lines);
    }

    public function summarize(int $days): array
    {
        $since = now()->subDays($days);
        $transitions = DB::table('tickets')
            ->crossJoin(DB::raw('json_each(tickets.activities) AS activity'))
            ->whereRaw("json_extract(activity.value, '$.field.name') = ?", ['Status'])
            ->whereRaw("json_extract(activity.value, '$.timestamp') >= ?", [$since->getTimestampMs()])
            ->selectRaw("json_extract(activity.value, '$.added[0].name') as target, json_extract(activity.value, '$.removed[0].name') as previous, COUNT(*) as total")
            ->groupBy('target', 'previous')->get();
        $confirmed = $transitions->where('target', 'Confirmed')->sum('total');
        $completed = $transitions->where('target', 'Done')->sum('total');
        $reopened = $transitions->where('previous', 'Done')->where('target', '!=', 'Done')->sum('total');
        $requestStarted = "CASE WHEN rules.request_id LIKE 'manual:%' THEN rules.sent_at ELSE rules.requested_at END";
        $waitingHours = (float) DB::table('reminder_rules as rules')->join('tickets', 'tickets.id', '=', 'rules.ticket_id')
            ->where(fn ($query) => $query->where('rules.request_id', 'not like', 'manual:%')->orWhereNotNull('rules.sent_at'))
            ->selectRaw("SUM(MAX(0, (julianday(MIN(COALESCE((SELECT datetime(MIN(json_extract(reply.value, '$.created')) / 1000, 'unixepoch') FROM json_each(tickets.comments) AS reply WHERE COALESCE(json_extract(reply.value, '$.deleted'), 0) = 0 AND json_extract(reply.value, '$.author.id') = rules.recipient_id AND json_extract(reply.value, '$.created') > unixepoch({$requestStarted}) * 1000), CASE WHEN rules.status IN ('stopped', 'replied') OR (rules.status = 'review' AND rules.subject IS NOT NULL) THEN rules.updated_at ELSE ? END), ?)) - julianday(MAX({$requestStarted}, ?)))) * 24) AS hours", [now(), now(), $since])->value('hours');
        $developmentHours = 0;
        $covered = 0;
        foreach (Ticket::whereNotNull('activities')->select(['id', 'status', 'activities', 'source_created_at'])->lazyById(100) as $ticket) {
            $history = collect($ticket->activities)->filter(fn ($activity) => ($activity['field']['name'] ?? '') === 'Status')->sortBy('timestamp');
            if ($history->isEmpty()) {
                continue;
            }
            $covered++;
            $events = $history->values();
            foreach ($events as $index => $event) {
                $status = $event['added'][0]['name'] ?? null;
                if (! in_array($status, ['Confirmed', 'Being handled'], true)) {
                    continue;
                }
                $start = Carbon::createFromTimestampMs($event['timestamp'])->max($since);
                $end = isset($events[$index + 1]) ? Carbon::createFromTimestampMs($events[$index + 1]['timestamp']) : now();
                if ($end->gt($start)) {
                    $developmentHours += $start->diffInHours($end);
                }
            }
        }

        return ['confirmed' => $confirmed, 'completed' => $completed, 'reopened' => $reopened, 'reporter_wait_hours' => round($waitingHours, 1), 'development_hours' => round($developmentHours, 1), 'history_covered' => $covered, 'history_missing' => Ticket::whereNull('activities')->count(), 'period_start' => $since->toIso8601String()];
    }
}
