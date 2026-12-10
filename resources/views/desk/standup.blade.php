<section class="standup-workspace">
    <nav class="queue-tabs" aria-label="{{ __('Stand-up groups') }}">@foreach(['developers' => 'Developers', 'agents' => 'Agents'] as $group => $label)<button type="button" class="{{ $standupGroup === $group ? 'selected' : '' }}" aria-pressed="{{ $standupGroup === $group ? 'true' : 'false' }}" wire:click="$set('standupGroup','{{ $group }}')">{{ __($label) }}<span>{{ $standupCounts[$group] }}</span></button>@endforeach</nav>
    <div class="panel-body">
        <div class="standup-context"><p class="helper">{{ __($standupGroup === 'agents' ? 'Agents are kept separately and are not included in the meeting agenda.' : 'Developers: Fred, Yves, Stan and Vainqueur. Routine reporter testing stays in reporter follow-up.') }} <a class="text-button" href="{{ route('desk',['section'=>'tickets','queue'=>'reporter']) }}" wire:navigate>{{ __('Reporter follow-up') }} →</a></p><x-info :title="__('How is this meeting list selected?')">{{ __('Suggestions need a developer decision. Look for an unanswered blocker, a conflicting handoff, a failed check, or work returned from review. Routine backlog and reporter testing stay in their own queues. Add a ticket when you want to discuss it.') }}</x-info></div>
        @if($hiddenStandup->isNotEmpty())<section class="standup-hidden" aria-label="{{ __('Hidden for today') }}"><div class="section-heading"><h3>{{ __('Hidden for today') }} · {{ $hiddenStandup->count() }}</h3></div>@foreach($hiddenStandup as $hidden)<div class="button-row"><x-copy-text :value="$hidden->identifier" label="Ticket ID"/><x-ticket-link :ticket-id="$hidden->id" :identifier="$hidden->identifier">{{ $hidden->summary }}</x-ticket-link><button type="button" class="text-button" wire:click="restoreStandup({{ $hidden->id }})">{{ __('Return to today') }}</button></div>@endforeach</section>@endif
        @include('desk.standup-meeting')
        <details class="standup-candidates" id="meeting-suggestions" wire:key="standup-selection-{{ $meetingData['meeting'] ? 'saved' : 'new' }}" wire:ignore.self @if(!$meetingData['meeting']) open @endif><summary>{{ __($meetingData['meeting'] ? 'Suggestions not on the agenda yet' : 'Ticket suggestions') }} <span class="badge">{{ $queueTickets->count() }}</span></summary>
        <details class="compact-details standup-selection-settings" wire:ignore.self><summary>{{ __('Stand-up selection settings') }}</summary>
        <div class="standup-extra-tickets"><x-select :label="__('Additional tickets to discuss')" data-placeholder="{{ __('Search and choose tickets…') }}" wire:model="standupExtraTicketIds" multiple>@foreach($standupExtraOptions as $option)<option value="{{ $option->id }}">{{ $option->identifier }} · {{ $option->summary }}</option>@endforeach</x-select><button type="button" class="button secondary" wire:click="prepareStandup" wire:loading.attr="disabled">{{ __('Add selected tickets') }}</button></div>
        <form wire:submit="saveStandupFilters" class="standup-filter-form">
            <div class="standup-selection-row"><x-select :label="__('Optional stand-up tags — match any')" wire:model="standupTagIds" multiple>@foreach($filterOptions['tag']['values'] as $tag)<option value="{{ $tag['id'] }}">{{ $tag['name'] }}</option>@endforeach</x-select><label>{{ __('Days without a reply') }}<input type="number" min="1" max="365" wire:model="standupQuietDays"/></label><button class="button secondary">{{ __('Save stand-up selection') }}</button></div>
            <div class="standup-selection-options"><label class="checkbox-label"><input type="checkbox" wire:model="standupIncludeExamination"/>{{ __('Include triage with a recorded developer next step') }}</label><label class="checkbox-label"><input type="checkbox" wire:model="standupIncludeDevelopment"/>{{ __('Include Confirmed and Being handled') }}</label></div>
        </form></details>
        @php($developerGroups = $queueTickets->groupBy(fn($ticket) => $ticket->assignee['id'] ?? 'unassigned'))
        @if($developerGroups->isNotEmpty())
            <div class="standup-group-guide"><strong>{{ __($standupGroup === 'agents' ? 'By agent' : 'By developer') }}</strong><span class="helper">{{ __('Complete groups, without page breaks. Collapse a developer to focus on the next person.') }}</span><span class="badge">{{ $queueTickets->count() === 1 ? __('1 ticket') : __(':count tickets', ['count' => $queueTickets->count()]) }}</span></div>
        @endif
        @forelse($developerGroups as $developerId => $group)
            @php($developerName = trim($group->first()->assignee['fullName'] ?? '') ?: ($group->first()->assignee['login'] ?? __('Unassigned — agree an owner first')))
            <details class="standup-developer standup-person" wire:key="standup-developer-{{ $developerId }}" wire:ignore.self open>
                <summary class="standup-person-heading"><span class="standup-person-avatar" aria-hidden="true">{{ mb_substr($developerName, 0, 1) }}</span><h3>{{ $developerName }}</h3><span class="badge">{{ $group->count() === 1 ? __('1 ticket') : __(':count tickets', ['count' => $group->count()]) }}</span><x-desk-icon name="chevron-down"/></summary>
                <div class="standup-person-tickets">
                @foreach($group as $ticket)
                    @include('desk.standup-card', ['candidate' => $ticket, 'topic' => null, 'groupName' => $developerName])
                @endforeach
                </div>
            </details>
        @empty<div class="empty-state"><h3>{{ __($standupNarrowed ? 'No suggestions match these filters' : 'No stand-up tickets match this selection') }}</h3><p>{{ __($standupNarrowed ? 'Clear the search, filters or shortcut to see every suggestion.' : 'Check the enabled developer statuses and reply interval. Optional tag filters only narrow this list.') }}</p></div>@endforelse
        </details>
    </div>
</section>
