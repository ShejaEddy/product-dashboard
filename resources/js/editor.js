import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { Markdown } from '@tiptap/markdown';
import Image from '@tiptap/extension-image';
import TaskList from '@tiptap/extension-task-list';
import TaskItem from '@tiptap/extension-task-item';
import { TableKit } from '@tiptap/extension-table';

export function validLink(value) {
    return /^(https?:\/\/[^\s]+|mailto:[^\s@]+@[^\s@]+)$/i.test(value.trim());
}

export function portableText(html) {
    const document = new DOMParser().parseFromString(html, 'text/html');
    document.querySelectorAll('a').forEach(link => {
        const href = link.getAttribute('href') || '';
        if (validLink(href) && !link.textContent.includes(href)) link.append(` (${href})`);
    });
    document.querySelectorAll('img').forEach(image => image.replaceWith(`[${image.alt || 'Image'}]`));
    document.querySelectorAll('br').forEach(break_ => break_.replaceWith('\n'));
    document.querySelectorAll('p,h1,h2,h3,h4,blockquote,pre').forEach(block => block.append('\n\n'));
    document.querySelectorAll('li,tr').forEach(block => block.append('\n'));
    return document.body.textContent.replace(/\n{3,}/g, '\n\n').trim();
}

export function mountEditor(state, options) {
    const root = state.$el;
    state.root = root;
    root.richEditor?.destroy();
    state.$refs.visual.replaceChildren();
    const extensions = [StarterKit.configure({ link: { openOnClick: false, autolink: true, protocols: ['http', 'https', 'mailto'], isAllowedUri: url => validLink(url) } }), Markdown, Image.configure({ allowBase64: false }), TaskList, TaskItem.configure({ nested: true }), TableKit.configure({ table: { resizable: false } })];
    root.richEditor = new Editor({
        element: state.$refs.visual,
        extensions,
        content: state.value || '',
        contentType: 'markdown',
        editable: !options.readonly,
        editorProps: {
            attributes: { role: 'textbox', 'aria-multiline': 'true', 'aria-label': options.label, 'data-placeholder': options.placeholder || '', spellcheck: 'true' },
            handlePaste(view, event) {
                const files = Array.from(event.clipboardData?.files || []).filter(file => file.type.startsWith('image/'));
                if (files.length && !options.readonly) { event.preventDefault(); state.images(files); return true; }
                const text = event.clipboardData?.getData('text/plain')?.trim() || '';
                if (validLink(text) && !view.state.selection.empty && !options.readonly) {
                    root.richEditor.chain().focus().setLink({ href: text }).run();
                    return true;
                }
                return false;
            },
            handleDrop(view, event) {
                const files = Array.from(event.dataTransfer?.files || []).filter(file => file.type.startsWith('image/'));
                if (!files.length || options.readonly) return false;
                event.preventDefault();
                state.images(files, view.posAtCoords({left:event.clientX,top:event.clientY})?.pos ?? view.state.doc.content.size);
                return true;
            },
        },
        onUpdate({ editor }) {
            state.value = editor.getMarkdown();
            state.error = '';
            state.$dispatch('desk-dirty', { model: options.model, dirty: state.value !== state.savedValue });
        },
        onSelectionUpdate() { state.revision++; },
        onTransaction() { state.revision++; },
    });
    state.$watch('value', value => {
        const editor = root.richEditor;
        if (editor && value !== editor.getMarkdown() && !state.source) {
            editor.commands.setContent(value || '', { contentType: 'markdown', emitUpdate: false });
        }
    });
    const owner = root.closest('[wire\\:id]');
    owner.editorBaselines ??= new Map();
    if (!owner.editorBaselines.has(options.model)) owner.editorBaselines.set(options.model, state.value);
    state.savedValue = owner.editorBaselines.get(options.model);
    state.ready = true;
}

