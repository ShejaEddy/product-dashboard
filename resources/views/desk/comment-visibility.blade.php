@php
    $commentOutcome = json_decode($commentProposal->result ?? '', true);
    $commentVisibility = $commentOutcome['visibility']['$type'] ?? null;
@endphp
@if(in_array($commentProposal->state, ['applying','applied','uncertain']))
    @if($commentVisibility === 'UnlimitedVisibility')
        <p class="helper">{{ __('Comment visibility confirmed: normal ticket access. The ticket permissions are unchanged.') }}</p>
    @elseif($commentVisibility === 'LimitedVisibility')
        <p class="field-error" role="alert">{{ __('YouTrack restricted this comment. Check the existing comment in YouTrack before relying on reporter visibility. Do not post it again.') }}</p>
    @else
        <p class="helper">{{ __('Comment visibility was not recorded. Check the existing comment in YouTrack; do not repost it to check.') }}</p>
    @endif
@else
    <p class="helper"><strong>{{ __('Normal YouTrack comment') }}</strong> · {{ __('Visible to people who can access this ticket and its comments. Ticket permissions stay unchanged; this does not make the ticket public.') }}</p>
@endif
