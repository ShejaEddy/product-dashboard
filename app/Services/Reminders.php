<?php

namespace App\Services;

use App\Exceptions\ReminderBlocked;
use App\Models\Integration;
use App\Models\MailMessage;
use App\Models\ReminderRule;
use App\Models\ReminderSchedule;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Throwable;

class Reminders
{
    public static function workingDate(CarbonInterface $date): CarbonImmutable
    {
        $local = CarbonImmutable::instance($date)->timezone('Africa/Kigali');

        return $local->isWeekend() ? $local->nextWeekday()->setTime($local->hour, $local->minute, $local->second) : $local;
    }

    public function previewSchedule(array $ids, int $quietDays, int $intervalDays, string $clock, string $template): array
    {
        validator(compact('ids', 'quietDays', 'intervalDays', 'clock', 'template'), [
            'ids' => 'required|array|min:1|max:20', 'ids.*' => 'integer|distinct|exists:tickets,id',
            'quietDays' => 'required|integer|min:1|max:365', 'intervalDays' => 'required|integer|min:3|max:365',
            'clock' => 'required|in:reply,activity', 'template' => 'required|string|max:10000',
        ])->validate();
        if (! str_contains($template, '{ticket}') || ! str_contains($template, '{url}')) {
            throw ValidationException::withMessages(['template' => __('Keep {ticket} and {url} in the message template.')]);
        }
        $issues = [];
        foreach (Ticket::whereIn('id', $ids)->get(['id', 'identifier']) as $ticket) {
            try {
                $issues[$ticket->id] = app(YouTrack::class)->fresh($ticket->identifier);
            } catch (Throwable) {
                continue;
            }
        }
        app(YouTrack::class)->importSnapshots(array_values($issues));
        $rules = ReminderRule::whereIn('ticket_id', $ids)->whereNotNull('sent_at')->latest('sent_at')->get()->groupBy('ticket_id');
        $delivered = DB::table('deliveries')->join('reminder_rules', 'reminder_rules.id', '=', 'deliveries.reminder_rule_id')->whereIn('reminder_rules.ticket_id', $ids)
            ->whereIn('deliveries.status', ['accepted', 'manual'])->selectRaw('reminder_rules.ticket_id, MAX(delivered_at) AS sent_at')->groupBy('reminder_rules.ticket_id')->pluck('sent_at', 'ticket_id');
        $messages = MailMessage::whereIn('ticket_id', $ids)->get(['ticket_id', 'sender', 'received_at'])->groupBy('ticket_id');
        $pending = ReminderRule::whereIn('ticket_id', $ids)->whereNull('sent_at')->whereIn('status', ['scheduled', 'review'])->pluck('ticket_id')->all();
        $uncertain = DB::table('deliveries')->join('reminder_rules', 'reminder_rules.id', '=', 'deliveries.reminder_rule_id')->whereIn('reminder_rules.ticket_id', $ids)->whereIn('deliveries.status', ['sending', 'uncertain'])->pluck('reminder_rules.ticket_id')->all();
        $rows = [];
        foreach (Ticket::whereIn('id', $ids)->get() as $ticket) {
            try {
                if (! isset($issues[$ticket->id])) {
                    throw new ReminderBlocked('source_unavailable');
                }
                $issue = $issues[$ticket->id];
                $actor = Ticket::STATUS_ACTORS[$ticket->status] ?? null;
                $role = $actor === 'Reporter' ? 'reporter' : 'assignee';
                $person = $ticket->getAttribute($role) ?? [];
                $comments = collect($issue['comments'] ?? [])->reject(fn ($comment) => $comment['deleted'] ?? false)->sortByDesc('created');
                $last = $comments->first();
                $activity = $clock === 'activity' ? $ticket->latestSourceActivityMs($issue) : ($last['created'] ?? $ticket->source_created_at->getTimestampMs());
                $latest = $rules->get($ticket->id, collect())->first();
                $sentAt = max($latest?->sent_at?->toDateTimeString() ?? '', $delivered->get($ticket->id, ''));
                $eligibleAt = Carbon::createFromTimestampMs($activity)->addDays($quietDays);
                if ($sentAt) {
                    $eligibleAt = $eligibleAt->max(Carbon::parse($sentAt, 'UTC')->addDays($intervalDays));
                }
                $eligibleAt = self::workingDate($eligibleAt);
                $reason = now()->timezone('Africa/Kigali')->isWeekend() ? 'schedule_weekend' : null;
                if ($ticket->resolved || ! $actor) {
                    $reason = 'schedule_owner_unknown';
                } elseif (empty($person['id']) || empty($person['fullName']) || ! filter_var($person['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                    $reason = 'recipient_missing';
                } elseif (in_array($ticket->id, $uncertain, true)) {
                    $reason = 'uncertain_send';
                } elseif (in_array($ticket->id, $pending, true)) {
                    $reason = 'schedule_pending';
                } elseif ($last && ($last['author']['id'] ?? '') === $person['id']) {
                    $reason = 'schedule_reply_received';
                } elseif ($latest && $comments->contains(fn ($comment) => ($comment['author']['id'] ?? '') === $person['id'] && $comment['created'] > $latest->sent_at->getTimestampMs())) {
                    $reason = 'schedule_reply_received';
                } elseif ($messages->get($ticket->id, collect())->filter(fn ($message) => $message->received_at->gt($sentAt ?: Carbon::createFromTimestampMs($activity)))->contains(function ($message) use ($person) {
                    try {
                        return strcasecmp(Address::create($message->sender)->getAddress(), $person['email']) === 0;
                    } catch (\InvalidArgumentException) {
                        return false;
                    }
                })) {
                    $reason = 'schedule_reply_received';
                }
                $rows[$ticket->id] = ['ticket_id' => $ticket->id, 'identifier' => $ticket->identifier, 'summary' => $ticket->summary,
                    'version' => $ticket->version, 'status' => $ticket->status, 'role' => $role, 'person_id' => $person['id'] ?? '', 'name' => $person['fullName'] ?? '', 'email' => $person['email'] ?? '',
                    'subject' => Str::limit($ticket->identifier.' '.$ticket->summary, 255, ''), 'message' => strtr($template, ['{name}' => $person['fullName'] ?? '', '{ticket}' => $ticket->identifier, '{title}' => $ticket->summary, '{url}' => $ticket->sourceUrl()]),
                    'last_author' => $last['author']['fullName'] ?? '', 'last_reply' => $last ? Carbon::createFromTimestampMs($last['created'])->toIso8601String() : null,
                    'last_sent' => $sentAt, 'last_purpose' => $latest?->evidence, 'eligible_at' => $eligibleAt->toIso8601String(),
                    'eligible' => ! $reason && $eligibleAt->lte(now()), 'reason' => $reason ? (new ReminderBlocked($reason))->getMessage() : ($eligibleAt->isFuture() ? __('Waiting for the chosen interval.') : __('Eligible after current conversation and reminder-history checks.'))];
            } catch (Throwable) {
                $rows[$ticket->id] = ['ticket_id' => $ticket->id, 'identifier' => $ticket->identifier, 'eligible' => false, 'version' => '', 'reason' => (new ReminderBlocked('source_unavailable'))->getMessage()];
            }
        }

        return $rows;
    }

    public function runSchedule(ReminderSchedule $schedule): bool
    {
        $schedule->refresh();
        if (! $schedule->enabled || $schedule->next_run_at->isFuture()) {
            return true;
        }
        if (now()->timezone('Africa/Kigali')->isWeekend()) {
            $schedule->update(['next_run_at' => self::workingDate(now()->setTimezone('Africa/Kigali')->setTimeFromTimeString($schedule->delivery_time))->utc()]);

            return true;
        }
        $ids = array_keys($schedule->tickets);
        $ticketId = (int) ($ids[$schedule->cursor] ?? 0);
        $outcomes = $schedule->cursor === 0 ? [] : ($schedule->outcomes ?? []);
        if ($ticketId) {
            $row = ['identifier' => '#'.$ticketId, 'reason' => ''];
            $approved = $schedule->tickets[$ticketId];
            $rule = null;
            try {
                $row = $this->previewSchedule([$ticketId], $schedule->quiet_days, $schedule->interval_days, $schedule->clock, $schedule->template)[$ticketId];
                if (($row['version'] ?? '') !== $approved['version'] || ($row['person_id'] ?? '') !== $approved['person_id'] || ($row['name'] ?? '') !== $approved['name'] || ($row['email'] ?? '') !== $approved['email'] || ($row['role'] ?? '') !== $approved['role']) {
                    throw new ReminderBlocked('schedule_context_changed');
                }
                if (! $row['eligible']) {
                    throw new \RuntimeException($row['reason']);
                }
                $closed = ReminderRule::where('reminder_schedule_id', $schedule->id)->where('ticket_id', $ticketId)->whereIn('status', ['stopped', 'completed', 'replied'])->where(fn ($query) => $query->whereNull('reason')->orWhere('reason', '!=', 'schedule_superseded'))->where('id', '>', $approved['after_rule_id'])->exists();
                if ($closed) {
                    throw new ReminderBlocked('schedule_followup_closed');
                }
                $pending = ReminderRule::where('ticket_id', $ticketId)->whereNull('sent_at')->whereIn('status', ['scheduled', 'review'])->exists();
                if ($pending) {
                    throw new ReminderBlocked('schedule_pending');
                }
                $request = 'manual:schedule:'.$schedule->id.':'.hash('sha256', $ticketId.'|'.$approved['approved_at'].'|'.$approved['after_rule_id'].'|'.($row['last_sent'] ?: 'never'));
                $rule = DB::transaction(function () use ($ticketId, $request, $schedule, $row) {
                    if (! ReminderSchedule::whereKey($schedule->id)->where('enabled', true)->exists()) {
                        throw new ReminderBlocked('schedule_paused');
                    }
                    $rule = ReminderRule::firstOrCreate(['ticket_id' => $ticketId, 'request_id' => $request], [
                        'reminder_schedule_id' => $schedule->id, 'recipient_role' => $row['role'], 'recipient_id' => $row['person_id'], 'recipient_name' => $row['name'], 'recipient_email' => $row['email'],
                        'identity_verified' => true, 'subject' => $row['subject'], 'template' => $row['message'], 'evidence' => $schedule->purpose,
                        'requested_at' => now(), 'due_at' => now()->timezone('Africa/Kigali')->addDays($schedule->interval_days)->setTimeFromTimeString($schedule->delivery_time)->utc(),
                        'interval_days' => $schedule->interval_days, 'channels' => ['manual_email'], 'status' => 'scheduled',
                    ]);
                    if ($rule->sent_at || $rule->status !== 'scheduled' || DB::table('deliveries')->where('reminder_rule_id', $rule->id)->exists()) {
                        throw new ReminderBlocked('already_dispatched');
                    }
                    ReminderRule::where('ticket_id', $ticketId)->where('id', '!=', $rule->id)->where('status', 'waiting')->whereNotNull('sent_at')->update(['status' => 'stopped', 'reason' => 'schedule_superseded']);
                    Workspace::record('Saved email reminder', $row['identifier'], 'Not sent; scheduled draft prepared.', ['rule' => $rule->id, 'schedule' => $schedule->id], 'reminder-prepared:'.$rule->id, actor: 'Local scheduler');

                    return $rule;
                });
                if ($schedule->mode === 'send') {
                    if (! app(Gmail::class)->sendingChannel()) {
                        throw new ReminderBlocked('gmail_unavailable');
                    }
                    $this->sendManual($rule, actor: 'Local scheduler');
                    $row['reason'] = __('Provider accepted the scheduled email.');
                } else {
                    $row['reason'] = __('Not sent. Copy and send, or ask AI/Codex to improve this draft.');
                }
            } catch (Throwable $exception) {
                $row['reason'] = $exception instanceof ReminderBlocked || $exception instanceof \RuntimeException && $exception->getMessage() === ($row['reason'] ?? null) ? $exception->getMessage() : (new ReminderBlocked('schedule_check_failed'))->getMessage();
            }
            if ($rule && ! $rule->fresh()->sent_at && ! DB::table('deliveries')->where('reminder_rule_id', $rule->id)->exists() && $schedule->mode === 'send') {
                $rule->update(['status' => 'review', 'reason' => $row['reason']]);
            }
            $outcomes[$ticketId] = ['identifier' => $row['identifier'], 'reason' => $row['reason'], 'rule_id' => $rule?->id, 'sent_at' => $rule?->fresh()->sent_at?->toIso8601String(), 'checked_at' => now()->toIso8601String()];
        }
        $complete = $schedule->cursor + 1 >= count($ids);
        $schedule->update(['outcomes' => $outcomes, 'checked_at' => now(), 'cursor' => $complete ? 0 : $schedule->cursor + 1,
            'next_run_at' => $complete ? now()->timezone('Africa/Kigali')->addDay()->setTimeFromTimeString($schedule->delivery_time)->utc() : $schedule->next_run_at]);

        return $complete;
    }

    public function assertSchedule(ReminderRule $rule, Ticket $ticket, array $issue): void
    {
        if (now()->timezone('Africa/Kigali')->isWeekend()) {
            throw new ReminderBlocked('schedule_weekend');
        }
        $schedule = ReminderSchedule::find($rule->reminder_schedule_id);
        if (! $schedule?->enabled) {
            throw new ReminderBlocked('schedule_paused');
        }
        $approved = $schedule->tickets[$ticket->id] ?? [];
        if (($approved['version'] ?? '') !== YouTrack::version($issue) || ($approved['role'] ?? '') !== $rule->recipient_role || ($approved['person_id'] ?? '') !== $rule->recipient_id || ($approved['name'] ?? '') !== $rule->recipient_name || ($approved['email'] ?? '') !== $rule->recipient_email) {
            throw new ReminderBlocked('schedule_context_changed');
        }
        $comments = collect($issue['comments'] ?? [])->reject(fn ($comment) => $comment['deleted'] ?? false);
        $activity = $schedule->clock === 'activity' ? $ticket->latestSourceActivityMs($issue) : ($comments->max('created') ?: $ticket->source_created_at->getTimestampMs());
        if (Carbon::createFromTimestampMs($activity)->addDays($schedule->quiet_days)->isFuture()) {
            throw new ReminderBlocked('schedule_interval');
        }
        if ($schedule->mode === 'send' && $rule->template !== strtr($schedule->template, ['{name}' => $rule->recipient_name, '{ticket}' => $ticket->identifier, '{title}' => $issue['summary'], '{url}' => $ticket->sourceUrl()])) {
            throw new ReminderBlocked('schedule_wording_changed');
        }
        app(Gmail::class)->checkReminderMailbox($ticket, $rule->recipient_email, Carbon::createFromTimestampMs($activity), $schedule->interval_days);
    }

    public function previewBulk(array $ids, string $role, int $days, string $template): array
    {
        validator(['aiTicketIds' => $ids, 'bulkRecipientRole' => $role, 'bulkDays' => $days, 'bulkMessage' => $template], [
            'aiTicketIds' => 'required|array|min:1|max:20', 'aiTicketIds.*' => 'integer|distinct|exists:tickets,id',
            'bulkRecipientRole' => 'required|in:reporter,assignee', 'bulkDays' => 'required|integer|min:3|max:36500', 'bulkMessage' => 'required|string|max:10000',
        ])->validate();
        if (! str_contains($template, '{ticket}') || ! str_contains($template, '{url}')) {
            throw ValidationException::withMessages(['bulkMessage' => __('Keep {ticket} and {url} in the message template.')]);
        }
        $issues = [];
        foreach (Ticket::whereIn('id', $ids)->get(['id', 'identifier']) as $ticket) {
            try {
                $issues[$ticket->id] = app(YouTrack::class)->fresh($ticket->identifier);
            } catch (Throwable) {
                continue;
            }
        }
        app(YouTrack::class)->importSnapshots(array_values($issues));
        $sent = DB::table('reminder_rules')->whereIn('ticket_id', $ids)->whereNotNull('sent_at')->select('ticket_id', 'sent_at');
        $sent->unionAll(DB::table('deliveries')->join('reminder_rules', 'reminder_rules.id', '=', 'deliveries.reminder_rule_id')
            ->whereIn('reminder_rules.ticket_id', $ids)->whereIn('deliveries.status', ['accepted', 'manual'])->whereNotNull('deliveries.delivered_at')->select('reminder_rules.ticket_id', 'deliveries.delivered_at as sent_at'));
        $lastSent = DB::query()->fromSub($sent, 'recorded_sends')->selectRaw('ticket_id, MAX(sent_at) AS sent_at')->groupBy('ticket_id')->pluck('sent_at', 'ticket_id');
        $uncertain = DB::table('deliveries')->join('reminder_rules', 'reminder_rules.id', '=', 'deliveries.reminder_rule_id')
            ->whereIn('reminder_rules.ticket_id', $ids)->whereIn('deliveries.status', ['sending', 'uncertain'])->distinct()->pluck('reminder_rules.ticket_id')->all();
        $linked = MailMessage::whereIn('ticket_id', $ids)->get(['ticket_id', 'thread_id'])->groupBy('ticket_id');
        $threads = $linked->flatten()->pluck('thread_id')->unique();
        $mailErrors = [];
        foreach ($threads as $thread) {
            try {
                app(Gmail::class)->thread($thread);
            } catch (Throwable) {
                $mailErrors[] = $thread;
            }
        }
        $this->reviewManualReplies(array_keys($issues));
        $rules = ReminderRule::whereIn('ticket_id', $ids)->where('recipient_role', $role)->orderByDesc('id')->get()->groupBy('ticket_id');
        $messages = MailMessage::whereIn('thread_id', $threads)->where('remote_id', 'not like', 'sent:%')->get(['thread_id', 'sender', 'received_at'])->groupBy('thread_id');
        $watermarks = Ticket::whereIn('id', $ids)->select('id')->selectRaw(Ticket::lastReminderActivitySql().' AS watermark')->pluck('watermark', 'id');
        $rows = [];
        foreach (Ticket::whereIn('id', $ids)->get() as $ticket) {
            $existing = $rules->get($ticket->id, collect())->first(fn ($rule) => in_array($rule->status, ['scheduled', 'waiting', 'review'], true));
            $row = ['ticket_id' => $ticket->id, 'identifier' => $ticket->identifier, 'summary' => $ticket->summary, 'role' => $role,
                'name' => '', 'email' => '', 'person_id' => '', 'subject' => Str::limit($ticket->identifier.' '.$ticket->summary, 255, ''), 'message' => '',
                'version' => '', 'rule_id' => $existing?->id, 'last_rule_id' => $rules->get($ticket->id, collect())->first()?->id,
                'due_at' => $existing?->due_at?->toIso8601String() ?? self::workingDate(now()->addDays(3)->timezone('Africa/Kigali')->setTime(9, 0))->toIso8601String(), 'last_sent' => $lastSent->get($ticket->id), 'last_author' => '', 'last_reply' => null, 'eligible' => false, 'reason' => '', 'result' => ''];
            if (! isset($issues[$ticket->id])) {
                $row['reason'] = (new ReminderBlocked('source_unavailable'))->getMessage();
                $rows[$ticket->id] = $row;

                continue;
            }
            $issue = $issues[$ticket->id];
            $person = $role === 'assignee' ? (collect($issue['customFields'] ?? [])->firstWhere('name', 'Assignee')['value'] ?? []) : ($issue['reporter'] ?? []);
            $reporterNames = app('product-desk.reporter-names');
            $sourceName = $ticket->payload['reporter']['fullName'] ?? json_decode($ticket->getRawOriginal('reporter') ?: '{}', true)['fullName'] ?? '';
            if ($role === 'reporter' && isset($reporterNames[$person['id'] ?? '']) && ($person['fullName'] ?? '') === $sourceName) {
                $person['fullName'] = $reporterNames[$person['id']];
            }
            $comments = collect($issue['comments'] ?? [])->reject(fn ($comment) => $comment['deleted'] ?? false)->sortByDesc('created');
            $last = $comments->first();
            $row['person_id'] = $person['id'] ?? '';
            $row['name'] = $person['fullName'] ?? '';
            $row['email'] = $person['email'] ?? '';
            $row['last_author'] = $last['author']['fullName'] ?? $last['author']['login'] ?? '';
            $row['last_reply'] = $last ? Carbon::createFromTimestampMs($last['created'])->toIso8601String() : null;
            $row['version'] = YouTrack::version($issue);
            $row['message'] = strtr($template, ['{name}' => $row['name'], '{ticket}' => $ticket->identifier, '{title}' => $issue['summary'], '{url}' => $ticket->sourceUrl()]);
            $reason = null;
            if (! empty($issue['resolved'])) {
                $reason = 'ticket_resolved';
            } elseif (! $ticket->reminderRoleAllowed($role)) {
                $reason = 'workflow_owner_changed';
            } elseif (! $row['person_id'] || ! $row['name'] || ! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                $reason = 'recipient_missing';
            } elseif (in_array($ticket->id, $uncertain, true)) {
                $reason = 'uncertain_send';
            } elseif ($row['last_sent'] && Carbon::parse($row['last_sent'], 'UTC')->gt(now()->subDays($days))) {
                $reason = 'bulk_recent_send';
            } elseif ($watermarks->get($ticket->id) && $ticket->latestSourceActivityMs($issue) <= $watermarks->get($ticket->id)) {
                $reason = 'no_new_activity';
            } elseif ($comments->contains(fn ($comment) => ($comment['author']['id'] ?? '') === $row['person_id'] && (($last['id'] ?? '') === $comment['id'] || ($row['last_sent'] && $comment['created'] > Carbon::parse($row['last_sent'], 'UTC')->getTimestampMs())))) {
                $reason = 'recipient_replied';
            } elseif ($row['version'] !== $ticket->version) {
                $reason = 'bulk_source_changed';
            } elseif ($existing && ($existing->recipient_id !== $row['person_id'] || strcasecmp($existing->recipient_name ?? '', $row['name']) !== 0 || strcasecmp($existing->recipient_email ?? '', $row['email']) !== 0)) {
                $reason = 'bulk_identity_changed';
            } elseif ($existing && ($existing->status === 'review' || (! $existing->sent_at && $last && $last['created'] > $existing->created_at->getTimestampMs()))) {
                $reason = 'bulk_draft_review';
            } elseif (array_intersect($linked->get($ticket->id, collect())->pluck('thread_id')->all(), $mailErrors)) {
                $reason = 'mail_unavailable';
            }
            $replyTime = null;
            $after = $row['last_sent'] ? Carbon::parse($row['last_sent'], 'UTC') : ($last ? Carbon::createFromTimestampMs($last['created']) : $ticket->source_created_at);
            if (! $reason) {
                foreach ($linked->get($ticket->id, collect())->pluck('thread_id')->unique() as $thread) {
                    foreach ($messages->get($thread, collect()) as $message) {
                        try {
                            $sender = Address::create($message->sender)->getAddress();
                        } catch (\InvalidArgumentException) {
                            $sender = '';
                        }
                        if ($message->received_at->gt($after) && strcasecmp($sender, $row['email']) === 0) {
                            $reason = 'recipient_email_replied';
                            $replyTime = $message->received_at;
                            break 2;
                        }
                    }
                }
            }
            if ($reason) {
                $row['reason'] = (new ReminderBlocked($reason, ['status' => $ticket->status, 'days' => $days, 'time' => ($replyTime ?? $after)->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i')]))->getMessage();
            } else {
                $row['eligible'] = true;
                if ($existing && ! $existing->sent_at) {
                    $row['subject'] = $existing->subject;
                    $row['message'] = $existing->template;
                    $row['reason'] = __('Existing unsent draft: its wording and next-check date are preserved.');
                } else {
                    $row['reason'] = __('Eligible after current conversation and reminder-history checks.');
                }
            }
            $rows[$ticket->id] = $row;
        }

        return $rows;
    }

    public function prepareBulk(array $preview, string $role, int $days, string $template): array
    {
        $rows = $this->previewBulk(array_map('intval', array_keys($preview)), $role, $days, $template);

        return DB::transaction(function () use ($rows, $preview, $role, $days) {
            $inserts = $requests = $superseded = [];
            $existingRules = ReminderRule::whereIn('id', collect($rows)->pluck('rule_id')->filter())->get()->keyBy('id');
            foreach ($rows as $id => &$row) {
                if (! $row['eligible']) {
                    continue;
                }
                if ($row['version'] !== $preview[$id]['version']) {
                    $row['eligible'] = false;
                    $row['reason'] = (new ReminderBlocked('bulk_source_changed'))->getMessage();

                    continue;
                }
                $existing = $existingRules->get($row['rule_id']);
                if ($existing && ! $existing->sent_at) {
                    continue;
                }
                if ($existing) {
                    $superseded[] = $existing->id;
                }
                $request = 'manual:bulk:'.hash('sha256', $id.'|'.$role.'|'.$row['person_id'].'|'.$row['version'].'|'.$row['last_rule_id']);
                $requests[$id] = $request;
                $inserts[] = ['ticket_id' => $id, 'request_id' => $request, 'recipient_role' => $role, 'recipient_id' => $row['person_id'],
                    'recipient_name' => $row['name'], 'recipient_email' => $row['email'], 'identity_verified' => true, 'subject' => $row['subject'], 'template' => $row['message'],
                    'evidence' => 'Owner-reviewed bulk reminder prepared from current source evidence.', 'requested_at' => now(),
                    'due_at' => now()->timezone('Africa/Kigali')->addDays(3)->setTime(9, 0)->utc(), 'interval_days' => $days,
                    'channels' => json_encode(['manual_email']), 'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()];
            }
            unset($row);
            if ($inserts) {
                ReminderRule::whereIn('id', $superseded)->where('status', 'waiting')->update(['status' => 'stopped', 'reason' => 'Superseded by an owner-reviewed follow-up. Delivery history is preserved.']);
                DB::table('reminder_rules')->insertOrIgnore($inserts);
            }
            $created = ReminderRule::whereIn('request_id', array_values($requests))->get()->keyBy('ticket_id');
            $existingIds = collect($rows)->where('eligible', true)->pluck('rule_id')->filter()->all();
            ReminderRule::whereIn('id', $existingIds)->whereNull('sent_at')->where('status', 'scheduled')->update(['identity_verified' => true]);
            $events = [];
            foreach ($rows as $id => &$row) {
                if (! $row['eligible']) {
                    continue;
                }
                $rule = $created->get($id);
                if ($rule) {
                    $row['rule_id'] = $rule->id;
                    $row['subject'] = $rule->subject;
                    $row['message'] = $rule->template;
                    $row['due_at'] = $rule->due_at->toIso8601String();
                    $events[] = ['actor' => auth()->user()?->email ?? 'Local scheduler', 'action' => 'Saved email reminder', 'subject' => $row['identifier'],
                        'result' => 'Not sent; owner follow-up date saved.', 'evidence' => json_encode(['rule' => $rule->id]), 'event_key' => 'reminder-prepared:'.$rule->id, 'created_at' => now()];
                }
                $row['result'] = 'prepared';
                $row['reason'] = __('Saved locally. Not sent.');
            }
            unset($row);
            if ($events) {
                DB::table('action_events')->insertOrIgnore($events);
            }

            return $rows;
        });
    }

    public function reviewManualReplies(?array $ticketIds = null): void
    {
        $source = Integration::find('youtrack');
        if ($ticketIds === null && ($source?->status !== 'connected' || ! $source->synced_at || $source->synced_at->lt(now()->subMinutes(6)))) {
            return;
        }
        ReminderRule::whereJsonContains('channels', 'manual_email')->whereIn('status', ['scheduled', 'waiting'])->when($ticketIds !== null, fn ($query) => $query->whereIn('ticket_id', $ticketIds))->chunkById(50, function ($rules) {
            $tickets = Ticket::whereIn('id', $rules->pluck('ticket_id'))->get()->keyBy('id');
            $linked = MailMessage::whereIn('ticket_id', $rules->pluck('ticket_id'))->get(['ticket_id', 'thread_id'])->groupBy('ticket_id');
            $messages = MailMessage::whereIn('thread_id', $linked->flatten()->pluck('thread_id')->unique())->where('remote_id', 'not like', 'sent:%')->get(['thread_id', 'sender', 'received_at'])->groupBy('thread_id');
            $updates = [];
            foreach ($rules as $rule) {
                $ticket = $tickets->get($rule->ticket_id);
                $reason = null;
                $person = $ticket?->getAttribute($rule->recipient_role ?? 'reporter') ?? [];
                $after = $rule->sent_at && $rule->sent_at->gt($rule->requested_at) ? $rule->sent_at : $rule->requested_at;
                if (! $ticket || $ticket->resolved || ($person['id'] ?? '') !== $rule->recipient_id) {
                    $reason = 'Ticket resolution or recipient changed. Review before any further contact.';
                } elseif (collect($ticket->comments)->contains(fn ($comment) => ! ($comment['deleted'] ?? false) && ($comment['author']['id'] ?? '') === $rule->recipient_id && $comment['created'] > $after->getTimestampMs())) {
                    $reason = ReminderRule::REPLY_REASONS[($rule->recipient_role ?? 'reporter').'_comment'];
                } else {
                    foreach ($linked->get($rule->ticket_id, collect())->pluck('thread_id')->unique() as $thread) {
                        foreach ($messages->get($thread, collect()) as $message) {
                            try {
                                $sender = Address::create($message->sender)->getAddress();
                            } catch (\InvalidArgumentException) {
                                $sender = '';
                            }
                            if ($message->received_at->gt($after) && strcasecmp($sender, $rule->recipient_email ?? '') === 0) {
                                $reason = ReminderRule::REPLY_REASONS[($rule->recipient_role ?? 'reporter').'_email'];
                                break 2;
                            }
                        }
                    }
                }
                if (! $reason && $ticket && ! $ticket->reminderRoleAllowed($rule->recipient_role ?? 'reporter')) {
                    $reason = __('errors.workflow_owner_changed', ['status' => $ticket->status]);
                }
                if ($reason) {
                    $updates[$reason][] = $rule->id;
                }
            }
            foreach ($updates as $reason => $ids) {
                ReminderRule::whereIn('id', $ids)->update(['status' => 'review', 'reason' => $reason]);
            }
        });
    }

    public function assertSendHistory(ReminderRule $rule): void
    {
        $history = DB::table('deliveries')->join('reminder_rules', 'reminder_rules.id', '=', 'deliveries.reminder_rule_id')->where('reminder_rules.ticket_id', $rule->ticket_id);
        if ((clone $history)->whereIn('deliveries.status', ['sending', 'uncertain'])->exists()) {
            throw new ReminderBlocked('uncertain_send');
        }
        $days = $rule->reminder_schedule_id || str_starts_with($rule->request_id, 'manual:bulk:') ? max(3, $rule->interval_days) : 3;
        $recent = (clone $history)->whereIn('deliveries.status', ['accepted', 'manual'])->where('deliveries.delivered_at', '>', now()->subDays($days))->max('deliveries.delivered_at');
        $sent = ReminderRule::where('ticket_id', $rule->ticket_id)->where('sent_at', '>', now()->subDays($days))->max('sent_at');
        $last = max($recent ?? '', $sent ?? '');
        if ($last !== '') {
            $time = Carbon::parse($last, 'UTC')->timezone('Africa/Kigali');
            throw new ReminderBlocked('recent_send', ['days' => $days, 'sent_at' => $time->translatedFormat('d M Y, H:i').' Kigali', 'retry_at' => $time->addDays($days)->translatedFormat('d M Y, H:i').' Kigali']);
        }
    }

    public function checkBeforeSending(ReminderRule $rule): void
    {
        $rule->refresh();
        if (! in_array('manual_email', $rule->channels, true)) {
            throw new ReminderBlocked('not_draft');
        }
        $this->assertSendHistory($rule);
        if ($rule->sent_at || DB::table('deliveries')->where('reminder_rule_id', $rule->id)->exists()) {
            throw new ReminderBlocked('already_dispatched');
        }
        if ($rule->status === 'replied') {
            throw new ReminderBlocked('reply_recorded');
        }
        if (! in_array($rule->status, ['scheduled', 'review'], true)) {
            throw new ReminderBlocked('not_draft');
        }
        if (! $rule->identity_verified) {
            throw new ReminderBlocked('identity_unverified');
        }
        $ticket = Ticket::find($rule->ticket_id);
        if (! $ticket) {
            throw new ReminderBlocked('ticket_missing');
        }
        try {
            $issue = app(YouTrack::class)->fresh($ticket->identifier);
            app(YouTrack::class)->importSnapshots([$issue]);
        } catch (Throwable $exception) {
            throw new ReminderBlocked('source_unavailable');
        }
        $comments = collect($issue['comments'])->reject(fn ($comment) => $comment['deleted'] ?? false)->sortByDesc('created');
        $reason = null;
        $context = [];
        $developer = ($rule->recipient_role ?? 'reporter') === 'assignee';
        $person = $developer ? (collect($issue['customFields'] ?? [])->firstWhere('name', 'Assignee')['value'] ?? []) : ($issue['reporter'] ?? []);
        $reporterNames = app('product-desk.reporter-names');
        $sourceName = $ticket->payload['reporter']['fullName'] ?? json_decode($ticket->getRawOriginal('reporter') ?: '{}', true)['fullName'] ?? '';
        if (! $developer && isset($reporterNames[$person['id'] ?? '']) && ($person['fullName'] ?? '') === $sourceName) {
            $person['fullName'] = $reporterNames[$person['id']];
        }
        $currentTicket = $ticket->fresh();
        if ($rule->reminder_schedule_id) {
            $this->assertSchedule($rule, $currentTicket, $issue);
        }
        if (! empty($issue['resolved'])) {
            $reason = 'ticket_resolved';
        } elseif (! $currentTicket->reminderRoleAllowed($rule->recipient_role ?? 'reporter')) {
            $reason = 'workflow_owner_changed';
            $context = ['status' => $currentTicket->status];
        } elseif (($person['id'] ?? '') !== $rule->recipient_id) {
            $reason = $developer ? 'assignee_changed' : 'reporter_changed';
        } elseif (($developer || str_starts_with($rule->request_id, 'manual:bulk:')) && (empty($person['fullName']) || ! filter_var($person['email'] ?? '', FILTER_VALIDATE_EMAIL))) {
            $reason = 'recipient_missing';
        } elseif (! empty($person['fullName']) && strcasecmp(trim($person['fullName']), trim($rule->recipient_name)) !== 0) {
            $reason = $developer ? 'recipient_name_changed' : 'name_changed';
            $context = ['name' => $person['fullName']];
        } elseif (! empty($person['email']) && strcasecmp($person['email'], $rule->recipient_email) !== 0) {
            $reason = $developer ? 'recipient_address_changed' : 'address_changed';
            $context = ['email' => $person['email']];
        } elseif (! str_starts_with($rule->request_id, 'manual:') && (! ($anchor = $comments->firstWhere('id', $rule->request_id)) || $anchor['text'] !== $rule->evidence)) {
            $reason = 'request_changed';
        } else {
            $reply = $comments->first(fn ($comment) => ($comment['author']['id'] ?? '') === $rule->recipient_id && ($comment['created'] > $rule->requested_at->getTimestampMs() || ($comments->first()['id'] ?? '') === $comment['id']));
            $new = $comments->first(fn ($comment) => max($comment['created'], $comment['updated'] ?? 0) > $rule->created_at->getTimestampMs());
            if ($reply || $new) {
                $comment = $reply ?: $new;
                $reason = $reply ? ($developer ? 'assignee_replied' : 'reporter_replied') : 'conversation_changed';
                $context = ['time' => Carbon::createFromTimestampMs($reply ? $comment['created'] : max($comment['created'], $comment['updated'] ?? 0))->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i').' Kigali', 'comment' => $comment['id']];
            }
        }
        if ($reason) {
            $error = new ReminderBlocked($reason, $context);
            $rule->update(['status' => 'review', 'reason' => $error->getMessage()]);
            throw $error;
        }
        $threads = MailMessage::where('ticket_id', $ticket->id)->distinct()->pluck('thread_id');
        try {
            foreach ($rule->reminder_schedule_id ? [] : $threads as $thread) {
                app(Gmail::class)->thread($thread);
            }
        } catch (Throwable) {
            throw new ReminderBlocked('mail_unavailable');
        }
        foreach (MailMessage::whereIn('thread_id', $threads)->where('remote_id', 'not like', 'sent:%')->where('received_at', '>', $rule->requested_at)->get(['sender', 'received_at']) as $message) {
            try {
                $sender = Address::create($message->sender)->getAddress();
            } catch (\InvalidArgumentException) {
                $sender = '';
            }
            if (strcasecmp($sender, $rule->recipient_email) === 0) {
                $error = new ReminderBlocked($developer ? 'recipient_email_replied' : 'email_replied', ['time' => $message->received_at->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i').' Kigali']);
                $rule->update(['status' => 'review', 'reason' => $error->getMessage()]);
                throw $error;
            }
        }
        $watermark = Ticket::whereKey($ticket->id)->toBase()->value(DB::raw(Ticket::lastReminderActivitySql()));
        if (! $rule->reminder_schedule_id && $watermark && $ticket->latestSourceActivityMs($issue) <= $watermark) {
            throw new ReminderBlocked('no_new_activity');
        }
        if ($rule->status !== 'scheduled') {
            throw new ReminderBlocked('not_draft');
        }
    }

    public function recordManualSent(ReminderRule $rule): void
    {
        DB::transaction(function () use ($rule) {
            $claimed = ReminderRule::whereKey($rule->id)->where('status', 'scheduled')->whereNull('sent_at')->where('identity_verified', true)
                ->whereNotIn('id', DB::table('deliveries')->select('reminder_rule_id'))
                ->update(['status' => 'waiting', 'sent_at' => now(), 'requested_at' => str_starts_with($rule->request_id, 'manual:') ? now() : $rule->requested_at]);
            if (! $claimed) {
                throw new ReminderBlocked('already_dispatched');
            }
            DB::table('deliveries')->insert(['reminder_rule_id' => $rule->id, 'cycle' => 1, 'channel' => 'gmail', 'status' => 'manual', 'detail' => 'Owner recorded sending outside this application. Provider delivery is not verified.', 'delivered_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            Workspace::record('Recorded manual email', $rule->subject, 'Owner-attested; no API send performed.', ['rule' => $rule->id, 'reminder_activity_ms' => max(now()->getTimestampMs(), Ticket::findOrFail($rule->ticket_id)->latestSourceActivityMs())], 'manual-email:'.$rule->id);
        });
    }

    public function sendManual(ReminderRule $rule, ?string $actor = null): string
    {
        $channel = app(Gmail::class)->sendingChannel();
        if (! $channel) {
            throw new ReminderBlocked('gmail_unavailable');
        }
        try {
            Cache::lock('reminder-ticket:'.$rule->ticket_id, 120)->block(1, function () use ($rule, $channel, $actor) {
                $this->checkBeforeSending($rule);
                $messageId = 'bildau-manual-reminder-'.$rule->id.'@product-desk.local';
                $id = DB::transaction(function () use ($rule, $messageId, $channel) {
                    if ($rule->reminder_schedule_id && ! ReminderSchedule::whereKey($rule->reminder_schedule_id)->where('enabled', true)->exists()) {
                        throw new ReminderBlocked('schedule_paused');
                    }
                    $this->assertSendHistory($rule);

                    return DB::table('deliveries')->insertGetId(['reminder_rule_id' => $rule->id, 'cycle' => 1, 'channel' => $channel, 'message_id' => $messageId, 'status' => 'sending', 'created_at' => now(), 'updated_at' => now()]);
                });
                try {
                    $remote = app(Gmail::class)->send($rule->recipient_email, $rule->subject, $rule->template, $messageId, $rule->ticket_id);
                    DB::table('deliveries')->where('id', $id)->update(['status' => 'accepted', 'remote_id' => $remote, 'delivered_at' => now(), 'detail' => $channel === 'smtp' ? 'SMTP accepted this message. Recipient receipt and acceptance are not confirmed.' : 'Gmail accepted this message. Recipient receipt and acceptance are not confirmed.', 'updated_at' => now()]);
                    $rule->update(['sent_at' => now(), 'status' => 'waiting', 'requested_at' => str_starts_with($rule->request_id, 'manual:') ? now() : $rule->requested_at]);
                    Workspace::record('Sent confirmation email', Ticket::findOrFail($rule->ticket_id)->identifier, $channel === 'smtp' ? 'SMTP accepted' : 'Gmail accepted', ['rule' => $rule->id, 'schedule' => $rule->reminder_schedule_id, 'reminder_activity_ms' => max(now()->getTimestampMs(), Ticket::findOrFail($rule->ticket_id)->latestSourceActivityMs())], 'api-email:'.$rule->id, actor: $actor);
                } catch (Throwable $exception) {
                    $rejected = $exception instanceof ReminderBlocked || ($channel === 'smtp' && $exception instanceof TransportExceptionInterface && $exception->getCode() >= 400 && $exception->getCode() < 600) || in_array((int) $exception->getCode(), [400, 401, 403, 404, 405, 422], true);
                    $error = $exception instanceof ReminderBlocked ? $exception : new ReminderBlocked($channel === 'smtp' ? ($rejected ? 'smtp_rejected' : 'smtp_uncertain') : ($rejected ? 'send_rejected' : 'send_uncertain'), ['status' => $exception->getCode()]);
                    DB::table('deliveries')->where('id', $id)->update(['status' => $rejected ? 'failed' : 'uncertain', 'detail' => $error->getMessage(), 'updated_at' => now()]);
                    $rule->update(['status' => 'review', 'reason' => $error->getMessage()]);
                    throw $error;
                }
            });
        } catch (LockTimeoutException) {
            throw new ReminderBlocked('send_busy');
        }

        return $channel;
    }
}
