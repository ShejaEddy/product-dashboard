<section class="meeting-board" aria-labelledby="meeting-board-title">
    @php($agendaShared = $meetingData['meeting']?->shared_at && $meetingData['meeting']->shared_hash === hash('sha256', $meetingData['meeting']->agenda))
    @php($dueFollowUps = $standupItems->filter(fn($item) => $item->reminder && $item->reminder->status !== 'completed' && $item->reminder->due_at <= now())->count())
    @if($standupGroup === 'developers')
    <nav class="workspace-jumps meeting-steps" aria-label="{{ __('Meeting steps') }}">
        <a href="#meeting-prepare"><span>1. {{ __('Prepare') }}</span> · {{ __($meetingData['meeting'] ? 'Prepared' : 'Not prepared') }}</a>
        <a href="#meeting-share"><span>2. {{ __('Share') }}</span> · {{ __(!$meetingData['meeting']?->shared_at ? 'Not shared yet' : ($agendaShared ? 'Shared manually' : 'Agenda changed since sharing')) }}</a>
        <a href="#meeting-topics"><span>3. {{ __('Discuss') }}</span> · {{ $standupItems->count() === 1 ? __('1 topic') : __(':count topics', ['count' => $standupItems->count()]) }}</a>
        <a href="#meeting-followup"><span>4. {{ __('Follow up') }}</span> · {{ __(':count reminders due', ['count' => $dueFollowUps]) }}</a>
    </nav>
    @endif
    <div class="section-heading meeting-toolbar" id="meeting-prepare">
        <div><h3 id="meeting-board-title">{{ __($standupGroup === 'agents' ? 'Agent follow-ups' : 'Discussion list') }}</h3><p class="helper">{{ __($standupGroup === 'agents' ? 'Side follow-ups stay here. They are saved, but are never included in the developer meeting agenda.' : 'Only open issues and unfinished decisions. Topics stay with their responsible developer.') }}</p></div>
        <label>{{ __('Meeting day · Kigali') }}<input type="date" wire:model.live="standupDay" required/></label>
        <div class="button-row"><button type="button" class="button {{ $meetingData['meeting'] ? 'secondary' : 'primary' }}" wire:click="prepareStandup" wire:loading.attr="disabled">{{ __($standupGroup === 'agents' ? 'Refresh agent follow-ups' : ($meetingData['meeting'] ? 'Refresh discussion list' : 'Prepare meeting')) }}</button><button type="button" class="button secondary" wire:click="openStandupDecision" wire:loading.attr="disabled">{{ __($standupGroup === 'agents' ? 'Add follow-up topic' : 'Add team topic') }}</button></div>
    </div>
    @if($showStandupEditor)
    <form class="meeting-editor" wire:key="standup-editor-{{ $standupItemId ?? 'new' }}" x-data x-init="$nextTick(() => $el.querySelector('input').focus())" wire:submit="saveStandupDecision({{ $standupItemId ? 'true' : 'false' }})">
        <div class="section-heading"><h4>{{ $standupItemId ? __('Record a decision') : __('New team topic') }}</h4><button type="button" class="text-button" wire:click="$set('showStandupEditor',false)" wire:loading.attr="disabled">{{ __('Cancel') }}</button></div>
        <div class="form-grid"><label>{{ __('Meeting topic') }}<input wire:model="standupTitle" maxlength="255" @readonly($standupItemId && $meetingData['items']->firstWhere('id',$standupItemId)?->ticket_id) required/></label><x-select :label="__('Responsible person')" wire:model="standupOwner" :creatable="$standupGroup === 'agents'" data-placeholder="{{ __($standupGroup === 'agents' ? 'Choose an agent or enter a name…' : 'Choose a developer…') }}" required>@foreach($standupOwners as $owner)<option value="{{ $owner }}">{{ $owner }}</option>@endforeach</x-select></div>
        <x-markdown-editor :label="__($standupGroup === 'agents' ? 'Follow-up question' : 'Question for the devs')" wire:model="standupQuestion" rows="3" required/>
        @if($standupItemId)
            <x-markdown-editor :label="__('Decision & next step')" wire:model="standupDecision" rows="3" required/>
            <x-select :label="__('Meeting outcome')" wire:model.live="standupOutcome"><option value="pending">{{ __('Still pending') }}</option><option value="blocked">{{ __('Blocked') }}</option><option value="done">{{ __('Done in meeting') }}</option></x-select>
        @endif
        @if($standupOutcome !== 'done')<label class="meeting-check-date">{{ __('Next check · Kigali') }}<input type="date" wire:model="standupDueAt" required/></label>@endif
        <p class="helper">{{ __('Pending work has a personal reminder at 09:00 Kigali. Done removes it from the agenda and completes the reminder; it does not close the YouTrack ticket.') }}</p>
        <div class="button-row"><button type="submit" class="button primary">{{ __($standupItemId ? 'Record discussion' : 'Add topic & reminder') }}</button><button type="button" class="text-button" wire:click="$set('showStandupEditor',false)" wire:loading.attr="disabled">{{ __('Cancel') }}</button></div>
    </form>
    @endif
    @include('desk.search-filters')
    @if($standupShortcuts)
        <div class="meeting-shortcuts" role="group" aria-label="{{ __('Suggested focus') }}"><span class="helper">{{ __('Suggested focus') }}:</span>@foreach($standupShortcuts as $key => $shortcut)<button type="button" class="filter-chip {{ $shortcut['active'] ? 'selected' : '' }}" aria-pressed="{{ $shortcut['active'] ? 'true' : 'false' }}" title="{{ __($shortcut['reason']) }}" wire:click="useStandupShortcut('{{ $key }}')"><strong>{{ __($shortcut['label']) }}</strong><span>{{ $shortcut['count'] }}</span><span class="sr-only">{{ __($shortcut['reason']) }}</span></button>@endforeach</div>
        @if($active = collect($standupShortcuts)->firstWhere('active', true))<p class="helper">{{ __($active['reason']) }} {{ __('Select it again to show everything.') }}</p>@endif
    @endif
    @if($meetingData['meeting'])
        @if($standupGroup === 'developers' && $meetingData['items']->contains('developer', true))
        <details class="meeting-agenda-tools" id="meeting-share" wire:ignore.self><summary>{{ __('Agenda preview & sharing') }} <span class="badge {{ !$agendaShared ? 'notification-due' : '' }}">{{ __(!$meetingData['meeting']->shared_at ? 'Not shared yet' : ($agendaShared ? 'Shared manually' : 'Agenda changed since sharing')) }}</span></summary>
            <p class="helper">{{ __('The agenda updates with topics, decisions and the latest ticket data. Copy it for the dev group before the meeting. Nothing is sent automatically.') }}</p>
            <div class="standup-agenda" @desk-content-copied.stop="$wire.recordStandupCopy($event.detail.content)"><x-markdown-editor :label="__('Stand-up agenda')" :help="__('Copy for Teams keeps headings, links and line breaks. Copy plain text is the fallback. Copying never sends a message.')" wire:model="standupAgenda" readonly copyable copy-format="teams" rows="8"/></div>
            <p class="helper">{{ __('After pasting, select each person with the Teams @mention picker to notify them. Displayed @names are text, not active mentions. Missing owners or display names are flagged in the agenda.') }}</p>
            <button type="button" class="button secondary" wire:click="markStandupShared" wire:confirm="{{ __('Confirm you shared this exact agenda with the dev group? This only records your confirmation; it sends nothing.') }}" @disabled($meetingData['items']->isEmpty()) wire:loading.attr="disabled">{{ __('I shared this agenda') }}</button>
        </details>
        @endif
        <div class="meeting-topics" id="meeting-topics" data-day="{{ $meetingData['meeting']->day }}">
        @if($standupHiddenTopics)<p class="helper" role="status">{{ trans_choice(':count saved topic is hidden by the current search or filters.|:count saved topics are hidden by the current search or filters.', $standupHiddenTopics, ['count' => $standupHiddenTopics]) }} <button type="button" class="text-button" wire:click="clearStandupFocus">{{ __('Show all saved topics') }}</button></p>@endif
        @forelse($standupItems->groupBy(fn($item) => $item->unassigned && !$item->developer ? 'owner needed' : mb_strtolower(trim($item->owner))) as $group)
            @php($owner = $group->first()->unassigned && !$group->first()->developer ? 'Owner needed' : $group->first()->owner)
            <details class="meeting-developer standup-person" wire:key="meeting-developer-{{ md5($owner) }}" wire:ignore.self open>
                <summary class="standup-person-heading"><span class="standup-person-avatar" aria-hidden="true">{{ mb_substr($owner, 0, 1) }}</span><h4>{{ __($owner) }}</h4><span class="badge">{{ $group->count() === 1 ? __('1 topic') : __(':count topics', ['count' => $group->count()]) }}</span>@if($blocked = $group->where('outcome','blocked')->count())<span class="badge notification-due">{{ __(':count blocked', ['count' => $blocked]) }}</span>@endif<x-desk-icon name="chevron-down"/></summary><div class="standup-person-tickets"><div class="meeting-developer-heading"><button type="button" class="text-button" wire:click="openStandupDecision(null, @js($owner))">{{ __($standupGroup === 'agents' ? 'Add follow-up for this agent' : 'Add topic for this developer') }}</button></div>
                @foreach($group as $item)
                    @include('desk.standup-card', ['candidate' => null, 'topic' => $item, 'groupName' => $owner])
                @endforeach
            </div></details>
        @empty<div class="meeting-empty"><h4>{{ __($standupHiddenTopics ? 'No saved topics match these filters' : 'Nothing to discuss yet') }}</h4><p class="helper">{{ __($standupHiddenTopics ? 'Clear the search, filters or shortcut to see every saved topic.' : 'Add a team topic or refresh the discussion list. Completed work stays in history, not in the agenda.') }}</p></div>@endforelse
        </div>
        @if($standupGroup === 'developers')
        <details class="meeting-tools" id="meeting-followup" wire:ignore.self><summary>{{ __('Follow-up tools') }}</summary>
            <div class="meeting-preparation"><div><h4>{{ __('Remind me to share') }}</h4><p class="helper">{{ __('Set a personal reminder to share the agenda. This never sends a message to the dev group.') }}</p></div><div class="meeting-share-controls"><label>{{ __('Remind me to share · Kigali') }}<input type="time" wire:model="standupShareAt"/></label><label class="checkbox-label"><input type="checkbox" wire:model="standupShareDaily"/>{{ __('Repeat sharing reminder on weekdays') }}</label><button class="button secondary" type="button" wire:click="remindStandupSharing" wire:loading.attr="disabled">{{ __('Remind me to share') }}</button>@if($standupShareDaily)<button type="button" class="text-button" wire:click="pauseStandupSharing" wire:confirm="{{ __('Pause weekday sharing reminders? Existing reminders will remain.') }}" wire:loading.attr="disabled">{{ __('Pause weekday reminders') }}</button>@endif</div></div>
            <p class="helper"><a class="text-button" href="{{ route('desk',['section'=>'reminders','reminderKind'=>'personal','personalCategory'=>'standup-topic:']) }}" wire:navigate>{{ __('Open my meeting reminders') }} →</a> {{ __('Personal reminders are for you only; nothing is emailed or posted.') }}</p>
        @if($meetingData['items']->contains('developer', true))
            <div class="meeting-ai"><div><h4>{{ __('AI meeting review') }}</h4><p class="helper">{{ __('Leave empty to review up to 10 pending topics. Blocked and repeated topics come first. Select topics to narrow the review. Unchanged tasks reuse saved findings.') }}</p></div>
                <x-select :label="__('Topics for AI review')" data-placeholder="{{ __('Search and choose topics…') }}" wire:model.live="standupAnalyzeIds" multiple>@foreach($meetingData['items']->where('developer',true)->where('outcome','!=','done') as $item)<option value="{{ $item->id }}">{{ $item->title }}</option>@endforeach</x-select>
                <button type="button" class="button secondary" wire:click="openAssistant('standup')" @disabled(count($standupAnalyzeIds) > 10 || $meetingData['items']->where('outcome','!=','done')->isEmpty()) wire:loading.attr="disabled">{{ __('Generate with Codex / AI') }}</button>
            </div>
        @endif
        @if($meetingData['stats']->isNotEmpty())
            <details class="compact-details meeting-performance"><summary>{{ __('Developer follow-through · 30 days') }}</summary><p class="helper">{{ __('Unique topics, using their latest recorded outcome. Meeting completion is separate from ticket resolution. This measures follow-through, not developer productivity or hours.') }}</p>
                <div class="table-scroll"><table><thead><tr><th>{{ __('Responsible person') }}</th><th>{{ __('Topics') }}</th><th>{{ __('Done in meeting') }}</th><th>{{ __('Still pending') }}</th><th>{{ __('Blocked') }}</th><th>{{ __('Resolved in YouTrack') }}</th></tr></thead><tbody>@foreach($meetingData['stats'] as $stat)<tr><td>{{ __($stat->owner) }}</td><td>{{ $stat->topics }}</td><td>{{ $stat->completed }}</td><td>{{ $stat->topics - $stat->completed }}</td><td>{{ $stat->blocked }}</td><td>{{ $stat->tickets_resolved }}</td></tr>@endforeach</tbody></table></div>
            </details>
        @endif

        </details>
        @endif
    @else<div class="meeting-empty"><p class="helper">{{ __('Prepare this day to save an agenda and carry forward unfinished decisions. Browsing the stand-up creates no records or unfinished work.') }}</p></div>@endif
</section>