export function editorState(value, options) {
    return {
        root: null,
        value, savedValue: value, ready: false, source: false, copied: false, copyFallback: '', error: '', busy: false,
        revision: 0, linkOpen: false, linkUrl: '', linkLabel: '',
        init() { mountEditor(this, options); },
        destroy() { this.root.richEditor?.destroy(); },
        active(name) { this.revision; return this.root.richEditor?.isActive(name) || false; },
        command(name) {
            if (options.readonly || this.busy) return;
            const chain = this.root.richEditor.chain().focus();
            const commands = { bold: 'toggleBold', italic: 'toggleItalic', bulletList: 'toggleBulletList', orderedList: 'toggleOrderedList', taskList: 'toggleTaskList', blockquote: 'toggleBlockquote', codeBlock: 'toggleCodeBlock', undo: 'undo', redo: 'redo' };
            if (name === 'heading') chain.toggleHeading({ level: 2 }).run();
            else if (commands[name]) chain[commands[name]]().run();
        },
        toggleSource() {
            if (this.source) this.root.richEditor.commands.setContent(this.value || '', { contentType: 'markdown', emitUpdate: false });
            this.source = !this.source;
        },
        openLink() {
            if (options.readonly) return;
            const editor = this.root.richEditor;
            this.linkUrl = editor.getAttributes('link').href || '';
            const { from, to } = editor.state.selection;
            this.linkLabel = editor.state.doc.textBetween(from, to);
            this.linkOpen = true;
            this.$nextTick(() => this.$refs.linkUrl.focus());
        },
        insertLink() {
            if (!validLink(this.linkUrl)) { this.error = options.invalidLink; return; }
            const editor = this.root.richEditor;
            const chain = editor.chain().focus().extendMarkRange('link');
            if (editor.state.selection.empty && this.linkLabel) chain.insertContent({ type: 'text', text: this.linkLabel, marks: [{ type: 'link', attrs: { href: this.linkUrl.trim() } }] }).run();
            else chain.setLink({ href: this.linkUrl.trim() }).run();
            this.error = ''; this.linkOpen = false;
        },
        removeLink() { this.root.richEditor.chain().focus().extendMarkRange('link').unsetLink().run(); this.linkOpen = false; },
        async images(files, position = null) {
            if (options.readonly || this.busy) return;
            this.busy = true; this.error = '';
            this.root.setAttribute('aria-busy', 'true');
            this.root.richEditor.setEditable(false);
            this.$dispatch('desk-uploading', { busy: true });
            try {
                for (const file of files) {
                    if (!file.type.startsWith('image/')) continue;
                    await new Promise((resolve, reject) => this.$wire.upload('pastedImage', file, resolve, reject));
                    const result = await this.$wire.storeImage();
                    const editor = this.root.richEditor;
                    if (position === null) editor.chain().focus().setImage({ src: result.url, alt: result.name }).run();
                    else {
                        editor.chain().focus().insertContentAt(position, {type:'image',attrs:{src:result.url,alt:result.name}}).run();
                        position = editor.state.selection.to;
                    }
                }
            } catch { this.error = options.imageError; }
            finally { this.busy = false; this.root.removeAttribute('aria-busy'); this.root.richEditor.setEditable(!options.readonly); this.$dispatch('desk-uploading', { busy: false }); }
        },
        async copy(format = options.copyFormat) {
            this.error = ''; this.copied = false; this.copyFallback = '';
            const editor = this.root.richEditor;
            if (this.source) editor.commands.setContent(this.value || '', { contentType: 'markdown', emitUpdate: false });
            const html = editor.getHTML();
            const safe = new DOMParser().parseFromString(html, 'text/html');
            safe.querySelectorAll('img').forEach(image => image.replaceWith(document.createTextNode(`[${image.alt || options.imageLabel}]`)));
            if (format === 'email') {
                for(const paragraph of safe.querySelectorAll('p')) {
                    const closing=[options.emailClosing,'Best regards,'].find(value=>paragraph.textContent.replace(/\s+/g,'') === (value+'Eddy').replace(/\s+/g,''));
                    if(closing) paragraph.replaceChildren(document.createTextNode(closing),document.createElement('br'),document.createTextNode('Eddy'));
                }
                for(const link of safe.querySelectorAll('a[href]')) {
                    const match=link.href.match(/^https:\/\/bildaudigital\.youtrack\.cloud\/issue\/([A-Za-z0-9-]+)$/);
                    if(!match || link.textContent.trim()!==link.href) continue;
                    const paragraph=link.closest('p');
                    if(!paragraph) continue;
                    let title=paragraph.textContent.replace(link.textContent,'').trim();
                    let target=paragraph;
                    if(!title && paragraph.previousElementSibling?.tagName==='P') {title=paragraph.previousElementSibling.textContent.trim();target=paragraph.previousElementSibling;}
                    if(title!==match[1] && !title.startsWith(match[1]+' ')) continue;
                    const identifier=document.createElement('a');identifier.href=link.href;identifier.textContent=match[1];
                    target.replaceChildren(identifier,document.createTextNode(title.slice(match[1].length)));
                    if(target!==paragraph) paragraph.remove();
                }
            }
            const text = portableText(safe.body.innerHTML);
            let clipboardHtml = safe.body.innerHTML;
            if (format === 'teams') {
                clipboardHtml = '<div>' + Array.from(safe.body.children, block => {
                    if (/^H[1-6]$/.test(block.tagName)) return '<strong>' + block.innerHTML + '</strong>';
                    return block.innerHTML;
                }).join('<br><br>') + '</div>';
            }
            try {
                if (format !== 'plain' && navigator.clipboard?.write && globalThis.ClipboardItem) {
                    try {
                        await navigator.clipboard.write([new ClipboardItem({ 'text/html': new Blob([clipboardHtml], { type: 'text/html' }), 'text/plain': new Blob([text], { type: 'text/plain' }) })]);
                    } catch { await navigator.clipboard.writeText(text); }
                } else await navigator.clipboard.writeText(text);
                this.copied = true; setTimeout(() => { this.copied = false; }, 2500);
                this.$dispatch('desk-content-copied', { content:this.value, format });
            } catch {
                this.copyFallback = text;
                this.error = options.copyError;
                this.$nextTick(() => { this.$refs.clipboard.focus(); this.$refs.clipboard.select(); });
            }
        },
    };
}
