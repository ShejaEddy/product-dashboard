<div class="investigations-workspace">
@if(in_array($investigationView, ['start','person']))
<section class="panel">
    <div class="panel-heading"><div class="panel-title"><h2>{{ __($investigationView === 'person' ? 'Find dependencies on a person' : 'Start an investigation') }}</h2><p class="helper">{{ __($investigationView === 'person' ? 'Review the filtered tickets together and save one combined dependency list.' : 'Choose tickets, define the question and review the run before starting. Each ticket keeps its own saved findings.') }}</p></div><button class="text-button" wire:click="$set('investigationView','saved')">{{ __('Back to saved investigations') }}</button></div>
    @if($investigationView !== 'person')
    <div class="panel-body investigation-start-presets"><button class="button secondary" wire:click="beginInvestigations('held')">{{ __('On Hold + Examination') }}</button><button class="text-button" wire:click="beginInvestigations('all')">{{ __('Choose from all open tickets') }}</button><x-info :title="__('What will this investigate?')">{{ __('The two statuses are combined with OR. Add other filters, choose up to 20 tickets or select five to begin. You will review the purpose and model before any run. Existing investigations are retained; nothing is published to YouTrack.') }}</x-info></div>
    @endif
    @include('desk.search-filters')
    @if($investigationView === 'person')
    <form class="panel-body" wire:submit="openAssistant('dependencies')">
        <x-select wire:model="dependencyPerson" label="Person, username or email" :data-placeholder="__('Search names, usernames or emails')" :creatable="true" required>
            @if($dependencyPerson !== '' && !$dependencyPeople->contains($dependencyPerson))<option value="{{ $dependencyPerson }}">{{ $dependencyPerson }}</option>@endif
            @foreach($dependencyPeople as $person)<option value="{{ $person }}">{{ $person }}</option>@endforeach
        </x-select>
        @error('dependencyPerson')<p class="field-error">{{ $message }}</p>@enderror
        <p class="helper">{{ __('All :count filtered tickets will be reviewed, including conversations where this person is not assigned. Add other names or usernames in the same field when needed.', ['count'=>$queueTickets->total()]) }}</p>
        <p class="helper">{{ __('Uses synchronized ticket snapshots. Refresh YouTrack first for the latest replies. You will review the question and model before starting.') }}</p>
        <button class="button primary" @disabled(!$queueTickets->total())>{{ __('Prepare person investigation') }}</button>
    </form>
    @else<div class="panel-body">@include('desk.ticket-selection')</div>@endif
</section>

