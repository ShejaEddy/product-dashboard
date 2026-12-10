@props(['value', 'label' => 'Text'])
@if((string)$value !== '')
<span {{ $attributes->class('copyable-text') }} role="button" tabindex="0" x-data="deskCopyText({value:@js((string)$value),success:@js(__('Copied :field',['field'=>__($label)])),failure:@js(__('Clipboard unavailable. Text selected; use your keyboard to copy.'))})" @click.prevent.stop="copy()" @keydown.enter.prevent.stop="copy()" @keydown.space.prevent.stop="copy()" aria-label="{{ __('Copy :field',['field'=>app()->getLocale()==='en' ? strtolower(__($label)) : __($label)]) }}"><span x-ref="text">{{ $slot->isEmpty() ? $value : $slot }}</span></span>

@else<span class="muted">{{ __('Not provided') }}</span>@endif
