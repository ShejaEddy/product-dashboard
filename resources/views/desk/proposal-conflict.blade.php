<section class="proposal-conflict" aria-label="{{ __('Source changes') }}">
    <div class="section-heading"><div><h4>{{ __('This preview needs a new review') }}</h4><p class="helper">{{ __('Nothing was posted. Your proposed changes and evidence are kept.') }}</p></div></div>
    @php($sourceChanges=$conflictProposal->conflictChanges())
    @if($sourceChanges)<div class="conflict-changes">@foreach($sourceChanges as $change)<article><h5>{{ __($change['name']) }}</h5><div><section><small>{{ __('When prepared') }}</small><p>{{ Str::limit(strip_tags($change['before']),1200) }}</p></section><section><small>{{ __('Current source') }}</small><p>{{ Str::limit(strip_tags($change['after']),1200) }}</p></section></div></article>@endforeach</div>
    @else<p>{{ __('No ticket-content differences remain. Additional contact details or temporary image links may have changed. Refresh the preview for a new review.') }}</p>@endif
    <p class="helper">{{ __('Refreshing loads the latest source for this draft. It never sends the message or changes YouTrack. Review the preview and confirm publishing separately.') }}</p>
    <button type="button" class="button secondary" wire:click="rebaseProposal({{ ($feedback ?? false) ? $conflictProposal->id : 'null' }})" wire:loading.attr="disabled">{{ __('Refresh preview for review') }}</button>
</section>
