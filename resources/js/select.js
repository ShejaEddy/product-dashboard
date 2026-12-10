import Select from 'tom-select/base';
import removeButton from 'tom-select/plugins/remove_button/plugin.js';

Select.define('remove_button', removeButton);
Select.define('popover_dropdown', function () {
    const picker = this;
    const resize = new ResizeObserver(() => picker.positionDropdown());
    picker.hook('after', 'setup', () => {
        picker.dropdown.setAttribute('popover', 'manual');
        resize.observe(picker.control);
    });
    picker.hook('instead', 'positionDropdown', () => {
        if (!picker.isOpen || !picker.dropdown.isConnected) return;
        const rect = picker.control.getBoundingClientRect();
        const viewport = window.visualViewport;
        const top = viewport?.offsetTop || 0;
        const left = viewport?.offsetLeft || 0;
        const bottom = top + (viewport?.height || innerHeight);
        const right = left + (viewport?.width || innerWidth);
        if (rect.bottom <= top || rect.top >= bottom || rect.right <= left || rect.left >= right) return picker.close();
        for (let parent = picker.control.parentElement; parent; parent = parent.parentElement) {
            if (!/(auto|scroll|hidden|clip)/.test(getComputedStyle(parent).overflowY)) continue;
            const clip = parent.getBoundingClientRect();
            if (rect.bottom <= clip.top || rect.top >= clip.bottom) return picker.close();
        }
        Object.assign(picker.dropdown.style, {
            width: Math.min(rect.width, right - left - 16) + 'px',
            left: Math.max(left + 8, Math.min(rect.left, right - rect.width - 8)) + 'px',
        });
        if (!picker.dropdown.matches(':popover-open')) picker.dropdown.showPopover();
        const above = Math.max(0, rect.top - top - 16);
        const below = Math.max(0, bottom - rect.bottom - 16);
        const chrome = picker.dropdown.getBoundingClientRect().height - picker.dropdown_content.getBoundingClientRect().height;
        const upwards = below < Math.min(240, picker.dropdown_content.scrollHeight) + chrome && above > below;
        picker.dropdown_content.style.maxHeight = Math.max(0, Math.min(240, (upwards ? above : below) - chrome)) + 'px';
        picker.dropdown.style.top = (upwards ? rect.top - 8 - picker.dropdown.getBoundingClientRect().height : rect.bottom + 8) + 'px';
    });
    picker.hook('after', 'refreshOptions', () => picker.positionDropdown());
    const reposition = event => {
        if (picker.isOpen && (!(event.target instanceof Node) || !picker.dropdown.contains(event.target))) picker.positionDropdown();
    };
    const hide = () => {
        if (picker.dropdown.isConnected && picker.dropdown.matches(':popover-open')) picker.dropdown.hidePopover();
    };
    document.addEventListener('scroll', reposition, true);
    window.visualViewport?.addEventListener('resize', reposition);
    window.visualViewport?.addEventListener('scroll', reposition);
    picker.on('dropdown_close', hide);
    picker.on('destroy', () => {
        resize.disconnect();
        document.removeEventListener('scroll', reposition, true);
        window.visualViewport?.removeEventListener('resize', reposition);
        window.visualViewport?.removeEventListener('scroll', reposition);
        hide();
    });
});
Select.define('bulk_selection', function (options) {
    const picker = this;
    picker.settings.shouldLoad = () => true;
    picker.hook('after', 'setup', () => {
        const bar = document.createElement('div');
        bar.className = 'select-bulk-actions';
        for (const [action, label] of [['all', options.all], ['clear', options.clear]]) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'text-button';
            button.textContent = label;
            button.addEventListener('click', event => {
                event.preventDefault();
                event.stopPropagation();
                if (picker.isDisabled || picker.isReadOnly) return;
                const values = action === 'clear' ? [] : [...new Set([...picker.items, ...picker.search(picker.inputValue()).items.map(item => String(item.id)).filter(value => value !== '' && !picker.options[value]?.disabled)])];
                picker.setValue(values);
                picker.focus();
            });
            bar.append(button);
        }
        picker.dropdown.prepend(bar);
        picker.on('dropdown_open', () => bar.querySelectorAll('button').forEach(button => button.disabled = picker.isDisabled || picker.isReadOnly));
    });
});
export default Select;
