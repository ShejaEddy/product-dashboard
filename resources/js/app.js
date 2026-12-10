import { Livewire } from '../../vendor/livewire/livewire/dist/livewire.esm';

let notificationAudio;

function registerRequestFeedback() {
    window.Livewire.interceptMessage(({ message, onSuccess }) => {
        onSuccess(({ payload }) => {
            if (!message.component.el.isConnected) Object.keys(payload.effects).forEach(key => delete payload.effects[key]);
        });
    });
    window.Livewire.interceptRequest(({ request, onSuccess, onError, onFailure, onRedirect }) => {
        const current = () => [...request.messages].some(message => message.component.el.isConnected);
        onSuccess(() => { if (current()) window.dispatchEvent(new CustomEvent('desk-request-succeeded')); });
        onError(({ response, preventDefault }) => {
            preventDefault();
            if (current()) window.dispatchEvent(new CustomEvent('desk-request-failed', { detail: { status: response.status } }));
        });
        onFailure(() => { if (current()) window.dispatchEvent(new CustomEvent('desk-request-failed', { detail: { status: 503 } })); });
        onRedirect(({ preventDefault }) => { if (!current()) preventDefault(); });
    });
}
if (window.Livewire) registerRequestFeedback();
else document.addEventListener('livewire:init', registerRequestFeedback, { once: true });

function registerRichEditor() {
    window.Alpine.store('notificationSound', {
        enabled:true, blocked:false, pending:[], owner:null, ready:false, heard:new Set(), error:'',
        init() {
            try { this.enabled=localStorage.getItem('desk-notification-sound')!=='off'; } catch {}
            this.sync(document.querySelector('.reminder-bell'));
        },
        sync(button) {
            if(!button)return;
            const owner=button.closest('.desk-shell').dataset.ownerId;
            this.error=button.dataset.soundError;
            if(this.owner!==owner) {
                this.owner=owner;this.pending=[];this.ready=false;this.heard=new Set();
                try {
                    const saved=sessionStorage.getItem('desk-notification-sounds:'+owner);
                    if(saved!==null) {this.heard=new Set(JSON.parse(saved));this.ready=true;}
                } catch {}
            }
            const keys=JSON.parse(button.dataset.notificationKeys);
            const active=new Set(keys),fresh=this.ready && this.enabled ? keys.filter(key=>!this.heard.has(key)) : [];
            this.pending=[...new Set([...this.pending,...fresh])].filter(key=>active.has(key));
            keys.forEach(key=>this.heard.add(key));this.ready=true;
            try {sessionStorage.setItem('desk-notification-sounds:'+owner,JSON.stringify([...this.heard]));} catch {}
            this.play();
        },
        async unlock(preview=false) {
            if(!this.enabled || !this.owner)return;
            try {
                notificationAudio ??= new AudioContext();
                if(notificationAudio.state!=='running')await notificationAudio.resume();
                this.blocked=notificationAudio.state!=='running';
                if(preview)this.pending=['preview'];
                this.play();
            } catch {
                this.blocked=true;
                if(preview)window.dispatchEvent(new CustomEvent('desk-copy-feedback',{detail:{message:this.error,tone:'error'}}));
            }
        },
        play() {
            if(!this.enabled || !this.pending.length)return;
            if(notificationAudio?.state!=='running') {this.blocked=true;return;}
            const start=notificationAudio.currentTime;
            for(const [index,frequency] of [660,880].entries()) {
                const oscillator=notificationAudio.createOscillator(),gain=notificationAudio.createGain(),at=start+index*0.16;
                oscillator.frequency.value=frequency;
                gain.gain.setValueAtTime(0,at);gain.gain.linearRampToValueAtTime(0.12,at+0.015);gain.gain.exponentialRampToValueAtTime(0.001,at+0.3);
                oscillator.connect(gain);gain.connect(notificationAudio.destination);
                oscillator.onended=()=>{oscillator.disconnect();gain.disconnect();};
                oscillator.start(at);oscillator.stop(at+0.32);
            }
            this.pending=[];this.blocked=false;
        },
        toggle() {
            this.enabled=!this.enabled;this.pending=[];this.blocked=false;
            try {localStorage.setItem('desk-notification-sound',this.enabled?'on':'off');} catch {}
            if(this.enabled)this.unlock(true);
        },
    });
    window.Alpine.data('deskConfirmation',()=>({
        label:'',message:'',destructive:false,opener:null,trigger:null,proceed:null,cancel:null,expression:'',action:'',overflow:'',
        open(detail) {
            if(this.proceed) {detail.cancel();return;}
            this.trigger=detail.el;
            this.opener=detail.el.matches('form') ? detail.el.querySelector('button[type="submit"],button:not([type]),input[type="submit"]') : detail.el;
            this.expression=detail.el.getAttribute('wire:confirm');
            this.action=detail.el.getAttribute('wire:click') || detail.el.getAttribute('wire:submit');
            this.label=(this.opener?.getAttribute('aria-label') || this.opener?.textContent || '').replace(/[↗→]\s*$/,'').trim() || this.$refs.dialog.querySelector('[data-fallback-label]').dataset.fallbackLabel;
            this.message=detail.message;
            this.destructive=this.opener?.classList.contains('danger-text') || false;
            this.proceed=detail.proceed;this.cancel=detail.cancel;
            this.overflow=document.documentElement.style.overflow;
            this.$refs.dialog.removeAttribute('aria-hidden');
            document.documentElement.style.overflow='hidden';
            this.$refs.dialog.showModal();
            this.$nextTick(()=>{if(this.proceed && this.$refs.dialog.open)this.$refs.cancel.focus({preventScroll:true});});
        },
        finish(confirmed) {
            if(!this.proceed)return;
            const proceed=this.proceed,cancel=this.cancel,trigger=this.trigger,opener=this.opener;
            const current=trigger.isConnected && !opener?.disabled && trigger.getAttribute('wire:confirm')===this.expression && (trigger.getAttribute('wire:click') || trigger.getAttribute('wire:submit'))===this.action;
            this.proceed=null;this.cancel=null;
            this.$refs.dialog.close();document.documentElement.style.overflow=this.overflow;
            this.$refs.dialog.setAttribute('aria-hidden','true');
            this.$nextTick(()=>{if(!this.proceed && opener?.isConnected)opener.focus({preventScroll:true});});
            if(confirmed && current)proceed();
            else {
                cancel();
                if(confirmed)window.dispatchEvent(new CustomEvent('desk-copy-feedback',{detail:{message:this.$refs.dialog.querySelector('[data-stale-message]').dataset.staleMessage,tone:'error'}}));
            }
        },
        destroy() {this.finish(false);}
    }));
    window.Alpine.data('deskCopyText', options=>({
        async copy() {
            try { await navigator.clipboard.writeText(options.value); this.$dispatch('desk-copy-feedback',{message:options.success,tone:'success'}); }
            catch { if(this.$refs.text){const range=document.createRange();range.selectNodeContents(this.$refs.text);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);}this.$dispatch('desk-copy-feedback',{message:options.failure,tone:'error'}); }
        },
    }));
    window.Alpine.data('deskMedia',()=>({
        url:'',title:'',zoom:false,loading:false,error:false,message:'',tone:'success',timer:null,opener:null,overflow:'',
        feedback(detail) { this.message=detail.message;this.tone=detail.tone;clearTimeout(this.timer);this.$nextTick(()=>{const notice=this.$refs.notice;if(!notice?.isConnected)return;notice.showPopover();this.timer=setTimeout(()=>{if(notice.isConnected)notice.hidePopover();},this.tone==='error'?8000:2500);}); },
        open(detail) { if(!this.url)this.overflow=document.documentElement.style.overflow;this.opener=document.activeElement;this.url=detail.url;this.title=detail.title;this.zoom=false;this.loading=true;this.error=false;document.documentElement.style.overflow='hidden';this.$refs.viewer.showModal(); },
        closed() { if(this.$refs.viewer.open)return;document.documentElement.style.overflow=this.overflow;this.url='';queueMicrotask(()=>{if(!this.$refs.viewer.open)(this.opener?.isConnected && this.opener.getClientRects().length ? this.opener : document.querySelector('#main'))?.focus({preventScroll:true});}); },
        destroy() {clearTimeout(this.timer);if(this.$refs.viewer.open){this.$refs.viewer.close();document.documentElement.style.overflow=this.overflow;}}
    }));
    window.Alpine.data('deskRecovery', recoveryState);
    window.Alpine.data('deskRichEditor', options => ({
        root: null,
        value: options.value, ready: false, busy: false, source: false, copied: false, copyFallback: '',
        error: '', revision: 0, linkOpen: false, linkUrl: '', linkLabel: '',
        async init() {
            try {
                const { editorState, mountEditor } = await import('./editor.js');
                if (!this.$el.isConnected) return;
                const methods = editorState(this.value, options);
                delete methods.value; delete methods.init;
                Object.assign(this, methods);
                mountEditor(this, options);
            } catch {
                this.error = options.loadError; this.source = true;
            }
        },
        destroy() { this.$el.richEditor?.destroy(); },
        active() { return false; }, command() {}, openLink() {}, copy() {}, images() {},
    }));
}
if (window.Alpine) registerRichEditor();
else document.addEventListener('alpine:init', registerRichEditor, { once: true });

