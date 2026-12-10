@props(['title' => __('What to expect')])
@php($id = 'info-'.substr(sha1($title),0,12))
<button type="button" class="info-button" popovertarget="{{ $id }}" aria-label="{{ __($title) }}" @click.stop>i</button>
<div id="{{ $id }}" popover class="info-popover" wire:ignore.self><div class="info-heading"><h3>{{ __($title) }}</h3><button type="button" class="icon-button dialog-close" popovertarget="{{ $id }}" popovertargetaction="hide" aria-label="{{ __('Close explanation') }}"><x-desk-icon name="close"/></button></div><div>{{ $slot }}</div><button type="button" class="button secondary" popovertarget="{{ $id }}" popovertargetaction="hide">{{ __('Got it') }}</button></div>
