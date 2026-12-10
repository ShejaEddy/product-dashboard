@php
    $ticketId = $topic ? $topic->ticket_id : $candidate->id;
    $identifier = $topic ? $topic->identifier : $candidate->identifier;
    $title = $topic ? ($topic->current_summary ?? $topic->title) : $candidate->summary;
    $status = $topic ? $topic->current_status : $candidate->status;
    $priority = $topic ? $topic->current_priority : $candidate->priority;
    $reporter = $topic ? json_decode($topic->current_reporter ?? 'null', true) : $candidate->reporter;
    $assignee = $topic ? json_decode($topic->current_assignee ?? 'null', true) : $candidate->assignee;
    $assigneeName = trim($assignee['fullName'] ?? '') ?: ($assignee['login'] ?? __('Unassigned'));
    $hint = $topic ? $topic->discussion : $candidate->standupHint();
    $reply = $hint['last'] ?? null;
    $body = trim($reply['text'] ?? '');
    $automatic = Str::startsWith(Str::lower($body), '[automatic message]');
    $review = $automatic && ($hint['signal'] ?? '') === 'changes';
    $reference = $review && preg_match('~\[([^\]/\s]+/)?([^\]/\s]+ #\d+)\s~u', $body, $matches) ? $matches[2] : null;
    if ($automatic) {
        $body = trim(Str::after($body, ']'));
        if ($review && preg_match('/Requested changes:\s*\n>\s*(.+)/is', $body, $quoted)) {
            $body = preg_replace('/^>[ \t]?/m', '', $quoted[1]);
            if ($hint['review_point'] && preg_match('/^\s*\*\*(?:\d+[.)]\s*)?[^*\r\n]+\*\*/m', $body, $heading, PREG_OFFSET_CAPTURE)) {
                $detail = trim(substr($body, $heading[0][1] + strlen($heading[0][0])));
                $body = $detail !== '' ? $detail : $hint['review_point'];
            }
        }
    }
    $preview = '';
    if ($reply) {
        $body = preg_replace('/<(head|script|style)\b[^>]*>.*?<\/\1>/is', '', $body);
        $plain = Str::markdown(strip_tags(preg_replace('/<(?:br\s*\/?|\/p|\/div)>/i', "\n", $body)), ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $preview = Str::squish(html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    $updated = $topic ? $topic->current_updated_at : $candidate->source_updated_at;
    $synced = $topic ? $topic->current_synced_at : $candidate->synced_at;
    $sourceUrl = $topic ? (json_decode($topic->source ?? '{}', true)['url'] ?? null) : $candidate->sourceUrl();
    $today = $standupDay === now()->timezone('Africa/Kigali')->toDateString();
@endphp
<article class="discussion-card {{ $topic ? 'meeting-topic' : 'standup-ticket' }}" wire:key="{{ $topic ? 'meeting-topic-'.$topic->id : 'standup-ticket-'.$ticketId }}">
    <header class="discussion-identity">
        <div class="discussion-eyebrow">
            @if($ticketId)
                <x-copy-text :value="$identifier" label="Ticket ID" class="ticket-identifier"/>
                <span class="badge status-{{ Str::slug($status ?? '') }}"><span class="sr-only">{{ __('Ticket status') }} · </span>{{ __($status ?: 'Unknown status') }}</span>
            @else
                <span class="badge">{{ __('Team topic') }}</span>
            @endif
            @if($updated)<time class="discussion-updated" datetime="{{ Illuminate\Support\Carbon::parse($updated)->toIso8601String() }}" title="{{ Illuminate\Support\Carbon::parse($updated)->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i') }} Kigali">{{ __('Updated') }} {{ Illuminate\Support\Carbon::parse($updated)->diffForHumans() }}</time>@endif
        </div>
        <h4>@if($ticketId)<x-ticket-link :ticket-id="$ticketId" :identifier="$identifier">{{ $title }} <x-desk-icon name="arrow"/></x-ticket-link>@else{{ $title }}@endif</h4>
        @if($ticketId)
            <dl class="discussion-facts">
                <div><dt>{{ __('Reporter') }}</dt><dd>{{ app('product-desk.reporter-names')[$reporter['id'] ?? ''] ?? $reporter['fullName'] ?? $reporter['login'] ?? __('Unknown author') }}</dd></div>
                <div><dt>{{ __('Priority') }}</dt><dd class="priority priority-{{ Str::slug($priority ?? '') }}"><i></i>{{ __($priority ?: 'Unknown priority') }}</dd></div>
                @if($assigneeName !== $groupName)<div><dt>{{ __('Assignee') }}</dt><dd>{{ $assigneeName }}</dd></div>@endif
            </dl>
        @endif
    </header>
    @if($topic)
        <div class="standup-meeting-meta">
            <span class="badge {{ $topic->outcome === 'blocked' || $topic->overdue ? 'notification-due' : '' }}"><span class="sr-only">{{ __('Meeting outcome') }} · </span>{{ __($topic->outcome === 'blocked' ? 'Blocked' : ($topic->overdue ? 'Next check overdue' : ($topic->discussed_at ? 'Follow-up' : 'To discuss'))) }}</span>
            @if($discussions = $meetingData['history'][$topic->topic_key]->discussions ?? 0)<span>{{ __('Discussions: :count', ['count' => $discussions]) }}</span>@endif
            @if($topic->due_at)<span>{{ __('Next check') }} · {{ $topic->due_at }}</span>@endif
        </div>
    @endif
    <div class="standup-question">
        <span class="discussion-label"><x-desk-icon name="chat"/>{{ __('Standup question') }}</span>
        @if($topic)<x-markdown :content="$topic->question"/>@else<p>{{ __($hint['question']) }}</p>@endif
    </div>
    @if($topic && $topic->decision)
        <div class="meeting-decision"><strong>{{ __($topic->discussed_at ? 'Recorded decision' : 'Previous decision') }}</strong><x-markdown :content="$topic->decision"/></div>
    @endif
    @if($topic && $topic->since_discussion)
        <p class="meeting-change">{{ __('Since the discussion on :date', ['date' => Illuminate\Support\Carbon::parse($topic->since_discussion['day'])->translatedFormat('d M')]) }}:
            @if($newReply = $topic->since_discussion['reply']){{ __('new reply by :name on :time', ['name' => $newReply['author']['fullName'] ?? $newReply['author']['login'] ?? __('Unknown author'), 'time' => Illuminate\Support\Carbon::createFromTimestampMs($newReply['created'])->timezone('Africa/Kigali')->translatedFormat('d M, H:i')]) }}@endif
            @if($newReply && $topic->since_discussion['status']) · @endif
            @if($change = $topic->since_discussion['status']){{ __('status :from → :to', ['from' => __($change['from'] ?? 'Unknown'), 'to' => __($change['to'] ?? 'Unknown')]) }}@endif
            @if(!$newReply && !$change){{ __('no new reply or status change. Ask whether the agreed step happened.') }}@endif
        </p>
    @endif
    @if($hint)
        <div class="discussion-evidence">
            @if($hint['mismatch'])<span class="badge notification-due">{{ __('Possible status mismatch') }}</span>@endif
            @if($hint['overdue_verification'])<span class="badge notification-due">{{ __('Longer than expected') }}</span>@endif
            @if($hint['finding'])<button type="button" class="text-button" data-workspace-url="{{ $this->workspaceUrl('investigation', $hint['finding']->id) }}">{{ __('Latest saved finding') }} · {{ __($hint['finding']->verdict) }}</button>@endif
            @if($reply)
                <div class="discussion-label"><x-desk-icon :name="$review ? 'review' : 'chat'"/>{{ __($review ? 'PR review' : ($automatic ? 'Automated update' : 'Last reply')) }} @if($review)<span class="discussion-review-state">{{ __('Changes requested') }}</span>@endif</div>
                @if($preview !== '')<p class="discussion-excerpt">{{ Str::limit($preview, 280) }}</p>@endif
                <p class="discussion-byline">@if($reference){{ $reference }} · @endif @if($automatic){{ __('Automated update via') }} @endif{{ $reply['author']['fullName'] ?? $reply['author']['login'] ?? __('Unknown author') }} · {{ Illuminate\Support\Carbon::createFromTimestampMs($reply['created'])->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i') }}</p>
            @else<p class="discussion-byline">{{ __('No replies yet') }}</p>@endif
            <details class="standup-rationale" wire:ignore.self>
                <summary>{{ __($standupGroup === 'agents' ? 'Why follow up' : 'Why discuss with devs') }}</summary>
                <p>{{ __($hint['attention']) }} {{ __($hint['why']) }}</p>
            </details>
        </div>
    @endif
    <footer class="standup-row-actions">
        @if($topic)
            <button type="button" class="button primary" wire:click="openStandupDecision({{ $topic->id }})" wire:loading.attr="disabled"><x-desk-icon name="review"/>{{ __('Record a decision') }}</button>
        @else
            <button type="button" class="button primary" wire:click="prepareStandup({{ $ticketId }})" wire:loading.attr="disabled"><x-desk-icon name="plus"/>{{ __($standupGroup === 'agents' ? 'Add follow-up' : 'Add to meeting') }}</button>
        @endif
        @if($ticketId)
            <button type="button" class="text-button discussion-conversation" data-workspace-url="{{ $this->workspaceUrl('ticket', $identifier, 'conversation') }}"><x-desk-icon name="chat"/>{{ __('Read conversation') }}</button>
            @if($today)<button type="button" class="button secondary discussion-hide" wire:click="deferStandup({{ $ticketId }})" wire:loading.attr="disabled"><x-desk-icon name="clock"/>{{ __('Hide for today') }}</button>@endif
            <details class="standup-more-actions" wire:ignore.self>
                <summary class="button secondary" aria-label="{{ __('More actions') }}" title="{{ __('More actions') }}"><x-desk-icon name="more"/></summary>
                <div class="discussion-menu">
                    @if($today)<button type="button" class="text-button" wire:click="deferStandup({{ $ticketId }}, true)">{{ __('Remind me tomorrow') }}</button>@endif
                    @if($hint['finding'] ?? null)<button type="button" class="text-button" data-workspace-url="{{ $this->workspaceUrl('investigation', $hint['finding']->id) }}">{{ __('Review saved finding') }}</button>
                    @else<button type="button" class="text-button" data-workspace-url="{{ $this->workspaceUrl('ticket', $identifier, 'qa') }}">{{ __('Investigate') }}</button>@endif
                    @if($sourceUrl)<a class="text-button" href="{{ $sourceUrl }}" target="_blank" rel="noopener noreferrer">{{ __('Open in YouTrack ↗') }}</a>@endif
                </div>
            </details>
        @endif
        @if($topic && $topic->reminder && $topic->reminder->status !== 'completed')
            <button type="button" class="text-button" data-workspace-url="{{ $this->workspaceUrl('personal', $topic->reminder->id) }}">{{ __('My reminder · :date', ['date' => $topic->reminder->due_at->timezone('Africa/Kigali')->translatedFormat('d M')]) }}</button>
        @endif
    </footer>
    @if($synced)<p class="discussion-sync"><x-desk-icon name="clock"/>{{ __('Synced') }} <time datetime="{{ Illuminate\Support\Carbon::parse($synced)->toIso8601String() }}">{{ Illuminate\Support\Carbon::parse($synced)->diffForHumans() }}</time></p>@endif
</article>
