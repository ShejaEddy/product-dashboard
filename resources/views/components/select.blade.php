@props(['label' => null, 'searchable' => true, 'help' => null, 'multiple' => false, 'creatable' => false])
@php
    $model = $attributes->wire('model')->value();
    $id = $attributes->get('id', 'select-'.Illuminate\Support\Str::slug($model ?: $label ?: $attributes->get('aria-label', 'choice')));
    $name = $label ?: $attributes->get('aria-label', 'Choose an option');
@endphp
<div class="select-field searchable-select" wire:ignore wire:key="{{ $id }}-{{ sha1((string) $slot.'|'.(string) $attributes->get('disabled').'|'.Vite::asset('resources/js/select.js')) }}"
    x-data="{
        ready:false,
        value: $wire.entangle(@js($model)){{ $attributes->wire('model')->hasModifier('live') ? '.live' : '' }},
        async init() {
            const root = this.$el;
            if (!@js($multiple)) this.$refs.select.value = this.value ?? '';
            this.$watch('value', value => {
                if (root.picker) {
                    const selection = @js($multiple) ? (Array.isArray(value) ? value : []) : String(value ?? '');
                    if (JSON.stringify(root.picker.getValue()) !== JSON.stringify(selection)) root.picker.setValue(selection, true);
                }
                else if (!@js($multiple)) this.$refs.select.value = value ?? '';
            });
            try {
                const { default: Select } = await import(@js(Vite::asset('resources/js/select.js')));
                if (!this.$el.isConnected) return;
                this.$refs.select.tomselect?.destroy();
                root.querySelectorAll('.ts-wrapper,.ts-dropdown').forEach(element => element.remove());
                this.$refs.select.classList.remove('tomselected','ts-hidden-accessible');
                this.$refs.select.removeAttribute('tabindex');
                this.$el.picker = new Select(this.$refs.select, {
                    create: @js($creatable), maxItems: @js($multiple ? null : 1), maxOptions: null, allowEmptyOption: true,
                    plugins: { popover_dropdown: {}, ...(@js($multiple) ? { bulk_selection: { all:@js(__('Select matching options')), clear:@js(__('Clear selection')) }, remove_button: { html() { const button = document.createElement('button'); button.type = 'button'; button.className = 'remove'; button.textContent = '×'; return button; } } } : {}) },
                    onItemAdd(value, item) { const button = item.querySelector('.remove'); if (button) { button.setAttribute('aria-label', @js(__('Remove')) + ' ' + this.options[value].text); button.disabled = this.isDisabled || this.isReadOnly; } },
                    onDisable() { this.control.querySelectorAll('.remove').forEach(button => button.disabled = true); },
                    onEnable() { this.control.querySelectorAll('.remove').forEach(button => button.disabled = false); },
                    closeAfterSelect: !@js($multiple), searchField: ['text'], refreshThrottle: 0,
                    score(query) {
                        const score = this.getScoreFunction(query);
                        const literal = query.trim().toLocaleLowerCase();
                        return option => score(option) || (option.text.toLocaleLowerCase().includes(literal) ? 1 : 0);
                    },
                    onDropdownClose() { window.clearTimeout(this.refreshTimeout); this.refreshTimeout = null; this.lastValue = this.inputValue(); },
                    render: { option_create: data => { const result = document.createElement('div'); result.className = 'create'; result.textContent = @js(__('Use name')) + ': ' + data.input; return result; }, no_results: () => { const result = document.createElement('div'); result.className = 'no-results'; result.textContent = @js(__('No matching options')); return result; } }
                });
                this.$el.picker.setValue(@js($multiple) ? (Array.isArray(this.value) ? this.value : []) : String(this.value ?? ''), true);
                this.ready=true;
            } catch { if (this.$el.isConnected) { this.$refs.fallback.hidden = false; this.ready=true; } }
        },
        destroy() { this.$el.picker?.destroy(); }
    }">
    <div class="field-heading {{ $label ? '' : 'sr-only' }}"><label for="{{ $id }}">{{ __($name) }}</label>@if($help)<x-info :title="__('About :field', ['field' => __($name)])">{{ __($help) }}</x-info>@endif</div>
    <select id="{{ $id }}" x-ref="select" @if($multiple) multiple @endif @change="value = @js($multiple) ? Array.from($event.target.selectedOptions).map(option => option.value) : $event.target.value; if (ready && $el.closest('[role=dialog], .daily-workspace form, .meeting-editor, .manual-actions-form, .settings-grid form, .reader-detail form')) $dispatch('desk-dirty', { model: @js($model), dirty: true, value })" {{ $attributes->filter(fn ($value, $key) => !str_starts_with($key, 'wire:model') && $key !== 'id') }}>{{ $slot }}</select>
    <span class="helper" x-ref="fallback" hidden>{{ __('Search unavailable. Choose from the list.') }}</span>
</div>
