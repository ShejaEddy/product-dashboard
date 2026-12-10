@props(['rows' => 8, 'label' => null, 'copyable' => false, 'copyFormat' => 'standard', 'help' => null])
@php
    $model = $attributes->wire('model')->value();
    $editorId = $attributes->get('id') ?? 'editor-'.str_replace('.', '-', $model ?? 'text');
    $readonly = (bool) $attributes->get('readonly');
@endphp
<div class="editor-field" wire:key="{{ $editorId }}-{{ $readonly ? 'read' : 'write' }}">
<div class="field-heading"><label for="{{ $editorId }}">{{ __($label ?: 'Text') }}</label>@isset($actions)<div class="field-actions">{{ $actions }}</div>@endisset<x-info :title="__('Editing :field', ['field' => __($label ?: 'Text')])">{{ __($help ?: 'Format text directly with the toolbar. Select words to add or change a link. Paste or drop an image. Your changes stay local until you save; saving never publishes or sends anything. Markdown source is available in the editor menu.') }}</x-info></div>
<div class="rich-editor" data-editor-model="{{ $model }}" wire:ignore x-data="deskRichEditor({
    value: $wire.entangle(@js($model)), model: @js($model), readonly: @js($readonly), label: @js(__($label ?: 'Text')),
    invalidLink: @js(__('Enter a full http://, https:// or mailto: link.')),
    imageError: @js(__('The image could not be added. Use JPG, PNG, GIF or WebP up to 10 MB, then try again.')),
    imageLabel: @js(__('Image')), emailClosing: @js(__('Best regards,')), copyFormat: @js($copyFormat), copyError: @js(__('Clipboard unavailable. Plain text selected below; use your keyboard to copy.')),
    loadError: @js(__('Visual editor could not load. Your original text is available below.'))
})">
    <div class="editor-toolbar">
        @unless($readonly)<div class="editor-formatting" role="group" aria-label="{{ __('Format :field', ['field' => __($label ?: 'Text')]) }}">
            @foreach(['bold'=>['B','Bold'],'italic'=>['I','Italic'],'heading'=>['H₂','Heading'],'bulletList'=>['•','Bullet list'],'orderedList'=>['1.','Numbered list'],'taskList'=>['☑','Checklist'],'blockquote'=>['❝','Quote'],'codeBlock'=>['</>','Code'],'undo'=>['↶','Undo'],'redo'=>['↷','Redo']] as $command => [$symbol,$name])
            <button type="button" @click="command('{{ $command }}')" :disabled="!ready || busy || source" :aria-pressed="active('{{ $command }}')" aria-label="{{ __($name) }}" title="{{ __($name) }}">{{ $symbol }}</button>
            @endforeach
            <button type="button" @click="openLink()" :disabled="!ready || busy || source" :aria-pressed="active('link')" aria-label="{{ __('Insert link') }}" title="{{ __('Insert link · Ctrl/⌘ K') }}">{{ __('Link') }}</button>
        </div>@endunless
        <div class="editor-tools">
            @if($copyable)<button type="button" class="{{ $copyFormat === 'teams' ? 'button secondary' : 'icon-button' }}" @click="copy()" :disabled="!ready" aria-label="{{ __($copyFormat === 'teams' ? 'Copy for Teams' : 'Copy message') }}" :title="copied ? @js(__('Copied')) : @js(__('Copy formatted text and links'))"><span x-show="!copied"><x-desk-icon name="copy"/></span><span x-show="copied" x-cloak><x-desk-icon name="check"/></span>@if($copyFormat === 'teams'){{ __('Copy for Teams') }}@endif</button>@if($copyFormat === 'teams')<button type="button" class="text-button" @click="copy('plain')" :disabled="!ready">{{ __('Copy plain text') }}</button>@endif @endif
            @unless($readonly)<button type="button" class="text-button" @click="$refs.images.click()" :disabled="!ready || busy || source">{{ __('Add image') }}</button><input type="file" accept="image/png,image/jpeg,image/gif,image/webp" multiple x-ref="images" @change="images(Array.from($event.target.files)); $event.target.value = ''" hidden/>@endunless
            <details wire:ignore.self class="editor-menu"><summary aria-label="{{ __('Editor options') }}">⋯</summary><button type="button" class="text-button" @click="toggleSource(); $el.closest('details').open = false" :disabled="!ready" x-text="source ? @js(__('Visual editor')) : @js(__('Markdown source'))">{{ __('Markdown source') }}</button></details>
        </div>
    </div>
    <div class="editor-link" x-show="linkOpen" x-cloak @keydown.escape.stop="linkOpen = false" @keydown.enter.prevent="insertLink()">
        <label>{{ __('Link text') }}<input x-model="linkLabel" aria-label="{{ __('Link text') }}"/></label><label>{{ __('Address') }}<input x-model="linkUrl" x-ref="linkUrl" inputmode="url" placeholder="https://…" aria-label="{{ __('Link address') }}"/></label><div class="button-row"><button type="button" class="button secondary" @click="insertLink()">{{ __('Insert link') }}</button><button type="button" class="text-button" @click="removeLink()">{{ __('Remove link') }}</button><button type="button" class="text-button" @click="linkOpen = false">{{ __('Cancel') }}</button></div>
    </div>
    <div x-ref="visual" x-show="!source" id="{{ $editorId }}" class="editor-visual markdown" style="--editor-rows:{{ (int)$rows }}" @keydown.ctrl.k.prevent="openLink()" @keydown.meta.k.prevent="openLink()"></div>
    <textarea x-ref="source" x-model="value" x-show="source" @input="$dispatch('desk-dirty', { model: @js($model), dirty: true })" rows="{{ $rows }}" aria-label="{{ __('Markdown source for :field', ['field' => __($label ?: 'Text')]) }}" @readonly($readonly) x-cloak></textarea>
    <span class="editor-hint" x-show="busy" role="status" x-cloak>{{ __('Adding image…') }}</span>
    <span class="copy-status" role="status" x-show="copied" x-cloak>{{ __('Copied') }}</span>
    @if($copyable)<span class="editor-hint" x-show="value && value.includes('![')" x-cloak>{{ __('Text and links are copied. Add pictured evidence as attachments when sending manually.') }}</span>@endif
    <span class="field-error" x-show="error" x-text="error" role="alert" x-cloak></span>
    <textarea x-ref="clipboard" x-show="copyFallback" x-model="copyFallback" readonly rows="8" aria-label="{{ __('Plain text to copy') }}" x-cloak></textarea>
</div>
</div>