document.addEventListener('keydown', event => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k' && !event.defaultPrevented && !event.target.closest('.rich-editor')) {
        event.preventDefault();
        if (!document.querySelector('.confirmation-dialog[open],.assistant-dialog[open],.image-viewer[open]')) window.dispatchEvent(new CustomEvent('desk-shortcuts'));
    }
});

const unsaved = new Map();
const initialInputs = new WeakMap();
const recoveryFields = new Map();
let recovering = false;
let deskNavigating = false;
let restoringWorkspace = false;
let workspaceTrigger = null;
let workspaceInteracted = false;
for (const name of ['pointerdown', 'keydown']) {
    document.addEventListener(name, () => { workspaceInteracted = true; }, true);
}
document.addEventListener('livewire:navigating', event => {
    deskNavigating = true;
    event.detail.onSwap(() => {
        document.querySelectorAll('[data-workspace-navigating]').forEach(element => {
            element.inert = false;
            delete element.dataset.workspaceNavigating;
        });
    });
});
let recoveryUnavailable = false;
function recoveryKey(suffix = 'drafts') { return 'product-desk:recovery:' + document.querySelector('.desk-shell')?.dataset.ownerId + ':' + suffix; }
function saveNavigation() {
    const state=navigationState();
    const metadata=Object.fromEntries(['deskFrom','deskDepth','deskParent','deskReturnFocus','deskReturnLabel','deskReturnScroll'].filter(key=>key in state).map(key=>[key,state[key]]));
    try {sessionStorage.setItem(recoveryKey('navigation:'+location.pathname),JSON.stringify(metadata));} catch {}
}
function navigationState() {
    const state=history.state || {};
    if(state.deskFrom || performance.getEntriesByType('navigation')[0]?.type !== 'reload') return state;
    try {return {...JSON.parse(sessionStorage.getItem(recoveryKey('navigation:'+location.pathname)) || '{}'),...state};} catch {return state;}
}
function recoveryRecords() {
    try { const rows = JSON.parse(localStorage.getItem(recoveryKey()) || '[]'); return Array.isArray(rows) ? rows : []; }
    catch { recoveryUnavailable = true; return []; }
}
function writeRecovery(rows) {
    try { localStorage.setItem(recoveryKey(), JSON.stringify(rows)); recoveryUnavailable = false; }
    catch { recoveryUnavailable = true; }
    window.dispatchEvent(new CustomEvent('desk-recovery-changed'));
    return !recoveryUnavailable;
}
function forgetRecovery(component, models) {
    const rows=recoveryRecords(); let changed=false;
    for(const [key,id] of recoveryFields) {
        if(!key.startsWith(component.getAttribute('wire:id')+':')) continue;
        const model=key.slice(key.indexOf(':')+1);
        if(!models.some(field=>model===field || model.startsWith(field+'.'))) continue;
        const row=rows.find(row=>row.id===id);
        if(row){delete row.fields[model];changed=true;}
        recoveryFields.delete(key);
    }
    if(changed) writeRecovery(rows.filter(row=>Object.keys(row.fields || {}).length));
}
function recoveryContext(component, model = '') {
    if (!component?.dataset.recoveryModels) return null;
    const wire = window.Livewire.find(component.getAttribute('wire:id'));
    const get = name => wire.get(name);
    let context, scope;
    if (component.classList.contains('daily-workspace')) {
        const entry = get('showEntry') && !['summary','priorities','aiProvider','aiModel'].includes(model);
        context = {kind:entry ? 'entry' : 'day', day:get('day'), entry:entry ? get('entryId') : null};
        scope = entry ? component.querySelector('form[wire\\:submit="saveEntry"]') : component;
    } else if (get('showPersonalReminder')) {
        context = {kind:'personal',personal:get('personalReminderId')}; scope = component.querySelector('.personal-reminder-dialog');
    } else if (get('showEmailReminder') || model.startsWith('manualTo') || ['manualSubject','manualBody','manualDueAt'].includes(model)) {
        context = {kind:'reminder',ticket:Number(get('manualTicketId')) || null,reminder:get('emailReminderId'),recipientRole:get('manualRecipientRole'),parent:get('ticketId'),tab:get('ticketTab')};
        scope = component.querySelector('.reminder-dialog');
    } else if (get('showAssistant') && get('assistantContext')?.investigate && get('assistantReviewId')) {
        context = {kind:'assistance',assistance:get('assistantReviewId')}; scope = component.querySelector('.assistant-host');
    } else if (get('showDraft') || /^(request|requester$|source$)/.test(model)) {
        context = {kind:'request',message:get('messageId'),intake:get('intakeSourceId'),original:get('requestOriginal')};
        scope = component.querySelector('.request-dialog');
    } else if (get('proposalId') && !get('ticketId')) {
        context = {kind:'proposal',proposal:get('proposalId')}; scope = component.querySelector('.reader-detail') || component;
    } else if (get('ticketId')) {
        const investigation = ['question','pastedReport','investigationTitle','investigationModel','feedbackText','feedbackAction','feedbackStatus','feedbackIncludeEvidence'].includes(model) || (!model && get('ticketTab') === 'qa');
        context = {kind:investigation ? 'investigation' : 'ticket',ticket:get('ticketId'),tab:get('ticketTab'),version:get('seenVersion')};
        if (investigation) context.investigation = get('investigationId');
        scope = investigation ? component.querySelector(['feedbackText','feedbackAction','feedbackStatus','feedbackIncludeEvidence'].includes(model) || !component.querySelector('form[wire\\:submit="savePastedReport"]') ? 'form[wire\\:submit="prepareInvestigationFeedback"]' : 'form[wire\\:submit="savePastedReport"]') : component.querySelector('.ticket-modal-host');
    } else if (get('showStandupEditor')) {
        context = {kind:'standup',meetingDay:get('standupDay'),item:get('standupItemId')}; scope = component.querySelector('.meeting-editor');
    } else if (get('showStandupEditor')) {
        context = {kind:'standup',meetingDay:get('standupDay'),item:get('standupItemId')}; scope = component.querySelector('.meeting-editor');
    } else if (get('showBulkInvestigations')) {
        context = {kind:'bulk-investigations',tickets:get('aiTicketIds') || [],question:get('bulkInvestigationQuestion'),model:get('bulkInvestigationModel'),batch:get('bulkInvestigationBatchId'),purpose:get('bulkInvestigationPurpose'),start:get('bulkInvestigationStart')}; scope = component.querySelector('.bulk-investigations-dialog');
    } else if (get('showBulkReminders')) {
        context = {kind:'bulk',tickets:get('aiTicketIds'),recipientRole:get('bulkRecipientRole'),days:get('bulkDays'),template:get('bulkMessage')}; scope = component.querySelector('.bulk-reminders-dialog');
    } else {
        context = {kind:'page',panel:get('showManualActions') ? 'manual' : '',tickets:get('aiTicketIds') || []}; scope = component;
    }
    scope ||= component;
    const entity = context.kind === 'standup' ? context.meetingDay+':'+(context.item || 'new') : context.kind === 'assistance' ? context.assistance : context.kind === 'personal' ? context.personal : context.kind === 'ticket' ? context.ticket : context.kind === 'reminder' ? (context.reminder || (context.ticket ? 'new:'+context.ticket+':'+get('manualRecipientRole') : null)) : context.kind === 'investigation' ? context.investigation : context.kind === 'proposal' ? context.proposal : context.kind === 'entry' ? context.entry : context.kind === 'day' ? context.day : context.kind === 'page' ? location.pathname : null;
    context.recoveryId = entity ? context.kind + ':' + entity : (scope.dataset.recoveryOverride || (scope.dataset.recoveryKey ||= context.kind + ':new:' + crypto.randomUUID()));
    return {wire,context,scope,component:component.classList.contains('daily-workspace') ? 'day' : 'desk'};
}
function keepRecovery(component, element, model, value) {
    model = model.split('.')[0];
    if (recovering || !JSON.parse(component?.dataset.recoveryModels || '[]').includes(model)) return true;
    const info = recoveryContext(component, model);
    if (!info) return;
    const rows = recoveryRecords();
    let record = rows.find(row => row.id === info.context.recoveryId);
    if (!record) { record = {id:info.context.recoveryId,fields:{}}; rows.push(record); }
    const editor = element?.closest?.('.rich-editor');
    if (editor && editor.dataset.editorModel === model) value = window.Alpine.$data(editor).value;
    else if (element && modelOf(element) && element.getAttribute(modelOf(element)) === model && !['checkbox','radio','file'].includes(element.type) && element.tagName !== 'SELECT') value = element.value;
    else if (value === undefined) value = info.wire.get(model);
    if (model === 'proposedValue' && value) for (const field of ['proposedField','proposedTagOperation']) {
        record.fields[field] = info.wire.get(field);
        recoveryFields.set(component.getAttribute('wire:id')+':'+field,record.id);
    }
    record.fields[model] = value;
    Object.assign(record,{context:info.context,component:info.component,url:location.pathname+location.search,updatedAt:Date.now(),label:(info.context.kind === 'personal' ? info.wire.get('personalTitle') : '') || component.querySelector('.reminder-dialog .dialog-heading h2,.drawer-title h2,.request-dialog .dialog-heading h2,.bulk-investigations-dialog .dialog-heading h2')?.textContent.trim() || info.wire.get('requestSummary') || document.querySelector('.main-content h1')?.textContent.trim() || 'Product Desk'});
    recoveryFields.set(component.getAttribute('wire:id')+':'+model,record.id);
    return writeRecovery(rows);
}
function rememberWorkspace() {
    if (recovering || !document.querySelector('.desk-shell')) return;
    const component = document.querySelector('.desk-shell');
    const wire = window.Livewire?.find(component.getAttribute('wire:id'));
    if (!wire) return;
    const target = wire.get('view') === 'day' && !wire.get('ticketId') && !wire.get('showEmailReminder') ? component.querySelector('.daily-workspace') : component;
    const info = recoveryContext(target);
    if (!info) return;
    const record = recoveryRecords().find(row=>row.id===info.context.recoveryId);
    try {
        if (!record || !Object.keys(record.fields || {}).length) localStorage.removeItem(recoveryKey('open'));
        else localStorage.setItem(recoveryKey('open'),JSON.stringify({id:info.context.recoveryId,context:info.context,component:info.component,url:location.pathname+location.search}));
    } catch { recoveryUnavailable = true; }
}
function recoveryState(messages) {
    return {
        drafts:[],problem:'',busy:false,
        init() {
            this.listener=()=>this.refresh();this.reopen=event=>this.reopenDraft(event);
            window.addEventListener('desk-recovery-changed',this.listener);window.addEventListener('desk-reopen-draft',this.reopen);this.refresh();
            const shell=this.$el.closest('.desk-shell');
            const preserveContext = restoringWorkspace;
            if(shell) { shell.inert=true; shell.workspaceFromHistory=preserveContext; }
            const ready=new Promise(resolve=>this.$nextTick(async()=>{try {await this.resume(preserveContext);} finally {if(shell?.isConnected && !deskNavigating && !shell.workspaceRefreshing) shell.inert=false;resolve();}}));
            if(shell) shell.recoveryReady=ready;
        },
        destroy() { window.removeEventListener('desk-recovery-changed',this.listener);window.removeEventListener('desk-reopen-draft',this.reopen); },
        async reopenDraft(event) {
            if(deskNavigating || recovering || this.busy) return;
            const component=document.querySelector('[wire\\:id="'+CSS.escape(event.detail.id)+'"]');
            if(component?.workspaceFromHistory) return;
            const info=recoveryContext(component);
            if(!info) return;
            const record=recoveryRecords().find(row=>row.id===info.context.recoveryId);
            if(record && Object.keys(record.fields || {}).length && (info.context.kind!=='page' || record.url===location.pathname+location.search)) await this.restore({...record,url:location.pathname+location.search,context:{...record.context,tab:info.context.tab}});
        },
        refresh() { this.drafts=recoveryRecords().filter(record=>Object.keys(record.fields || {}).length).sort((a,b)=>b.updatedAt-a.updatedAt); if(recoveryUnavailable) this.problem=messages.storageError;else if(this.problem===messages.storageError)this.problem=''; },
        discard(record) { for(const [key,id] of recoveryFields)if(id===record.id){recoveryFields.delete(key);unsaved.delete(key);} writeRecovery(recoveryRecords().filter(row=>row.id!==record.id)); },
        async resume(preserveContext = false) {
            if (deskNavigating) {
                await new Promise(resolve => document.addEventListener('livewire:navigated', resolve, {once:true}));
                if (!this.$el.isConnected) return;
            }
            let active;
            try { active=JSON.parse(sessionStorage.getItem(recoveryKey('pending')) || localStorage.getItem(recoveryKey('open')) || 'null'); sessionStorage.removeItem(recoveryKey('pending')); } catch { return; }
            const rows=recoveryRecords();
            const saved=active && rows.find(row=>row.id===active.id && row.url===active.url && Object.keys(row.fields || {}).length);
            const shell=this.$el.closest('.desk-shell');
            const wire=shell && window.Livewire.find(shell.getAttribute('wire:id'));
            const target=wire?.get('view')==='day' && !wire.get('ticketId') && !wire.get('showEmailReminder') ? shell.querySelector('.daily-workspace') : shell;
            const info=recoveryContext(target);
            const visible=info && rows.find(row=>row.id===info.context.recoveryId && Object.keys(row.fields || {}).length && (info.context.kind!=='page' || row.url===location.pathname+location.search));
            const record=saved?.url===location.pathname+location.search ? saved : visible;
            if (record) await this.restore({...record,url:location.pathname+location.search,context:{...record.context,tab:info?.context.tab ?? record.context.tab}}, preserveContext);
        },
        async restore(record, preserveContext = false) {
            if (this.busy) return;
            const url=new URL(record.url,location.origin);
            if(url.origin!==location.origin || !(url.pathname==='/dashboard' || url.pathname.startsWith('/desk/') || /^\/(tickets|investigations|reminders|drafts|requests|assistance|follow-ups)\//.test(url.pathname))) {this.problem=messages.restoreError;return;}
            if(url.pathname+url.search!==location.pathname+location.search) {
                try {sessionStorage.setItem(recoveryKey('pending'),JSON.stringify(record));location.assign(url.pathname+url.search);}catch{this.problem=messages.storageError;} return;
            }
            const component=document.querySelector(record.component==='day' ? '.daily-workspace' : '.desk-shell');
            if(!component) {this.problem=messages.restoreError;return;}
            this.busy=true; recovering=true; this.problem='';
            component.inert=true;
            try {
                const wire = window.Livewire.find(component.getAttribute('wire:id'));
                if (preserveContext && ['bulk','bulk-investigations','page','day','entry'].includes(record.context.kind)) {
                    const allowed = JSON.parse(component.dataset.recoveryModels || '[]');
                    const fields = Object.fromEntries(Object.entries(record.fields || {}).filter(([field]) => allowed.includes(field)));
                    const baselines = Object.fromEntries(Object.keys(fields).map(field => [field, wire.get(field)]));
                    for (const [field, value] of Object.entries(fields)) wire.$set(field, value, false);
                    await wire.$refresh();
                    component.dispatchEvent(new CustomEvent('desk-recovered', { bubbles: true, detail: { id: record.id, models: Object.keys(fields), baselines } }));
                } else await wire.recoverDraft(record.context,record.fields || {});
            } catch {this.problem=messages.restoreError;}
            finally {if(!component.workspaceRefreshing)component.inert=false;recovering=false;this.busy=false;rememberWorkspace();}
        },
    };
}
function modelOf(element) {
    return element?.getAttributeNames?.().find(name => name.startsWith('wire:model'));
}
function inputValue(element) { return element.type === 'checkbox' ? element.checked : element.value; }
function trackChange(element, model, dirty, value) {
    const component = element.closest('[wire\\:id]');
    const serverChange = element === component;
    if (serverChange && model) element = component.querySelector('[data-editor-model="' + CSS.escape(model) + '"]') || [...component.querySelectorAll('input,textarea')].find(input => input.getAttribute(modelOf(input)) === model) || element;
    if (dirty && serverChange && component?.editorBaselines?.has(model)) dirty = component.editorBaselines.get(model) !== window.Livewire.find(component.getAttribute('wire:id')).get(model);
    if (!component || !model) return;
    const key = component.getAttribute('wire:id') + ':' + model;
    if (dirty) { unsaved.set(key, { element, component, model, dialog: element.closest('[role="dialog"]') }); keepRecovery(component,element,model,value); }
    else {
        unsaved.delete(key);
        const root=model.split('.')[0];
        if([...unsaved.values()].some(item=>item.component===component && item.model.split('.')[0]===root)) keepRecovery(component,null,root);
        else forgetRecovery(component,[root]);
    }
}
document.addEventListener('focusin', event => {
    const element = event.target;
    if (modelOf(element) && !initialInputs.has(element)) initialInputs.set(element, inputValue(element));
});
document.addEventListener('input', event => {
    const element = event.target;
    const attribute = modelOf(element);
    if (!attribute || ['day','standupDay','standupAnalyzeIds','standupExtraTicketIds','standupShareAt','standupShareDaily','personalCategory','aiTicketIds','aiActionIds','aiBulkConfirmed','bulkTicketIds','bulkVerified'].includes(element.getAttribute(attribute)) || element.closest('.search-workspace,.conversation-controls,.filterbar,.action-filters,.action-extra-filters,.bulk-action-bar')) return;
    trackChange(element, element.getAttribute(attribute), !initialInputs.has(element) || initialInputs.get(element) !== inputValue(element));
});
document.addEventListener('desk-dirty', event => trackChange(event.target, event.detail.model, event.detail.dirty, event.detail.value));
function acknowledgeFields(event) {
    if (recovering && event.type === 'desk-loaded') return;
    const component = event.target.closest('[wire\\:id]');
    if (!component) return;
    component.editorBaselines ??= new Map();
    const matches = model => event.detail.models.some(field => model === field || model.startsWith(field + '.'));
    const rows = recoveryRecords();
    for (const [key,id] of recoveryFields) {
        if (!key.startsWith(component.getAttribute('wire:id')+':')) continue;
        if (id === event.detail.discardedId) { recoveryFields.delete(key); unsaved.delete(key); continue; }
        const model=key.slice(key.indexOf(':')+1);
        if(!matches(model)) continue;
        const row=rows.find(row=>row.id===id);
        const sameContext=recoveryContext(component,model)?.context.recoveryId===id;
        if(row && (event.type==='desk-saved' || (sameContext && JSON.stringify(row.fields[model])===JSON.stringify(window.Livewire.find(component.getAttribute('wire:id')).get(model))))) delete row.fields[model];
        recoveryFields.delete(key);
    }
    writeRecovery(rows.filter(row=>Object.keys(row.fields || {}).length && row.id !== event.detail.discardedId));
    if (event.detail.discardedId) {
        const url = new URL(location.href);
        if (event.detail.discardedId === 'proposal:' + url.searchParams.get('proposalId')) {
            url.searchParams.delete('proposalId');
            history.replaceState(history.state, '', url.pathname + url.search + url.hash);
        }
        requestAnimationFrame(() => {
            if (document.activeElement === document.body) (component.querySelector('.reader-list .proposal-row') || component.querySelector('.reader-list'))?.focus({ preventScroll: true });
        });
    }
    if(event.type==='desk-loaded') for(const scope of component.querySelectorAll('[data-recovery-override]')) delete scope.dataset.recoveryOverride;
    if(event.type==='desk-loaded' && event.detail.models.includes('question') && !window.Livewire.find(component.getAttribute('wire:id')).get('investigationId')) {
        const form=component.querySelector('form[wire\\:submit="savePastedReport"]');
        if(form) form.dataset.recoveryKey='investigation:new:'+crypto.randomUUID();
    }
    for (const model of event.detail.models) component.editorBaselines?.set(model, window.Livewire.find(component.getAttribute('wire:id')).get(model));
    for (const [key, item] of unsaved) if (item.component === component && matches(item.model)) {
        unsaved.delete(key);
        if (modelOf(item.element)) initialInputs.set(item.element, inputValue(item.element));
    }
    for (const editor of component.querySelectorAll('.rich-editor')) if (editor.closest('[wire\\:id]') === component && matches(editor.dataset.editorModel)) {
        const state = window.Alpine.$data(editor);
        state.savedValue = window.Livewire.find(component.getAttribute('wire:id')).get(editor.dataset.editorModel);
    }
}
document.addEventListener('desk-saved', acknowledgeFields);
document.addEventListener('desk-loaded', acknowledgeFields);
document.addEventListener('desk-loaded', event=>{
    if(recovering) return;
    const component=event.target.closest('[wire\\:id]');
    setTimeout(()=>{rememberWorkspace();if(component?.isConnected && !deskNavigating)window.dispatchEvent(new CustomEvent('desk-reopen-draft',{detail:{id:component.getAttribute('wire:id')}}));},0);
});
document.addEventListener('desk-recovered', event=>{
    const component=event.target.closest('[wire\\:id]');
    if(!component) return;
    component.editorBaselines ??= new Map();
    const record=recoveryRecords().find(row=>row.id===event.detail.id);
    const info=recoveryContext(component,event.detail.models[0] || '');
    if(info && record) info.scope.dataset.recoveryOverride=record.id;
    for(const model of event.detail.models) {
        component.editorBaselines.set(model,event.detail.baselines[model]);
        const element=component.querySelector('[data-editor-model="'+CSS.escape(model)+'"]') || [...component.querySelectorAll('input,textarea,select')].find(input=>input.getAttribute(modelOf(input))===model);
        if(element?.matches('.rich-editor')) window.Alpine.$data(element).savedValue=event.detail.baselines[model];
        else if(element) initialInputs.set(element,event.detail.baselines[model]);
        if(JSON.stringify(window.Livewire.find(component.getAttribute('wire:id')).get(model))!==JSON.stringify(event.detail.baselines[model])) {
            if(element) unsaved.set(component.getAttribute('wire:id')+':'+model,{element,component,model,dialog:element.closest('[role="dialog"]')});
            if(!record) keepRecovery(component,element,model);
        }
        if(record) recoveryFields.set(component.getAttribute('wire:id')+':'+model,record.id);
    }
    window.dispatchEvent(new CustomEvent('desk-recovery-changed'));
});
document.addEventListener('change',event=>{
    const element=event.target;
    const attribute=modelOf(element);
    if(attribute && initialInputs.has(element)) trackChange(element,element.getAttribute(attribute),JSON.stringify(initialInputs.get(element))!==JSON.stringify(inputValue(element)));
});
window.addEventListener('desk-request-succeeded',()=>setTimeout(()=>{
    if(recovering) return;
    const component=document.querySelector('.desk-shell');
    if(component){
        const wire=window.Livewire.find(component.getAttribute('wire:id'));
        for(const model of ['aiTicketIds','aiActionIds']) {
            const value=wire.get(model);
            if(value?.length) keepRecovery(component,null,model,value);
            else {
                const key=component.getAttribute('wire:id')+':'+model;
                const id=recoveryFields.get(key);
                if(id){const rows=recoveryRecords();const row=rows.find(row=>row.id===id);if(row)delete row.fields[model];recoveryFields.delete(key);writeRecovery(rows.filter(row=>Object.keys(row.fields).length));}
            }
        }
    }
    rememberWorkspace();
},0));
function guardLeaving(event, scope = null, dialogsOnly = false) {
    const active=scope?.closest('[wire\\:id]') || event.target?.closest?.('[wire\\:id]');
    if(active?.hasAttribute('data-request-active')) {event.preventDefault();event.stopImmediatePropagation();return false;}
    const pending=[...unsaved.values()].filter(item=>item.component.isConnected && JSON.parse(item.component.dataset.recoveryModels || '[]').includes(item.model.split('.')[0]) && (item.dialog ? item.dialog.isConnected : item.element.isConnected) && (!dialogsOnly || item.dialog) && (!scope || item.dialog===scope || scope.contains(item.element)));
    let stored=true;
    for(const item of pending) if(!keepRecovery(item.component,item.element,item.model)) stored=false;
    if(!stored){event.preventDefault();event.stopImmediatePropagation();window.dispatchEvent(new CustomEvent('desk-copy-feedback',{detail:{message:document.querySelector('.desk-shell')?.dataset.recoveryFailure,tone:'error'}}));return false;}
    if(pending.length) window.dispatchEvent(new CustomEvent('desk-copy-feedback',{detail:{message:document.querySelector('.desk-shell')?.dataset.recoverySaved,tone:'success'}}));
    return true;
}
document.addEventListener('click', event => {
    const button = event.target.closest('button,a,.modal-backdrop,dialog.ticket-drawer');
    if (!button) return;
    const action = button.getAttribute('wire:click') || '';
    const workspaceUrl = button.dataset.workspaceUrl;
    if (workspaceUrl || action.includes('visitWorkspace') || button.classList.contains('ticket-open') || button.matches('a[wire\\:navigate]')) workspaceTrigger = button;
    const shortcut = button.dataset.shortcutKind;
    const navigating = !!workspaceUrl || button.matches('a[wire\\:navigate],a[data-auth-navigation]') || /\$set\('view',|moveDay\(/.test(action) || ['go','queue','ai-action','proposal'].includes(shortcut);
    const closing = (button.classList.contains('dialog-close') && !button.hasAttribute('popovertarget')) || /closeWorkspace|closeReminderWorkspace|closeRequestWorkspace|closeTicket|closeReader|\$set\(.*show(?:EmailReminder|Draft).*false|\$set\('manualTicketId',''\)/.test(action);
    const backdrop = button === event.target && button.matches('.modal-backdrop,dialog.ticket-drawer');
    if (shortcut && ['ticket','followup','reminder','investigation','new'].includes(shortcut)) guardLeaving(event, null, true);
    else if (/newEntry|editEntry|\$set\('showEntry',false\)/.test(action)) { const form = document.querySelector('form[wire\\:submit="saveEntry"]'); if (form) guardLeaving(event, form); }
    else if (/visitWorkspace|openTicket|openInvestigation|newInvestigation|createDraft|openProposal|openEmailReminder/.test(action)) { const scope = document.querySelector('.ticket-drawer,.request-dialog,.reader-detail,.personal-reminder-dialog,.bulk-reminders-dialog,.bulk-investigations-dialog'); guardLeaving(event, scope); }
    else if (navigating || closing || backdrop) guardLeaving(event, navigating ? null : (button.closest('[role="dialog"]') || button.querySelector('[role="dialog"]')));
    if (button.matches('button[type="submit"],button[wire\\:click],[data-workspace-url]') && button.closest('[wire\\:id]')?.querySelector('.rich-editor[aria-busy="true"]')) {
        event.preventDefault(); event.stopImmediatePropagation();
    }
    if (workspaceUrl && !event.defaultPrevented && !button.matches(':disabled')) {
        event.preventDefault(); event.stopImmediatePropagation();
        window.dispatchEvent(new CustomEvent('desk-workspace-open', {detail:{url:workspaceUrl}}));
    }
}, true);
document.addEventListener('submit', event => {
    if (event.target.closest('[wire\\:id]')?.querySelector('.rich-editor[aria-busy="true"]')) { event.preventDefault(); event.stopImmediatePropagation(); }
}, true);
document.addEventListener('keydown', event => {
    if(document.querySelector('.confirmation-dialog[open]'))return;
    if (event.key !== 'Escape' || document.querySelector(':popover-open:not(.copy-notice),.ts-wrapper.dropdown-active') || event.target.closest('.ts-dropdown,.editor-link')) return;
    const dialogs = [...document.querySelectorAll('[role="dialog"]')];
    if (dialogs.length) guardLeaving(event, dialogs.at(-1));
}, true);
window.addEventListener('beforeunload', event => {
    saveNavigation();
    let stored=true;
    for(const item of unsaved.values()) if(item.element.isConnected && !keepRecovery(item.component,item.element,item.model)) stored=false;
    rememberWorkspace();
    if(!stored){event.preventDefault();event.returnValue='';}
});

document.addEventListener('input', event => {
    const element = event.target;
    if (!element.matches('.daily-datebar input[type=date]')) return;
    const component = element.closest('[wire\\:id]');
    const previous = window.Livewire.find(component.getAttribute('wire:id')).get('day');
    if (!guardLeaving(event)) element.value = previous;
}, true);

document.addEventListener('livewire:navigated', () => {
    deskNavigating = false;
    for (const [key,item] of unsaved) if (!item.component.isConnected) unsaved.delete(key);
    for (const key of recoveryFields.keys()) if(!document.querySelector('[wire\\:id="'+CSS.escape(key.slice(0,key.indexOf(':')))+'"]')) recoveryFields.delete(key);
});

document.addEventListener('change', event => {
    const select = event.target;
    if (!select.matches('.language-switcher select')) return;
    if (!document.querySelector('.rich-editor[aria-busy="true"]') && guardLeaving(event)) return;
    event.preventDefault(); event.stopImmediatePropagation();
    const component = select.closest('[wire\\:id]');
    const previous = window.Livewire.find(component.getAttribute('wire:id')).get('locale');
    select.closest('.select-field').picker?.setValue(previous, true);
}, true);

document.addEventListener('click',event=>{
    if(event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const anchor=event.target.closest('a');
    const image=anchor?.querySelector('img');
    if(!anchor || (!anchor.hasAttribute('data-view-image') && !anchor.matches('.image-evidence,.attachment-preview') && !anchor.querySelector('.image-evidence'))) return;
    if(!image && !anchor.hasAttribute('data-view-image')) return;
    event.preventDefault();event.stopPropagation();anchor.focus({preventScroll:true});
    window.dispatchEvent(new CustomEvent('desk-view-image',{detail:{url:anchor.dataset.imageSrc || image?.currentSrc || anchor.href,title:anchor.dataset.imageName || image?.alt || anchor.textContent.trim()}}));
},true);

Livewire.hook('directive.init',({el,directive,cleanup})=>{
    if(directive.value!=='confirm')return;
    const ask=(proceed,cancel)=>window.dispatchEvent(new CustomEvent('desk-confirm',{detail:{el,message:(el.getAttribute('wire:confirm') || directive.expression).replaceAll('\\n','\n'),proceed,cancel}}));
    let submitting=false;
    el.__livewire_confirm=(proceed,cancel)=>submitting ? proceed() : ask(proceed,cancel);
    if(el.matches('form')) {
        const submit=event=>{
            if(submitting)return;
            event.preventDefault();event.stopImmediatePropagation();
            ask(()=>{submitting=true;try{el.requestSubmit(event.submitter || undefined);}finally{submitting=false;}},()=>{});
        };
        el.addEventListener('submit',submit,true);
        cleanup(()=>el.removeEventListener('submit',submit,true));
    }
});

Livewire.hook('morphed',({el})=>window.Alpine.store('notificationSound').sync(el.querySelector('.reminder-bell')));
document.addEventListener('livewire:navigated',()=>window.Alpine.store('notificationSound').sync(document.querySelector('.reminder-bell')));
for(const event of ['pointerdown','keydown'])document.addEventListener(event,()=>window.Alpine.store('notificationSound').unlock());

Livewire.start();

let workspaceOrigin = null;
let workspacePrevious = null;
let workspaceNotice = '';
document.addEventListener('livewire:navigate', event => {
    if (!guardLeaving(event)) return;
    workspaceInteracted = false;
    restoringWorkspace = !!event.detail.history;
    const previousFocus = workspaceTrigger?.isConnected ? workspaceTrigger : document.activeElement;
    workspaceTrigger = null;
    const previousShell = document.querySelector('.desk-shell');
    if (previousShell) {
        previousShell.inert = true;
        previousShell.dataset.workspaceNavigating = 'true';
        queueMicrotask(() => {
            if (event.defaultPrevented && previousShell.isConnected) {
                previousShell.inert = false;
                delete previousShell.dataset.workspaceNavigating;
            }
        });
    }
    workspaceOrigin = !event.detail.history && /^\/(tickets|investigations|reminders|drafts|requests|assistance|follow-ups)\//.test(event.detail.url.pathname) ? location.pathname + location.search : null;
    const previousState = navigationState();
    workspacePrevious = workspaceOrigin ? {ticket: document.querySelector('.desk-shell')?.dataset.workspaceTicket, from: previousState.deskFrom, depth: previousState.deskDepth || 1} : null;
    if (workspaceOrigin && previousFocus instanceof HTMLElement && previousFocus !== document.body) {
        const marker = crypto.randomUUID();
        previousFocus.dataset.workspaceReturnFocus = marker;
        history.replaceState({ ...previousState, deskReturnFocus: marker, deskReturnLabel: previousFocus.getAttribute('aria-label'), deskReturnScroll: {x:scrollX,y:scrollY} }, '', location.href);
        saveNavigation();
    }
    queueMicrotask(() => { if (event.defaultPrevented) workspaceOrigin = null; });
});
document.addEventListener('livewire:navigated', () => {
    if (workspaceOrigin) {
        const ticket = document.querySelector('.desk-shell')?.dataset.workspaceTicket;
        const sameTicket = ticket && workspacePrevious?.ticket === ticket;
        history.replaceState({ ...history.state, deskFrom: sameTicket ? workspacePrevious.from : workspaceOrigin, deskDepth: sameTicket ? workspacePrevious.depth + 1 : 1, deskParent:workspaceOrigin }, '', location.href);
        saveNavigation();
    }
    workspacePrevious = null;
    workspaceOrigin = null;
    const restoredState = navigationState();
    const returnScroll = restoringWorkspace ? restoredState.deskReturnScroll : null;
    const focusTarget = restoredState.deskReturnFocus ? document.querySelector('[data-workspace-return-focus="' + CSS.escape(restoredState.deskReturnFocus) + '"]') : null;
    const focusLabel = focusTarget?.getAttribute('aria-label') || restoredState.deskReturnLabel;
    const returnFocus = () => requestAnimationFrame(() => requestAnimationFrame(() => {
        if (!shell?.isConnected || shell.inert) return;
        if (!workspaceInteracted) {
            const target = focusTarget?.isConnected ? focusTarget : (focusLabel ? document.querySelector('[aria-label="' + CSS.escape(focusLabel) + '"]') : null);
            (target || document.querySelector('#main'))?.focus({ preventScroll: true });
            if (returnScroll) window.scrollTo({left:returnScroll.x,top:returnScroll.y,behavior:'instant'});
        }
        if (workspaceNotice) {
            const notice = workspaceNotice;
            workspaceNotice = '';
            window.Livewire.find(shell.getAttribute('wire:id')).$set('notice', notice);
        }
    }));
    const shell = document.querySelector('.desk-shell[wire\\:id]');
    if (restoringWorkspace && shell) {
        shell.workspaceRefreshing=true;
        shell.inert=true;
        Promise.resolve(shell.recoveryReady).then(() => window.Livewire.find(shell.getAttribute('wire:id')).$refresh()).finally(() => {
            shell.workspaceRefreshing=false;
            shell.workspaceFromHistory=false;
            if(shell.isConnected) shell.inert=false;
        }).then(returnFocus, returnFocus);
    } else returnFocus();
    restoringWorkspace = false;
});
window.addEventListener('desk-workspace-back', event => {
    workspaceNotice = event.detail.notice || '';
    const state=navigationState();
    const steps=event.detail.single ? 1 : (state.deskDepth || 1);
    const parent=event.detail.single && state.deskDepth > 1 ? state.deskParent : state.deskFrom;
    const entry=window.navigation?.entries().find(item=>item.index===window.navigation.currentEntry.index-steps);
    const target=entry?.url ? new URL(entry.url) : null;
    const fallback=state.deskFrom || event.detail.fallback;
    if (parent && target?.origin===location.origin && target.pathname+target.search===parent) window.navigation.traverseTo(entry.key).finished.catch(error=>{if(error.name!=='AbortError')window.Livewire.navigate(fallback);});
    else window.Livewire.navigate(fallback);
});

window.addEventListener('desk-workspace-open', event => window.Livewire.navigate(event.detail.url, { preserveScroll: true }));
window.addEventListener('desk-workspace-saved', event => {
    const url = new URL(event.detail.url, location.origin);
    if (url.origin !== location.origin) return;
    history.replaceState(navigationState(), '', url.href);
    saveNavigation();
});