@else
<section class="panel investigation-library"><nav class="queue-tabs" aria-label="{{ __('Investigation library') }}">@foreach(['tickets'=>'Ticket findings','email'=>'Email & documents','people'=>'People & dependencies'] as $source=>$label)<button type="button" wire:click="$set('investigationSource','{{ $source }}')" class="{{ $investigationSource === $source ? 'selected' : '' }}" aria-pressed="{{ $investigationSource === $source ? 'true' : 'false' }}">{{ __($label) }}<span>{{ $investigationCounts[$source] ?? 0 }}</span></button>@endforeach</nav>
<div class="filterbar"><div class="search-input"><x-desk-icon name="search"/><input wire:model.live.debounce.350ms="investigationSearch" aria-label="{{ __('Search investigations') }}" placeholder="{{ __('Search ticket, investigation or findings…') }}"/>@if($investigationSearch)<button type="button" class="icon-button input-clear" x-data @click="$el.parentElement.querySelector('input').focus({preventScroll:true})" wire:click="$set('investigationSearch','')" aria-label="{{ __('Clear investigation search') }}"><x-desk-icon name="close"/></button>@endif</div></div></section>
@if($investigationSource === 'email')
<section class="panel email-investigations"><div class="panel-heading"><h2>{{ __('Email and document investigations') }}</h2><x-info :title="__('How do I resume a saved email case?')">{{ __('Open a case to read the original request, evidence and next step. Preparing a draft is separate from publishing. Your source email stays saved.') }}</x-info></div>
@forelse($emailInvestigations as $case)<article class="investigation-list-row" wire:key="email-case-{{ $case->id }}"><div class="investigation-content"><h3><a class="ticket-open" href="{{ route('workspace.assistance',['reference'=>$case->id]) }}" wire:navigate>{{ $case->input['context']['title'] }}</a></h3><p class="helper">{{ __(App\Livewire\Desk::INTAKE_INVESTIGATIONS[$case->input['context']['investigation_type']] ?? 'Custom question') }} · {{ $case->input['context']['requester'] }}</p><div class="investigation-meta"><span class="badge">{{ __($case->state) }}</span></div></div><a class="button secondary" href="{{ route('workspace.assistance',['reference'=>$case->id]) }}" wire:navigate>{{ __('Open saved case') }}</a></article>@empty<div class="empty-state compact-empty"><h3>{{ __('No saved email cases in this view') }}</h3><p>{{ __('Import an email or documents, choose what to investigate and keep the findings here.') }}</p></div>@endforelse
{{ $emailInvestigations->links() }}</section>
@elseif($investigationSource === 'people')
<section class="panel"><div class="panel-heading"><div class="panel-title"><h2>{{ __('Person dependencies') }}</h2><p class="helper">{{ __('Find what tickets need from a person by reviewing descriptions and conversations together.') }}</p></div><button type="button" class="button secondary" wire:click="beginInvestigations('person')">{{ __('Find tickets depending on someone') }}</button></div>
@forelse($personInvestigations as $review)<article class="investigation-list-row" wire:key="person-investigation-{{ $review->id }}"><div class="investigation-content"><h3><a class="ticket-open" href="{{ route('workspace.assistance',['reference'=>$review->id]) }}" wire:navigate>{{ $review->input['context']['person'] }}</a></h3><div class="investigation-meta"><span class="badge">{{ __($review->state) }}</span><time datetime="{{ $review->created_at->toIso8601String() }}">{{ $review->created_at->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i') }} {{ __('Kigali') }}</time></div></div><a class="button secondary" href="{{ route('workspace.assistance',['reference'=>$review->id]) }}" wire:navigate>{{ __('Open combined list') }}</a></article>@empty<div class="empty-state compact-empty"><h3>{{ __('No saved person investigations in this view') }}</h3><p>{{ __('Choose a person to find the questions and dependencies that need their help.') }}</p></div>@endforelse
{{ $personInvestigations->links() }}</section>
@else
<section class="panel investigations-panel">
    <div class="panel-heading">
        <div class="panel-title">
            <div class="panel-title-row"><h2>{{ __('Saved investigations') }}</h2><x-info :title="__('How do I resume an investigation?')">{{ __('Open a saved investigation to edit its question and working notes in the ticket. Save again to update that same record. New investigation creates a separate record. Completed findings are saved here automatically. The notification bell opens new results. Test details stay private; review your short message and selected screenshots before publishing to the ticket.') }}</x-info></div>
            <p class="helper">{{ __('Results are saved here and in each ticket’s Investigation tab. Open a result to read the findings and send a short message.') }}</p>
        </div>
        <span class="count-badge">{{ $qaReports->total() }}</span>
    </div>
    @if($investigationBatch)<div class="filterbar"><span class="badge">{{ __('Selected investigation batch') }}</span><button class="text-button" wire:click="$set('investigationBatch','')">{{ __('Show all investigations') }}</button></div>@endif
    @forelse($qaReports as $report)
        @php
            $workingNotes = $report->mode === 'notes' && !isset($report->report['callback_hash']);
            $sourceExcerpt = ($report->report['suggested_reply'] ?? '') ?: ($report->report['question'] ?? $report->report['observations'] ?? $report->report['text'] ?? '');
            $excerpt = Str::limit(Str::squish(html_entity_decode(strip_tags(Str::markdown($sourceExcerpt, ['html_input'=>'strip','allow_unsafe_links'=>false,'max_nesting_level'=>30])), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 220);
            $tone = $workingNotes ? 'blue' : match($report->verdict) { 'Local Pass'=>'mint', 'Local Fail'=>'danger', 'Local Blocked'=>'amber', default=>'' };
        @endphp
        <article class="investigation-list-row" wire:key="investigation-{{ $report->id }}">
            <div class="investigation-content">
                <x-copy-text :value="__($ticketNames[$report->ticket_id] ?? 'Ticket unavailable')" label="Ticket ID" class="ticket-identifier"/>
                <h3><button type="button" class="ticket-open" data-workspace-url="{{ $this->workspaceUrl('investigation',$report->id) }}" title="{{ __($report->report['title'] ?? ucfirst($report->mode).' findings') }}">{{ __($report->report['title'] ?? ucfirst($report->mode).' findings') }}</button></h3>
                @if($excerpt)<p class="investigation-excerpt">{{ $excerpt }}</p>@endif
                <div class="investigation-meta">@if($workingNotes && ($run = $investigationRuns->get($report->id)))<span class="badge blue">{{ __($run->state) }}</span>@endif<span class="badge {{ $tone }}">{{ __($workingNotes ? 'Working notes' : $report->verdict) }}</span><time datetime="{{ $report->updated_at->toIso8601String() }}">{{ $report->updated_at->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i') }} {{ __('Kigali') }}</time></div>
            </div>
            <button class="button secondary" data-workspace-url="{{ $this->workspaceUrl('investigation',$report->id) }}">{{ __('Open investigation') }}</button>
        </article>
    @empty<div class="empty-state"><x-desk-icon name="beaker"/><h3>{{ __($investigationSearch ? 'No matching investigations' : 'Keep your investigation with its ticket') }}</h3><p>{{ __('Open a ticket, choose Investigation, and save your question or findings. You can return to them here.') }}</p><a class="button primary" href="{{ route('desk','tickets') }}" wire:navigate>{{ __('Choose a ticket →') }}</a></div>@endforelse
    {{ $qaReports->links() }}
</section>

@endif
@endif
</div>
