@props(['label', 'value' => null, 'help' => null])
@php($fieldId = $attributes->get('id', 'copy-'.Illuminate\Support\Str::slug($label)))
<div class="copy-field" x-data="{ copied: false, error: false, async copy() { this.error = false; this.copied = false; try { await navigator.clipboard.writeText(this.$refs.field.value); this.copied = true; setTimeout(() => this.copied = false, 2500); } catch { this.error = true; this.$nextTick(() => { this.$refs.field?.focus(); this.$refs.field?.select(); }); } } }">
    <div class="field-heading"><label for="{{ $fieldId }}">{{ __($label) }}</label>@isset($actions)<div class="field-actions">{{ $actions }}</div>@endisset <x-info :title="__('About :field', ['field' => __($label)])">{{ __($help ?: 'Copy uses the text currently shown in this field. Editing changes only this local draft until you save. Saving or copying never sends the email.') }}</x-info></div>
    <div class="copy-control ">
        <input id="{{ $fieldId }}" x-ref="field" {{ $attributes->except('id')->merge(['type' => 'text']) }} @if($value !== null) value="{{ $value }}" @endif/>
        <button type="button" class="copy-button" @click="copy()" aria-label="{{ __('Copy :field', ['field' => app()->getLocale() === 'en' ? strtolower(__($label)) : __($label)]) }}" title="{{ __('Copy :field', ['field' => __($label)]) }}"><span x-show="!copied"><x-desk-icon name="copy"/></span><span x-show="copied" x-cloak><x-desk-icon name="check"/></span></button>
    </div>
    <span class="copy-status" role="status" x-show="copied" x-cloak>{{ __('Copied :field', ['field' => __($label)]) }}</span>
    <span class="field-error" role="alert" x-show="error" x-cloak>{{ __('Clipboard unavailable. Text selected; use your keyboard to copy.') }}</span>
</div>
