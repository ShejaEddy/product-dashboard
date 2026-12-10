import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const contracts = {
    'standup-meeting': ['Complete collapsible developer groups without ticket pagination, compact reply/action disclosures, early agenda sharing, developer-grouped custom topics, status-led attention signals, completed-work exclusion, automatic agenda synchronization, successful-copy activity, idempotent discussions, secondary selection/sharing/AI tools, Prepare/Share/Discuss/Follow-up steps, shared filters with Dev meeting states applied to suggestions and saved topics, contextual counted shortcuts, overdue next checks, concrete changes since the last discussion, personal-reminder links and responsive EN/DE recovery', 'workspace.spec.js', 'WorkspaceTest', 'RecoveryTest'],
    'reminder-schedules': ['Fixed filtered cohorts; source-led recipients, preview/review, session recovery, individual/global pause with cancel/count/persistence, individual re-enable, queued and in-progress guards and captured send/reply outcomes', 'reminder.spec.js', 'WorkspaceTest', 'RecoveryTest'],
    'intake-investigation': ['Saved typed email cases, original sources, observed evidence and guarded wording/draft preparation; API wording stays unverified', 'editor-intake.spec.js', 'AiReviewTest'],
    'investigation-evidence': ['Ordered screen URLs and action steps, expected/observed results, matching screenshots, image viewer and explicit limits', 'editor-intake.spec.js', 'AiReviewTest'],
    'comment-visibility': ['Normal ticket-scoped comment preview, confirmed returned visibility and truthful restricted/unknown outcomes without reposting', 'actions-investigations.spec.js', 'WorkspaceTest'],
    'assistant': ['Typed technical intake with scoped tool approvals; contextual saved tasks, native/API selection, authenticated idempotent returns, revision history, explicit draft/filter loading and notifications', 'actions-investigations.spec.js', 'AiReviewTest'],
    'review-labels': ['Optional label filters and reviewed tag changes independent of status-led ownership; fresh previews, conflicts and unrelated-tag preservation', 'actions-investigations.spec.js', 'AiReviewTest'],
    'desk-confirmation': ['Modern guarded confirmation; Cancel first, keyboard trap, native close and rapid reopen, nested refresh and focus/scroll restoration; refuse changed/disabled/removed triggers and submit once only after consent', 'navigation.spec.js', 'actions-investigations.spec.js', 'workspace.spec.js', 'editor-intake.spec.js'],
    'alerts': ['Foreground declared failures; sign-in action only for authentication/session errors; guarded navigation, failed login, genuine expiry and explicit recovery without save/send replay', 'navigation.spec.js', 'editor-intake.spec.js', 'DashboardTest'],
    'proposal-conflict': ['Readable source differences, preserve proposed changes, explicit local source refresh without publication and uncertain retry protection', 'actions-investigations.spec.js', 'WorkspaceTest'],
    'desk': ['Contextual primary actions and inline notification scope with a global bell; history/report navigation; direct workspace navigation without a server URL round trip; preserved routes/recovery and shared AJAX feedback, independent reply/investigation notifications, review/dismiss and preserved outstanding work', 'navigation.spec.js', 'reminder.spec.js', 'actions-investigations.spec.js', 'visual.spec.js', 'WorkspaceTest'],
    'bulk-reminders': ['Per-recipient eligibility, collapsible copy controls, truthful manual confirmation and explicit guarded Gmail sends', 'workspace.spec.js', 'visual.spec.js', 'WorkspaceTest'],
    'standup': ['Fred/Yves/Stan/Vainqueur developer cohort; separate agent follow-ups and developer-only agenda/AI context; normal developer pickup, internal-review progression and healthy staging/testing updates are not anomalies; recent pickup restarts quiet eligibility; urgent priority yields to recent developer pickup, progress or replies; replies older than the latest status change are not current signals or mismatches. Status-led internal review only after more than five Monday–Friday working dates in the current status; unknown age excluded; nonurgent internal review also needs the selected quiet interval; Critical/Show-stopper unassigned tickets last across candidates, explicit selection and saved agendas; developer work and quiet assigned Examination variants; optional tag narrowing, exclude routine reporter testing; evidence-backed discussion signals, explicit unresolved-ticket exceptions, preserved ownership/decisions, defer/restore/carry-over and Teams agenda', 'workspace.spec.js', 'visual.spec.js', 'WorkspaceTest'],
    'actions': ['Shared selection, status-led optional metadata assessment, optional tag changes and exact reviewed publication', 'actions-investigations.spec.js', 'AiReviewTest'],
    'qa': ['Category-specific ticket/email/person results, shared search, one paginator and contextual initiation; saved email/document cases and typed intake; start or reopen investigations; shared held/examination filtering, new/continue purposes, exact batches and saved results', 'actions-investigations.spec.js', 'RefinementTest', 'WorkspaceTest'],
    'reviews': ['Local draft search, multi-state filtering and attention-first order; exact edit/review/publication and deletion guards', 'editor-intake.spec.js', 'DashboardTest'],
    'email': ['Cached sender/subject/body search and clear/reload; read-only source and separate linking tools; no mailbox writes', 'navigation.spec.js', 'WorkspaceTest'],
    'ticket-selection': ['Shared current-filter checkboxes, select up to five or current page, accurate counts and explicit investigation/manual/reminder preparation', 'actions-investigations.spec.js', 'workspace.spec.js', 'RefinementTest'],
    'bulk-investigations': ['Purpose/model/new-or-continue choices, saved batch identity after reload, no duplicate notes or active runs and exact local result links', 'actions-investigations.spec.js', 'RefinementTest'],
    'settings': ['In-page connection/health/model/workspace/tag navigation, contextual help, encrypted configuration, model compatibility and explicit opt-in', 'actions-investigations.spec.js', 'DashboardTest', 'AiReviewTest'],
    'search-filters': ['Field-specific choices, pending/failed loading and explicit retry, OR/AND/exclusion/range rules, chip removal, visible Save filter access to persistent saved searches, pagination/selection invalidation and explicit waiting-ticket inclusion', 'workspace.spec.js', 'RefinementTest', 'DashboardTest'],
    'ticket-detail': ['Continuous source description, attachments then conversation; real workspace routes and history, discussion brief and saved reassessment, genuine-edit recovery, role-specific personal reminders with explicit save, private work, tag/field guidance, exact draft previews, no-op/duplicate guards and reviewed drafts', 'workspace.spec.js', 'visual.spec.js', 'actions-investigations.spec.js', 'DashboardTest'],
    'investigation-feedback': ['Short routine replies and last-resort reporter questions, truthful hold date, recovered status selection, exact reply/status/tag preview and finish-only recovery without duplicate comments', 'actions-investigations.spec.js', 'WorkspaceTest'],
    'ticket-files': ['Group same-name/type/size previews, retain all source-file links, retain inline description evidence plus complete attachment strip and open authenticated evidence', 'workspace.spec.js', 'visual.spec.js', 'DashboardTest'],
    'email-reminder': ['Retain message and dates; saving/copying remains unsent; verify before explicit sending', 'reminder.spec.js', 'editor-intake.spec.js', 'WorkspaceTest'],
    'personal-reminder': ['Save independent topics and genuine edits; linked contact reminders avoid duplicate ticket drafts; copy manual contact, schedule intervals, record replies, postpone, complete/reopen and prepare a local ticket draft without publication', 'reminder.spec.js', 'WorkspaceTest', 'RecoveryTest'],
    'personal-reminders': ['Search and paginate personal follow-ups; filter due/waiting/replied/completed and reporter/developer purposes; open exact resource routes', 'reminder.spec.js', 'WorkspaceTest'],
    'recovery': ['Smooth close/save with no routine native prompt; restore whitelisted edits after reopen/refresh, block on storage failure and never replay sending or approvals', 'editor-intake.spec.js', 'workspace.spec.js', 'DashboardTest', 'RefinementTest'],
    'reminder-bell': ['Unread version badge decrements on opening; due/source changes notify again; versioned chimes avoid repeated playback, browser mute persists, keyboard/audio-denial controls stay accessible and all unread identities remain available beyond visible rows', 'navigation.spec.js', 'reminder.spec.js', 'visual.spec.js', 'WorkspaceTest', 'AiReviewTest'],
    'reminders': ['Audience/search aligned counts; future checks remain separate from received replies and other changes; explicit reply review and idempotent follow-up completion/history/activity keep YouTrack unchanged', 'navigation.spec.js', 'editor-intake.spec.js', 'WorkspaceTest'],
    'new-request': ['Preserve attribution, split and save local drafts; explicitly discard only the unsaved request/recovery after confirmation', 'editor-intake.spec.js', 'visual.spec.js', 'DashboardTest', 'WorkspaceTest'],
    'reviews': ['Review exact drafts, duplicates/conflicts and uncertain outcomes; confirm local deletion from list/detail, preserve source/history and other unsaved work', 'editor-intake.spec.js', 'visual.spec.js', 'DashboardTest', 'WorkspaceTest', 'AiReviewTest'],
    'tickets': ['Filtered status pipeline counts and owner gaps, stage changes with preserved live matches and selection/page reset, direct next-step tabs and useful empty-list recovery', 'workspace.spec.js', 'visual.spec.js', 'DashboardTest', 'RefinementTest'],
    'shortcuts': ['Bounded cross-screen cached ID/title search, exact-ID ranking, copyable IDs, title/keyboard opening and Back restoration, repeated/empty/cleared results, plus pin/reorder/dismiss of relevant contextual commands', 'workspace.spec.js', 'visual.spec.js', 'DashboardTest', 'RefinementTest'],
    'daily-journal': ['Save owner activity and factual daily reviews; preserve historical coverage', 'workspace.spec.js', 'RefinementTest'],
    'agent-panel': ['Progress, scoped questions, approval, cancellation and separate saved findings', 'actions-investigations.spec.js', 'RefinementTest', 'tests/Companion/test_protocol.py'],
    'markdown-editor': ['Format and synchronize visual content without erasing unrelated updates', 'editor-intake.spec.js', 'reminder.spec.js', 'tests/Unit/editor.test.js'],
    'select': ['Search complete punctuated labels, select matching/clear multi-values, retain scalar target contracts, keyboard-select and synchronize without dirtying initialization', 'workspace.spec.js', 'actions-investigations.spec.js', 'DashboardTest'],
    'copy-text': ['Click/Enter/Space copies visually unchanged metadata, with top-layer feedback and no added icons', 'workspace.spec.js', 'visual.spec.js'],
    'desk-media': ['Nested full-size image dialog, fit/actual size, download, Escape, keyboard containment, rapid close/reopen, blocked background shortcut, focus return and foreground clipboard feedback', 'workspace.spec.js', 'visual.spec.js'],
    'copy-field': ['Copy complete content with visible success or actionable fallback', 'editor-intake.spec.js', 'DashboardTest'],
    'info': ['Open and dismiss a colored keyboard-accessible explanation', 'navigation.spec.js'],
};
const controls = [];
function visit(directory) {
    for (const item of readdirSync(directory, {withFileTypes:true})) {
        const path=join(directory,item.name);
        if (item.isDirectory()) { visit(path); continue; }
        if (!path.endsWith('.blade.php')) continue;
        const source=readFileSync(path,'utf8');
        const key=Object.keys(contracts).find(key=>item.name===`${key}.blade.php`);
        const [expected,...scenarios]=contracts[key] || ['Local navigation, validated input or explicit documented action', 'navigation.spec.js', 'visual.spec.js', 'DashboardTest', 'WorkspaceTest'];
        for (const match of source.matchAll(/<(button|a|input|textarea|select|summary|form|span)\b[\s\S]*?>/g)) {
            const tag=match[0];
            if (match[1] === 'span' && !tag.includes('role="button"')) continue;
            controls.push({file:path,line:source.slice(0,match.index).split('\n').length,element:match[1],definition:tag,expected,scenarios});
        }
    }
}
visit('resources/views');
writeFileSync('docs/control-inventory.json',JSON.stringify({scope:'Source control definitions, including conditional states and shared components. Scenario mappings identify the owning tests; they do not claim every value or browser combination is exhaustive.',controls},null,2)+'\n');
