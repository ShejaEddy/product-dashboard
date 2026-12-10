@php
    $refreshWarning = in_array(__($problem), [__('YouTrack accepted changes, but some local tickets could not refresh. Open their recorded outcomes and refresh the local ticket without publishing again.'), __('The action is already applied in YouTrack. Local refresh failed; retry Refresh local ticket. This does not publish again.')], true);
@endphp
@if($problem || session('integration_error') || $errors->any())
<div wire:key="{{ $feedbackContext ?? 'page' }}-feedback-{{ $problem || session('integration_error') ? 'problem' : 'validation' }}" class="banner {{ $refreshWarning ? 'warning' : ($problem || session('integration_error') ? 'error' : 'warning') }} feedback-banner" role="alert" x-show="!requestError" tabindex="-1" x-data x-init="$el.focus({ preventScroll: true })">
    <x-desk-icon name="alert"/>
    <div><strong class="alert-title">{{ __($refreshWarning ? 'Local refresh pending' : ($problem || session('integration_error') ? 'Action not completed' : 'Check these details')) }}</strong>@if($problem || session('integration_error'))<p>{{ __($problem ?: session('integration_error')) }}</p>@endif
    @if($errors->any())<ul>@foreach($errors->all() as $error)<li>{{ __($error) }}</li>@endforeach</ul>@endif</div>
    <button type="button" class="icon-button" wire:click="dismissFeedback" aria-label="{{ __('Dismiss alert') }}"><x-desk-icon name="close"/></button>
</div>
@elseif($notice)
@php
    $alertMessage = __($notice);
    $feedbackBreak = strpos($alertMessage, '. ');
    $feedbackSplit = $feedbackBreak !== false && $feedbackBreak < 100;
    $feedbackTitle = $feedbackSplit ? substr($alertMessage, 0, $feedbackBreak + 1) : __('Success');
    $feedbackBody = $feedbackSplit ? substr($alertMessage, $feedbackBreak + 2) : $alertMessage;
    $quietFeedback = $notice === __('Workspace reopened. Saved information was reloaded; no action was repeated.');
@endphp
<div wire:key="{{ $feedbackContext ?? 'page' }}-feedback-success-{{ $successTone ?? 'success' }}" class="banner {{ $quietFeedback ? 'neutral' : ($successTone ?? 'success') }} feedback-banner {{ $quietFeedback ? 'compact-feedback' : '' }}" role="status" x-show="!requestError"><x-desk-icon name="check"/><div><strong class="alert-title">{{ $feedbackTitle }}</strong> <p>{{ $feedbackBody }}</p></div><button type="button" class="icon-button" wire:click="dismissFeedback" aria-label="{{ __('Dismiss notification') }}"><x-desk-icon name="close"/></button></div>
@endif

@if($showRequestError ?? true)
<div wire:key="{{ $feedbackContext ?? 'page' }}-feedback-request-error" class="banner error feedback-banner" role="alert" x-show="requestError" x-cloak><x-desk-icon name="alert"/><div><strong class="alert-title">{{ __('Action not completed') }}</strong><p x-text="requestError"></p><a href="{{ route('login') }}" data-auth-navigation class="text-button" x-show="[401,419].includes(requestStatus)">{{ __('Sign in again') }}</a></div><button type="button" class="icon-button" @click="requestError = ''" aria-label="{{ __('Dismiss alert') }}"><x-desk-icon name="close"/></button></div>
@endif
