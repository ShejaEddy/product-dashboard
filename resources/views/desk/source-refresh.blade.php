@if($publishedProposal->state === 'applied' && $publishedProposal->sourceRefreshPending())
<div class="source-refresh-notice" role="alert">
    <span class="badge amber">{{ __('Local refresh pending') }}</span>
    <p class="helper">{{ __('Read the current source without publishing again.') }}</p>
    <button type="button" class="text-button" wire:click="refreshPublishedTicket({{ $publishedProposal->id }})" wire:loading.attr="disabled">{{ __('Refresh local ticket') }}</button>
</div>
@endif
