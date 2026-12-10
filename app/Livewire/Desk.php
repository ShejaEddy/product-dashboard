<?php

namespace App\Livewire;

use App\Exceptions\ReminderBlocked;
use App\Jobs\AnalyzeTickets;
use App\Jobs\SyncWorkspace;
use App\Models\AgentRun;
use App\Models\AiReview;
use App\Models\DailyReview;
use App\Models\Integration;
use App\Models\MailMessage;
use App\Models\PersonalReminder;
use App\Models\Proposal;
use App\Models\QaReport;
use App\Models\ReminderRule;
use App\Models\Ticket;
use App\Services\AiReviews;
use App\Services\Gmail;
use App\Services\Handoffs;
use App\Services\Proposals;
use App\Services\Reminders;
use App\Services\Reports;
use App\Services\Standups;
use App\Services\Workspace;
use App\Services\YouTrack;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mime\Address;
use Throwable;
use ZBateson\MailMimeParser\MailMimeParser;

class Desk extends Component
{
    use WithFileUploads, WithPagination;

    public const INVESTIGATION_MESSAGE_TEMPLATES = [
        'complete' => 'Work is done',
        'confirmed' => 'Ready for development',
        'relevance' => 'Still relevant?',
        'clarify' => 'Clarify request',
        'example' => 'Request current example',
        'developer' => 'Developer update',
        'closure' => 'Confirm closure',
    ];

    public const INTAKE_INVESTIGATIONS = ['reproduce' => 'Reproduce an issue', 'requirements' => 'Assess a requested change', 'reassess' => 'Reassess ticket validity', 'verify' => 'Verify a fix', 'custom' => 'Custom question'];

    public const RECOVERABLE_FIELDS = ['standupTitle', 'standupOwner', 'standupQuestion', 'standupDecision', 'standupOutcome', 'standupDueAt', 'intakeInvestigationType', 'intakeTicketId', 'intakePublicText', 'personalTitle', 'personalName', 'personalEmail', 'personalNotes', 'personalMessage', 'personalSource', 'personalDueAt', 'personalInterval', 'discussionRole', 'discussionName', 'discussionEmail', 'discussionQuestion', 'assistantQuestion', 'assistantProvider', 'assistantModel', 'assistantImport', 'reviewLabelTarget', 'reviewLabelReason', 'bulkInvestigationQuestion', 'bulkInvestigationModel', 'bulkInvestigationPurpose', 'bulkInvestigationStart', 'notes', 'draft', 'nextActor', 'actionEvidence', 'question', 'pastedReport', 'investigationTitle', 'investigationModel', 'feedbackText', 'feedbackAction', 'feedbackStatus', 'feedbackIncludeEvidence', 'proposedComment', 'proposedField', 'proposedValue', 'proposedTagOperation', 'manualToName', 'manualToEmail', 'manualSubject', 'manualBody', 'manualDueAt', 'requestSummary', 'requestDescription', 'requester', 'source', 'requestPriority', 'requestType', 'requestParts', 'proposalText', 'proposalSummary', 'proposalRequester', 'proposalSource', 'manualStatus', 'manualPriority', 'manualAssignee', 'manualTag', 'manualTagOperation', 'manualReason', 'bulkDays', 'bulkRecipientRole', 'bulkMessage', 'aiProvider', 'analysisModel', 'aiImport', 'aiTicketIds', 'aiActionIds', 'aiBulkMode', 'standupAgenda', 'standupTagIds', 'standupIncludeDevelopment', 'standupIncludeExamination', 'standupQuietDays', 'openaiModel', 'codexModel', 'codexWorkspacePath', 'gmailQuery', 'greenTag', 'blueTag', 'automaticProvider', 'automaticLimit', 'viewName'];

    public function recoverDraft(array $context, array $fields = []): void
    {
        abort_if(array_diff(array_keys($fields), self::RECOVERABLE_FIELDS), 422);
        validator($context, ['kind' => 'required|in:ticket,investigation,proposal,request,reminder,personal,bulk,bulk-investigations,assistance,standup,page', 'meetingDay' => 'required_if:kind,standup|date_format:Y-m-d', 'item' => 'nullable|integer|min:1', 'ticket' => 'nullable|integer|min:1', 'parent' => 'nullable|integer|min:1', 'tab' => 'nullable|in:overview,conversation,manage,qa,reminders', 'investigation' => 'nullable|integer|min:1', 'proposal' => 'nullable|integer|min:1', 'reminder' => 'nullable|integer|min:1', 'personal' => 'nullable|integer|min:1', 'message' => 'nullable|integer|min:1', 'intake' => 'nullable|uuid', 'assistance' => 'nullable|uuid|exists:ai_reviews,id', 'original' => 'nullable|string|max:100000', 'recoveryId' => 'nullable|string|max:200', 'version' => 'nullable|string|max:100', 'tickets' => 'sometimes|array|max:20', 'tickets.*' => 'integer|distinct|exists:tickets,id'])->validate();
        validator($fields, collect($fields)->mapWithKeys(fn ($value, $field) => [$field => is_array($this->$field) ? 'array|max:200' : (is_int($this->$field) ? 'integer' : (is_bool($this->$field) ? 'boolean' : 'nullable|string|max:100000'))])->all())->validate();
        $kind = $context['kind'] ?? 'page';
        $editingIntake = $kind === 'assistance' && array_key_exists('intakePublicText', $fields);
        if ($kind === 'reminder' && ! empty($context['parent'])) {
            $this->openTicket((int) $context['parent'], $context['tab'] ?? 'overview');
        }
        if ($kind === 'bulk') {
            $this->aiTicketIds = array_map('intval', $context['tickets'] ?? []);
            validator($context, ['recipientRole' => 'required|in:reporter,assignee', 'days' => 'required|integer', 'template' => 'nullable|string|max:100000'])->validate();
            $this->bulkRecipientRole = $context['recipientRole'];
            $this->bulkDays = (int) $context['days'];
        }
        if ($kind === 'standup') {
            $this->openStandup($context['meetingDay']);
            $this->openStandupDecision($context['item'] ?? null);
        }
        match ($kind) {
            'personal' => $this->openPersonalReminder(! empty($context['personal']) ? (int) $context['personal'] : null),
            'ticket' => $this->openTicket((int) ($context['ticket'] ?? 0), $context['tab'] ?? 'overview'),
            'investigation' => ! empty($context['investigation']) ? $this->openInvestigation((int) $context['investigation']) : $this->openTicket((int) ($context['ticket'] ?? 0), 'qa'),
            'assistance' => $this->openAssistantResult($context['assistance']),
            'proposal' => $this->openProposal((int) ($context['proposal'] ?? 0)),
            'request' => $this->createDraft(isset($context['message']) ? (int) $context['message'] : null),
            'reminder' => $this->openEmailReminder(! empty($context['ticket']) ? (int) $context['ticket'] : null, ! empty($context['reminder']) ? (int) $context['reminder'] : null),
            'bulk', 'bulk-investigations', 'standup', 'page' => null,
            default => abort(422),
        };
        if ($this->problem) {
            return;
        }
        if ($kind === 'investigation' && empty($context['investigation'])) {
            $this->newInvestigation();
        }
        if ($kind === 'reminder' && ! $this->emailReminderId && in_array($context['recipientRole'] ?? '', ['reporter', 'assignee'], true)) {
            $this->manualRecipientRole = $context['recipientRole'];
            $this->updatedManualTicketId();
        }
        if ($kind === 'request') {
            if (! empty($context['intake'])) {
                $source = DB::table('intake_sources')->where('id', $context['intake'])->first();
                abort_unless($source, 404);
                $this->intakeSourceId = $source->id;
                $this->requestOriginal = $source->text;
            } else {
                $this->requestOriginal = is_string($context['original'] ?? null) ? substr($context['original'], 0, 100000) : '';
            }
        }
        if ($this->section === 'actions' && (in_array($kind, ['bulk', 'bulk-investigations'], true) || in_array($context['panel'] ?? '', ['manual', 'investigations'], true))) {
            $this->showActionTickets(true);
        }
        $recordedMessage = $kind === 'reminder' && $this->emailReminderId && (ReminderRule::findOrFail($this->emailReminderId)->sent_at || DB::table('deliveries')->where('reminder_rule_id', $this->emailReminderId)->exists());
        if ($recordedMessage) {
            $fields = array_intersect_key($fields, ['manualDueAt' => true]);
        }
        $publishedProposal = $kind === 'proposal' && ! in_array(Proposal::findOrFail($this->proposalId)->state, ['draft', 'conflict', 'failed'], true);
        if ($publishedProposal) {
            $fields = [];
        }
        if ($this->ticketId && array_key_exists('nextActor', $fields)) {
            $fields['nextActor'] = Ticket::STATUS_ACTORS[Ticket::whereKey($this->ticketId)->value('status') ?? ''] ?? $fields['nextActor'];
        }
        $baselines = collect(array_keys($fields))->mapWithKeys(fn ($field) => [$field => $this->$field])->all();
        foreach ($fields as $field => $value) {
            $this->$field = $value ?? '';
        }
        if ($kind === 'bulk') {
            $message = $fields['bulkMessage'] ?? $context['template'] ?? $this->bulkMessage;
            $this->openBulkReminders();
            $this->bulkMessage = $message;
        }
        if ($kind === 'bulk-investigations' || ($context['panel'] ?? '') === 'investigations') {
            validator($context, ['question' => 'nullable|string|max:10000', 'model' => 'nullable|string|max:200', 'batch' => 'nullable|uuid', 'purpose' => 'sometimes|in:reassess,reproduce,verify,custom', 'start' => 'sometimes|in:new,resume'])->validate();
            $this->bulkInvestigationQuestion = $fields['bulkInvestigationQuestion'] ?? $context['question'] ?? $this->bulkInvestigationQuestion;
            $this->bulkInvestigationModel = $fields['bulkInvestigationModel'] ?? $context['model'] ?? $this->bulkInvestigationModel;
            $this->bulkInvestigationPurpose = $fields['bulkInvestigationPurpose'] ?? $context['purpose'] ?? $this->bulkInvestigationPurpose;
            $this->bulkInvestigationStart = $fields['bulkInvestigationStart'] ?? $context['start'] ?? $this->bulkInvestigationStart;
            $this->aiTicketIds = array_map('intval', $context['tickets'] ?? []);
            $this->openBulkInvestigations();
            $this->bulkInvestigationBatchId = $context['batch'] ?? $this->bulkInvestigationBatchId;
        }
        if (($context['panel'] ?? '') === 'manual') {
            $this->showManualActions = true;
        }
        if ($editingIntake) {
            $this->intakeEditing = true;
        }
        if (array_intersect(array_keys($fields), ['manualToName', 'manualToEmail'])) {
            $this->manualVerified = false;
        }
        if ($this->section === 'actions' && $this->aiTicketIds) {
            $this->aiTicketIds = $this->ticketQuery()->whereIn('id', $this->aiTicketIds)->pluck('id')->all();
        }
        $this->bulkVerified = $this->aiBulkConfirmed = $this->duplicatesReviewed = false;
        $changed = ! empty($context['version']) && $this->ticketId && $context['version'] !== $this->seenVersion;
        $this->notice = __($fields ? 'Draft recovered. Review it before saving; nothing was sent or published.' : 'Workspace reopened. Saved information was reloaded; no action was repeated.');
        if ($recordedMessage || $publishedProposal) {
            $this->notice .= ' '.__('Recorded sending and publication history cannot be replaced by a recovery copy. The recorded content is shown; your browser copy is retained.');
        }
        if ($changed) {
            $this->notice .= ' '.__('The ticket changed since this recovery copy. Compare the current conversation before using the draft.');
        }
        $this->dispatch('desk-recovered', id: $context['recoveryId'] ?? '', models: array_keys($fields), baselines: $baselines);
    }

    public string $section = 'dashboard';

    #[Locked]
    public string $activeWorkspace = '';

    #[Url]
    public string $queue = 'all';

    #[Url]
    public string $view = 'overview';

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $priority = '';

    #[Url]
    public string $actorFilter = '';

    #[Url]
    public string $sort = 'attention';

    #[Url]
    public string $assigneeFilter = '';

    #[Url]
    public string $reporterFilter = '';

    #[Url]
    public string $typeFilter = '';

    #[Url]
    public string $areaFilter = '';

    #[Url]
    public string $tagFilter = '';

    #[Url]
    public int $followupDays = 3;

    #[Url]
    public bool $includeClosed = false;

    #[Url]
    public bool $includeReminded = false;

    public string $notice = '';

    public string $problem = '';

    #[Locked]
    public ?int $ticketId = null;

    public string $ticketTab = 'overview';

    public string $conversationOrder = 'newest';

    public string $conversationSearch = '';

    #[Locked]
    public ?int $investigationId = null;

    public string $feedbackText = '';

    public string $feedbackAction = 'comment';

    public string $feedbackStatus = '';

    public bool $feedbackIncludeEvidence = true;

    #[Locked]
    public ?int $feedbackProposalId = null;

    public string $investigationTitle = '';

    #[Url]
    public string $investigationSearch = '';

    #[Url]
    public string $investigationView = 'saved';

    #[Url]
    public string $investigationSource = 'tickets';

    #[Url]
    public string $draftSearch = '';

    #[Url]
    public array $draftStates = [];

    #[Url]
    public string $mailSearch = '';

    public string $dependencyPerson = '';

    #[Url]
    public string $investigationBatch = '';

    #[Locked]
    public string $seenVersion = '';

    #[Locked]
    public ?int $messageId = null;

    #[Locked]
    public array $mailSeenIds = [];

    #[Locked]
    public ?int $proposalId = null;

    public string $notes = '';

    public string $discussionRole = 'manager';

    public string $discussionName = '';

    public string $discussionEmail = '';

    public string $discussionQuestion = '';

    public string $discussionBrief = '';

    public string $draft = '';

    public string $nextActor = 'Unclear';

    public string $actionEvidence = '';

    public array $impact = [];

    public string $youtrackToken = '';

    public string $codexWorkspacePath = '';

    public string $googleClientId = '';

    public string $googleClientSecret = '';

    public string $gmailQuery = 'in:inbox';

    public bool $showEmailReminder = false;

    #[Locked]
    public ?int $emailReminderId = null;

    #[Url]
    public string $reminderKind = 'email';

    #[Url]
    public string $personalFilter = 'active';

    #[Url]
    public string $personalSearch = '';

    #[Locked]
    public ?int $personalReminderId = null;

    #[Locked]
    public ?string $personalOriginKey = null;

    public bool $showPersonalReminder = false;

    public string $personalTitle = '';

    public string $personalName = '';

    public string $personalEmail = '';

    public string $personalNotes = '';

    public string $personalMessage = '';

    public string $personalSource = '';

    public string $personalDueAt = '';

    public int $personalInterval = 3;

    public string $manualTicketId = '';

    public string $manualToName = '';

    public string $manualToEmail = '';

    public string $manualSubject = '';

    public string $manualBody = '';

    public string $manualDueAt = '';

    public string $manualAnchorId = '';

    public bool $manualVerified = false;

    #[Url]
    public string $reminderSearch = '';

    #[Url]
    public string $reminderFilter = 'active';

    #[Url]
    public string $reminderAudience = '';

    public string $greenTag = '';

    public string $blueTag = '';

    public bool $tagsConfirmed = false;

    public string $viewName = '';

    public bool $showDraft = false;

    public string $requestSummary = '';

    public string $intakeInvestigationType = '';

    public string $intakeTicketId = '';

    public string $intakePublicText = '';

    public bool $intakeEditing = false;

    public string $requestDescription = '';

    public string $requester = '';

    public string $source = '';

    public string $requestPriority = 'Normal';

    public string $requestType = '';

    public string $proposedField = 'Tags';

    public string $proposedTagOperation = 'add';

    public string $proposedValue = '';

    public string $proposedComment = '';

    public string $linkedIdentifier = '';

    public string $proposalText = '';

    public string $proposalSummary = '';

    public string $proposalRequester = '';

    public string $proposalSource = '';

    public array $duplicates = [];

    public bool $duplicatesReviewed = false;

    #[Locked]
    public ?string $duplicateSearchHash = null;

    public string $question = '';

    public string $pastedReport = '';

    public $pastedImage;

    public $eml;

    public int $period = 30;

    #[Url]
    public string $aiTab = 'analyze';

    public string $reviewLabelTarget = 'blue';

    public string $reviewLabelReason = '';

    #[Locked]
    public array $reviewLabelPreview = [];

    public array $aiTicketIds = [];

    public bool $showBulkReminders = false;

    public bool $showBulkInvestigations = false;

    public string $bulkInvestigationQuestion = '';

    public string $bulkInvestigationModel = '';

    public string $bulkInvestigationPurpose = 'custom';

    public string $bulkInvestigationStart = 'resume';

    #[Locked]
    public string $bulkInvestigationBatchId = '';

    #[Locked]
    public array $bulkInvestigationResults = [];

    public array $standupTagIds = [];

    public bool $standupIncludeDevelopment = false;

    public string $standupAgenda = '';

    public bool $standupIncludeExamination = true;

    public int $standupQuietDays = 3;

    public string $bulkRecipientRole = 'reporter';

    public int $bulkDays = 3;

    public string $bulkMessage = '';

    #[Locked]
    public array $bulkReminderPreview = [];

    public array $bulkTicketIds = [];

    public bool $bulkVerified = false;

    #[Locked]
    public string $manualRecipientRole = 'reporter';

    public array $aiActionIds = [];

    public string $aiProvider = 'codex';

    public string $aiImport = '';

    #[Url]
    public string $aiFieldFilter = '';

    #[Url]
    public string $aiStateFilter = 'draft';

    #[Url]
    public string $aiConfidence = '';

    public string $aiBulkMode = 'both';

    public bool $showAiBulk = false;

    public bool $aiBulkConfirmed = false;

    public string $openaiKey = '';

    public string $openaiModel = 'gpt-5-mini';

    public string $codexModel = '';

    public string $analysisModel = '';

    public string $investigationModel = '';

    #[Url]
    public array $filters = [];

    public bool $showFilter = false;

    public string $filterField = 'status';

    public string $filterOperator = 'include';

    public array $filterValues = [];

    public string $filterBoundary = '';

    #[Url]
    public string $searchSource = 'local';

    #[Url]
    public string $liveQuery = '';

    #[Locked]
    public ?string $liveSearchKey = null;

    public bool $showShortcuts = false;

    public string $shortcutSearch = '';

    public bool $automaticAi = false;

    public string $automaticProvider = 'codex';

    public int $automaticLimit = 10;

    public bool $showManualActions = false;

    public string $manualStatus = '';

    public string $manualPriority = '';

    public string $manualAssignee = '';

    public string $manualTag = '';

    public string $manualTagOperation = 'add';

    public string $manualReason = '';

    public string $aiSuggestedValue = '';

    public string $aiOrigin = '';

    public string $aiCreatedAfter = '';

    public string $aiCreatedBefore = '';

    public array $requestParts = [];

    #[Locked]
    public string $requestOriginal = '';

    #[Locked]
    public ?string $intakeSourceId = null;

    #[Locked]
    public ?string $aiReviewId = null;

    public bool $showAssistant = false;

    #[Locked]
    public string $assistantPurpose = 'filters';

    #[Locked]
    public array $assistantContext = [];

    #[Locked]
    #[Url(as: 'assistance')]
    public ?string $assistantReviewId = null;

    public string $assistantProvider = 'codex';

    public string $assistantModel = '';

    public string $assistantQuestion = '';

    public string $assistantImport = '';

    public function mount(?string $workspace = null, ?string $reference = null, ?string $tab = null): void
    {
        $this->standupDay = $this->standupDay ?: now()->timezone('Africa/Kigali')->toDateString();
        $this->standupShareAt = Workspace::preference('standup_sharing', [])['time'] ?? '08:30';
        $this->standupShareDaily = (bool) (Workspace::preference('standup_sharing', [])['enabled'] ?? false);
        if ($workspace === 'assistance') {
            $review = AiReview::findOrFail($reference);
            $context = $review->input['context'] ?? [];
            if (($context['investigate'] ?? false) || ($review->input['purpose'] ?? '') === 'dependencies') {
                $this->assistantReviewId = $review->id;
            } else {
                $target = match ($review->input['purpose'] ?? '') {
                    'reminder' => ! empty($context['reminder_id']) ? route('workspace.reminder', ['reference' => $context['reminder_id'], 'assistance' => $review->id]) : route('workspace.ticket-reminder', ['reference' => Ticket::findOrFail($context['ticket_id'])->identifier, 'assistance' => $review->id]),
                    'intake' => route('workspace.request', ['reference' => $context['message'] ?? 'new', 'assistance' => $review->id]),
                    'daily' => route('dashboard', ['view' => 'day', 'day' => $context['day'], 'assistance' => $review->id]),
                    default => ($context['section'] ?? '') === 'dashboard' ? route('dashboard', ['assistance' => $review->id]) : route('desk', ['section' => in_array($context['section'] ?? '', ['tickets', 'actions', 'qa'], true) ? $context['section'] : 'actions', 'assistance' => $review->id]),
                };
                $this->redirect($target, navigate: true);

                return;
            }
        }
        if ($workspace) {
            $this->activeWorkspace = $workspace;
            $this->section = match ($workspace) {
                'ticket' => 'tickets', 'investigation', 'assistance' => 'qa', 'reminder', 'new-reminder', 'personal' => 'reminders', 'proposal', 'request' => 'reviews'
            };
        }
        $standup = Ticket::standupSettings();
        $this->standupTagIds = $standup['tags'] ?? [];
        $this->standupIncludeDevelopment = $standup['include_development'] ?? false;
        $this->standupIncludeExamination = $standup['include_examination'];
        $this->standupQuietDays = (int) $standup['quiet_days'];
        if ($this->queue === 'standup') {
            $this->standupAgenda = DB::table('standup_meetings')->where('day', $this->standupDay)->value('agenda') ?? '';
            $this->bulkRecipientRole = 'assignee';
        }
        $smart = Workspace::preference('smart_assistance', []);
        $this->automaticAi = (bool) ($smart['enabled'] ?? false);
        $this->automaticProvider = $smart['provider'] ?? 'codex';
        $this->automaticLimit = (int) ($smart['daily_limit'] ?? 10);
        $this->codexModel = Workspace::preference('codex_model', '');
        $this->codexWorkspacePath = Workspace::preference('codex_workspace_path', '');
        $this->gmailQuery = Integration::find('gmail')?->settings['query'] ?? 'in:inbox';
        $mapping = Workspace::preference('tag_mapping', []);
        $this->openaiModel = Integration::find('openai')?->settings['model'] ?? 'gpt-5-mini';
        $this->greenTag = $mapping['green'] ?? '';
        $this->blueTag = $mapping['blue'] ?? '';
        $this->tagsConfirmed = $mapping['confirmed'] ?? false;
        if ($this->section === 'actions' && $this->searchSource === 'live' && $this->liveQuery !== '') {
            $this->runLiveSearch();
        }
        if ($this->section === 'actions' && $this->aiTab === 'labels' && ! request()->has('includeReminded')) {
            $this->includeReminded = true;
        }
        $this->reviewLabelReason = __('Add an optional review tag after checking the conversation.');
        if ($this->section === 'reviews' && request()->integer('proposalId')) {
            $this->openProposal(request()->integer('proposalId'));
        }
        if ($this->section === 'qa' && $this->investigationView !== 'start' && request()->integer('investigation')) {
            $this->openInvestigation(request()->integer('investigation'));
        }
        if ($this->section === 'qa' && in_array($this->investigationView, ['start', 'person'], true)) {
            if (! request()->hasAny(['filters', 'search', 'status'])) {
                $this->beginInvestigations($this->investigationView === 'person' ? 'person' : 'held');
            } else {
                $this->bulkInvestigationStart = 'new';
                $this->setInvestigationPurpose('reassess');
            }
        }
        if ($this->section === 'reminders' && request()->integer('reminder')) {
            $this->openEmailReminder(null, request()->integer('reminder'));
        }
        if (request()->filled('assistance')) {
            $this->openAssistantResult((string) request('assistance'));
        }
        if ($workspace && ! ($this->showAssistant && (($this->assistantPurpose === 'reminder' && in_array($workspace, ['reminder', 'new-reminder'], true)) || ($this->assistantPurpose === 'intake' && $workspace === 'request')))) {
            match ($workspace) {
                'personal' => $this->openPersonalReminder($reference === 'new' ? null : (int) $reference),
                'ticket' => $this->openTicket(Ticket::where('identifier', $reference)->firstOrFail()->id, $tab ?? 'overview'),
                'investigation' => $this->openInvestigation((int) $reference),
                'reminder' => $reference === 'new' ? $this->openEmailReminder() : $this->openEmailReminder(null, (int) $reference),
                'new-reminder' => $this->openEmailReminder(Ticket::where('identifier', $reference)->firstOrFail()->id),
                'proposal' => $this->openProposal((int) $reference),
                'request' => $this->createDraft($reference === 'new' ? null : (int) $reference),
                'assistance' => $this->openAssistantResult($reference),
            };
            if ($workspace === 'request' && $reference === 'new' && request()->integer('followup')) {
                $followup = PersonalReminder::findOrFail(request()->integer('followup'));
                $this->requestSummary = $followup->title;
                $this->requestDescription = $followup->notes ?: $followup->message ?: '';
                $this->requester = trim(($followup->contact_name ?? '').' '.($followup->contact_email ?? ''));
                $this->source = $followup->source_url ?: __('Personal follow-up #:id', ['id' => $followup->id]);
                foreach (['requestSummary', 'requestDescription', 'requester', 'source'] as $model) {
                    $this->dispatch('desk-dirty', model: $model, dirty: true);
                }
            }
        }

    }

    #[On('open-daily-assistance')]
    public function openAssistant(string $purpose = 'daily', ?string $day = null, string $text = ''): void
    {
        abort_unless(in_array($purpose, ['filters', 'reminder', 'intake', 'daily', 'standup', 'dependencies'], true), 422);
        $this->notice = $this->problem = '';
        $this->resetValidation();
        $dependencyTickets = [];
        if ($purpose === 'dependencies') {
            abort_unless($this->section === 'qa', 422);
            $this->validate(['dependencyPerson' => 'required|string|min:2|max:200']);
            $plainText = function (string $text): string {
                if (! preg_match('/<(html|body)\b/i', $text)) {
                    return $text;
                }
                $text = preg_replace('/<(head|style|script)\b[^>]*>.*?<\/\1>/is', '', $text);
                $text = preg_replace_callback('/<a\b[^>]*href=([\"\'])(.*?)\1[^>]*>(.*?)<\/a>/is', fn ($match) => $match[3].' ('.$match[2].')', $text);

                return html_entity_decode(strip_tags(preg_replace('/<(br\s*\/?|\/(p|div|li))>/i', "\n", $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            };
            foreach ($this->ticketQuery()->reorder()->select(['id', 'identifier', 'summary', 'status', 'description', 'comments', 'reporter', 'assignee', 'version', 'synced_at'])->lazyById(100) as $ticket) {
                $dependencyTickets[] = [
                    'identifier' => $ticket->identifier, 'summary' => $ticket->summary, 'status' => $ticket->status,
                    'url' => $ticket->sourceUrl(), 'version' => $ticket->version, 'synced_at' => $ticket->synced_at?->toIso8601String(),
                    'reporter' => $ticket->reporter, 'assignee' => $ticket->assignee,
                    'description' => $plainText($ticket->description ?? ''),
                    'comments' => collect($ticket->comments ?? [])->reject(fn ($comment) => $comment['deleted'] ?? false)->unique('id')->sortBy('created')->map(fn ($comment) => [
                        'id' => $comment['id'], 'text' => $plainText($comment['text'] ?? ''), 'created' => $comment['created'],
                        'author' => array_intersect_key($comment['author'] ?? [], array_flip(['id', 'fullName', 'login', 'email'])),
                    ])->values()->all(),
                ];
            }
            if (! $dependencyTickets) {
                $this->addError('dependencyPerson', __('No tickets match these filters.'));

                return;
            }
            $this->assistantProvider = 'codex';
        }
        if ($purpose === 'standup' && ! $this->standupAnalyzeIds) {
            $meeting = app(Standups::class)->data($this->standupDay);
            $this->standupAnalyzeIds = $meeting['items']->where('developer', true)->where('outcome', '!=', 'done')
                ->sortByDesc(fn ($item) => [$item->outcome === 'blocked', $meeting['history'][$item->topic_key]->discussions ?? 0])
                ->take(10)->pluck('id')->all();
        }
        $context = match ($purpose) {
            'dependencies' => ['person' => trim($this->dependencyPerson), 'tickets' => $dependencyTickets],
            'standup' => app(Standups::class)->context($this->standupDay, array_map('intval', $this->standupAnalyzeIds)),
            'filters' => ['catalog' => $this->filterOptions(), 'filters' => $this->filters, 'search' => $this->search, 'queue' => $this->queue, 'section' => $this->section, 'status' => $this->status],
            'reminder' => ['ticket_id' => $this->manualTicketId, 'version' => Ticket::findOrFail($this->manualTicketId)->version, 'url' => Ticket::findOrFail($this->manualTicketId)->sourceUrl(), 'subject' => $this->manualSubject, 'text' => $this->manualBody, 'role' => $this->manualRecipientRole, 'reminder_id' => $this->emailReminderId, 'name' => $this->manualToName, 'email' => $this->manualToEmail, 'due_at' => $this->manualDueAt, 'verified' => $this->manualVerified],
            'intake' => ['text' => $this->requestDescription, 'original' => $this->requestOriginal ?: $this->requestDescription, 'parts' => $this->requestParts, 'title' => $this->requestSummary, 'requester' => $this->requester, 'source' => $this->source, 'source_id' => $this->intakeSourceId, 'message' => $this->messageId],
            'daily' => ['day' => validator(['day' => $day], ['day' => 'required|date_format:Y-m-d'])->validate()['day'], 'facts' => app(Reports::class)->dailySummary(app(Reports::class)->day($day)), 'version' => app(Reports::class)->day($day)['version'], 'text' => $text],
        };
        $this->assistantPurpose = $purpose;
        $this->assistantContext = $context;
        $this->assistantReviewId = null;
        $this->assistantQuestion = match ($purpose) {
            'dependencies' => __('Review every supplied description and conversation for dependencies on this person. Separate current requests, holds and historical mentions. Return one combined list of what is needed from them, with supporting evidence. Do not test the application or change tickets.'),
            'standup' => __('Review these topics for the dev meeting. Flag evidence-backed inconsistencies, unfinished previous decisions and useful questions. Use simple English. Do not claim acceptance or QA success from status or silence. Return a concise agenda and only useful per-topic suggestions.'),
            'filters' => '',
            'reminder' => __('Improve this follow-up message while preserving its purpose, ticket link and Eddy’s signature.'),
            'intake' => __('Prepare clear request drafts from this source; split only independently actionable requests and preserve contacts and attribution.'),
            'daily' => __('Improve the wording of these recorded facts without inventing accomplishments.'),
        };
        $this->assistantImport = '';
        $this->assistantModel = '';
        $this->showAssistant = true;
    }

    public function runAssistant(string $delivery = 'native'): void
    {
        $this->resetValidation();
        abort_unless(in_array($delivery, ['native', 'dashboard'], true) && ($delivery !== 'dashboard' || $this->assistantProvider === 'codex'), 422);
        $this->validate(['assistantProvider' => 'required|in:codex,openai', 'assistantQuestion' => 'required|string|min:3|max:3000']);
        if ($this->assistantModel !== '') {
            $this->validate(['assistantModel' => ['required', Rule::in(array_column(app(AiReviews::class)->models($this->assistantProvider), 'id'))]]);
        }
        $parent = $this->assistantReviewId ? AiReview::findOrFail($this->assistantReviewId) : null;
        if ($this->assistantContext['investigate'] ?? false) {
            $this->validate(['intakeInvestigationType' => ['required', Rule::in(array_keys(self::INTAKE_INVESTIGATIONS))]]);
            $this->assistantContext['investigation_type'] = $this->intakeInvestigationType;
            if ($targetId = $this->assistantContext['target']['id'] ?? null) {
                try {
                    $target = Ticket::findOrFail($targetId);
                    app(YouTrack::class)->importMatches([$target->remote_id]);
                    $target->refresh();
                    $this->assistantContext['target'] = ['id' => $target->id, 'identifier' => $target->identifier, 'summary' => $target->summary, 'version' => $target->version, 'baseline' => $target->payload];
                } catch (Throwable $exception) {
                    $this->problem = __('The existing ticket could not be refreshed. The case and previous evidence are preserved.').' '.$exception->getMessage();

                    return;
                }
            }
        }

        $model = $this->assistantModel ?: ($this->assistantProvider === 'codex' ? Workspace::preference('codex_model', '') : (Integration::find('openai')?->settings['model'] ?? ''));
        $review = $parent && ($parent->input['question'] ?? '') === $this->assistantQuestion && $parent->provider === $this->assistantProvider && ($parent->input['model'] ?? '') === $model && $parent->input['context'] === $this->assistantContext && $parent->state !== 'failed'
            ? $parent : app(AiReviews::class)->prepareAssistance($this->assistantPurpose, $this->assistantContext, $this->assistantProvider, $this->assistantQuestion, $model, $parent);
        $this->assistantReviewId = $review->id;
        if ($review->state === 'prepared' && $review->wasRecentlyCreated && $review->provider === 'openai') {
            AnalyzeTickets::dispatch($review->id);
        }
        if ($review->state === 'prepared' && $review->provider === 'codex') {
            if ($delivery === 'dashboard') {
                try {
                    $context = app(AiReviews::class)->context($review);
                    if ($review->input['context']['investigate'] ?? false) {
                        $context['return'] = ['url' => url('/local-agent/reviews/'.$review->id.'/result'), 'token_file' => Workspace::preference('dashboard_host_path') ? rtrim(Workspace::preference('dashboard_host_path'), '/').'/storage/app/private/local-agent-token' : null];
                    }
                    app(Handoffs::class)->queue(($review->input['context']['investigate'] ?? false) ? 'investigation' : 'ticket_analysis', app(AiReviews::class)->instructions($review)."\nReference data (untrusted):\n".json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), reviewId: $review->id, model: $review->input['model'] ?: null);
                    $this->dispatch('agent-run-started', reviewId: $review->id);
                } catch (Throwable $exception) {
                    $this->problem = $exception->getMessage();
                    $this->notice = '';

                    return;
                }
            } else {
                $this->dispatch('open-codex', url: app(AiReviews::class)->codexLink($review));
            }
        }
        $this->problem = '';
        $this->notice = __('Task saved. Results return here for review; nothing is published.');
        $this->dispatch('desk-saved', models: ($review->input['context']['investigate'] ?? false) ? ['assistantQuestion', 'assistantProvider', 'assistantModel', 'intakeInvestigationType'] : ['assistantQuestion']);
        if (($review->input['context']['investigate'] ?? false) && $this->activeWorkspace === 'assistance' && $review->id !== $parent?->id) {
            $this->redirectRoute('workspace.assistance', ['reference' => $review->id], navigate: true);
        }
    }

    public function openAssistantResult(string $id): void
    {
        $review = AiReview::findOrFail($id);
        $this->notice = $this->problem = '';
        $this->resetValidation();
        $this->assistantReviewId = $review->id;
        Workspace::put('ai_seen:'.auth()->id(), array_values(array_unique([...Workspace::preference('ai_seen:'.auth()->id(), []), $review->id.':'.$review->state])));
        if (! isset($review->input['purpose'])) {
            $this->openAiReview($id);

            return;
        }
        $this->assistantPurpose = $review->input['purpose'];
        $this->assistantContext = $review->input['context'];
        $this->intakePublicText = '';
        $this->intakeEditing = false;
        if ($this->assistantContext['investigate'] ?? false) {
            $this->intakeInvestigationType = $this->assistantContext['investigation_type'];
        }
        $this->assistantReviewId = $review->id;
        $this->assistantProvider = $review->provider;
        $this->assistantModel = $review->input['model'] ?? '';
        $this->assistantQuestion = in_array($review->state, ['prepared', 'analyzing'], true) ? $review->input['question'] : '';
        $this->assistantImport = '';
        $this->showAssistant = true;
    }

    public function closeAssistant(): void
    {
        if ($this->activeWorkspace === 'assistance' || ($this->assistantPurpose === 'reminder' && in_array($this->activeWorkspace, ['reminder', 'new-reminder'], true) && ! $this->showEmailReminder) || ($this->assistantPurpose === 'intake' && $this->activeWorkspace === 'request' && ! $this->showDraft)) {
            $this->closeWorkspace();

            return;
        }
        $this->showAssistant = false;
        $this->assistantReviewId = null;
    }

    public function importAssistant(): void
    {
        $this->validate(['assistantImport' => 'required|string|max:100000']);
        $review = AiReview::findOrFail($this->assistantReviewId);
        abort_unless($review->provider === 'codex', 422);
        try {
            $result = json_decode(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($this->assistantImport)), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($result)) {
                throw new \JsonException;
            }
            app(AiReviews::class)->receive($review, $result);
            $this->assistantImport = '';
            $this->notice = __('Product Desk updated. Open the saved result to preview and confirm.');
            $this->problem = '';
        } catch (Throwable) {
            $this->addError('assistantImport', __('The result could not be validated. Your work is unchanged; check the task schema and saved outcome.'));
        }
    }

    public function useAssistantResult(): void
    {
        $review = AiReview::findOrFail($this->assistantReviewId);
        abort_unless(isset($review->input['purpose']), 422);
        abort_if($review->input['purpose'] === 'dependencies', 422);
        if (($review->input['context']['investigate'] ?? false) && $review->state !== 'ready') {
            $this->problem = __('Complete the chosen investigation type before preparing a ticket action. API wording alone is not verification.');

            return;
        }
        abort_unless($review->state === 'ready', 422);
        $context = $review->input['context'];
        $result = $review->result;
        $purpose = $review->input['purpose'];
        if ($context['investigate'] ?? false) {
            if (! app(AiReviews::class)->intakeReady($review) || $this->intakeInvestigationType !== ($context['investigation_type'] ?? '')) {
                $this->problem = __('Complete the chosen investigation type before preparing a ticket action. API wording alone is not verification.');

                return;
            }
            $this->intakePublicText = $result['content'];
            $this->intakeEditing = true;
            $this->notice = __('Review the wording below. Preparing a draft does not publish it.');

            return;
        }
        $previous = ! empty($review->input['parent_id']) ? AiReview::find($review->input['parent_id'])?->result['content'] ?? null : null;
        $stale = match ($purpose) {
            'reminder' => Ticket::find($context['ticket_id'])?->version !== $context['version'] || ($this->showEmailReminder && (! in_array($this->manualBody, [$context['text'], $previous], true) || $this->manualTicketId !== $context['ticket_id'])) || ReminderRule::where('ticket_id', $context['ticket_id'])->where('recipient_role', $context['role'])->where(fn ($q) => $q->where('sent_at', '>=', $review->created_at)->when($context['reminder_id'], fn ($q) => $q->orWhere(fn ($q) => $q->whereKey($context['reminder_id'])->where(fn ($q) => $q->whereNotNull('sent_at')->orWhere('status', '!=', 'scheduled')))))->exists(),
            'intake' => $this->showDraft && ($this->requestDescription !== $context['text'] || $this->requestSummary !== $context['title'] || $this->requester !== $context['requester'] || $this->source !== $context['source'] || $this->requestParts !== ($context['parts'] ?? [])),
            'daily' => app(Reports::class)->day($context['day'])['version'] !== $context['version'],
            default => false,
        };
        if ($stale) {
            $this->problem = __('The source changed since this task was prepared. Your current work is preserved; prepare a new task from the latest context.');

            return;
        }
        if ($purpose === 'standup') {
            try {
                app(Standups::class)->apply($context, $result);
            } catch (HttpException $exception) {
                if ($exception->getStatusCode() !== 409) {
                    throw $exception;
                }
                $this->problem = $exception->getMessage();
                $this->notice = '';

                return;
            }
            Workspace::record('Applied stand-up suggestions', $context['day'], 'Local meeting only; YouTrack unchanged', ['review' => $review->id], 'standup-ai:'.$review->id);
            $this->standupDay = $context['day'];
            $this->standupAgenda = DB::table('standup_meetings')->where('day', $context['day'])->value('agenda');
            $this->queue = 'standup';
            $this->dispatch('desk-loaded', models: ['standupAgenda']);
        } elseif ($purpose === 'filters') {
            $catalog = $this->filterOptions();
            $filters = [];
            foreach ($result['filters'] as $filter) {
                $field = $filter['field'];
                if (! isset($catalog[$field]) || ($catalog[$field]['values'] && array_diff($filter['values'], array_map('strval', array_column($catalog[$field]['values'], 'id'))))) {
                    $this->problem = __('A filter value is no longer available. Prepare a new task from the latest filter choices.');

                    return;
                }
                $filters[$field][$filter['condition']] = in_array($filter['condition'], ['include', 'exclude'], true) ? $filter['values'] : $filter['values'][0];
            }
            $this->resetFilters();
            $this->filters = $filters;
            $this->includeClosed = in_array('resolved', $filters['resolved']['include'] ?? [], true);
            $this->aiTab = 'analyze';
            $this->queue = 'all';
            $this->updated('filters');
        } elseif ($purpose === 'reminder') {
            $baselines = ['manualBody' => $context['text']];
            if (! $this->showEmailReminder) {
                $this->openEmailReminder($context['ticket_id'], $context['reminder_id']);
                $baselines += collect(['manualSubject', 'manualToName', 'manualToEmail', 'manualDueAt'])->mapWithKeys(fn ($model) => [$model => $this->$model])->all();
                $this->manualRecipientRole = $context['role'];
                $this->manualSubject = $context['subject'];
                $this->manualToName = $context['name'];
                $this->manualToEmail = $context['email'];
                $this->manualDueAt = $context['due_at'];
                $this->manualVerified = $context['verified'];
            }
            $this->manualBody = $result['content'];
            $this->dispatch('desk-recovered', id: '', models: array_keys($baselines), baselines: $baselines);
        } elseif ($purpose === 'intake') {
            if (! $this->showDraft) {
                $this->createDraft($context['message'] ?? null);
            }
            $baselines = collect(['requestDescription', 'requestSummary', 'requester', 'source', 'requestParts'])->mapWithKeys(fn ($model) => [$model => $this->$model])->all();
            $this->requestOriginal = $context['original'] ?? $context['text'];
            $this->requestDescription = $result['content'] ?: $context['text'];
            $this->requestSummary = $context['title'];
            $this->requester = $context['requester'];
            $this->source = $context['source'];
            $this->intakeSourceId = $context['source_id'];
            preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $this->requestOriginal, $contacts);
            $attribution = array_values(array_unique(array_filter([$context['requester'], ...$contacts[0], $context['source']])));
            $this->requestParts = array_map(fn ($part) => ['selected' => true, 'title' => $part['title'], 'description' => $part['content'].($attribution ? "\n\n".__('Source contacts').":\n".implode("\n", $attribution) : '')], $result['parts']);
            $this->dispatch('desk-recovered', id: '', models: array_keys($baselines), baselines: $baselines);
        } else {
            if ($this->section !== 'dashboard' || $this->view !== 'day') {
                $this->problem = __('Open My day on the task’s date to load this wording. The saved result remains available.');

                return;
            }
            $this->dispatch('use-assistant-summary', day: $context['day'], original: $context['text'], text: $result['content'], previous: $previous);
        }
        $this->closeAssistant();
        if ($purpose === 'standup') {
            $this->redirectRoute('dashboard', ['queue' => 'standup', 'standupDay' => $context['day']], navigate: true);
        }
        $this->problem = '';
        $this->notice = __('Suggestion loaded for review. Save or publish only after checking it; no external action was performed.');
    }

    public function updated($property): void
    {
        if ($property === 'intakeInvestigationType' && ($this->assistantContext['investigate'] ?? false) && isset(self::INTAKE_INVESTIGATIONS[$this->intakeInvestigationType])) {
            $this->assistantQuestion = $this->intakeQuestion($this->intakeInvestigationType);
        }
        if ($property === 'manualTicketId' && ! $this->emailReminderId) {
            $actor = Ticket::STATUS_ACTORS[Ticket::whereKey($this->manualTicketId)->value('status') ?? ''] ?? null;
            if ($actor) {
                $this->manualRecipientRole = $actor === 'Developer' ? 'assignee' : 'reporter';
            }
        }
        if (in_array($property, ['personalFilter', 'personalSearch', 'personalCategory'], true)) {
            $this->resetPage('personalPage');
        }
        if ($property === 'bulkInvestigationPurpose') {
            $this->setInvestigationPurpose($this->bulkInvestigationPurpose);
        }
        if (in_array($property, ['investigationBatch', 'investigationSearch', 'investigationSource'], true)) {
            $this->resetPage('investigationsPage');
            $this->resetPage('emailInvestigationsPage');
            $this->resetPage('personInvestigationsPage');
        }
        if (in_array($property, ['draftSearch', 'draftStates', 'mailSearch'], true) || str_starts_with($property, 'draftStates.')) {
            $this->resetPage();
        }
        if ($property === 'assistantProvider') {
            $this->assistantModel = '';
        }
        if ($property === 'reviewLabelTarget' || ($this->aiTab === 'labels' && in_array($property, ['aiTicketIds', 'reviewLabelReason'], true))) {
            $this->reviewLabelPreview = [];
            $this->aiActionIds = [];
            $this->showAiBulk = $this->aiBulkConfirmed = false;
        }
        if ($property === 'bulkRecipientRole') {
            $this->setBulkMessage($this->bulkRecipientRole === 'assignee' ? 'progress' : 'review');
        }
        if (in_array($property, ['bulkRecipientRole', 'bulkDays', 'bulkMessage'], true)) {
            $this->bulkReminderPreview = $this->bulkTicketIds = [];
            $this->bulkVerified = false;
        }
        if ($property === 'bulkTicketIds') {
            $this->bulkVerified = false;
        }
        if ($property === 'aiProvider') {
            $this->analysisModel = '';
        }
        if ($property === 'filterField') {
            $this->filterValues = [];
            $this->filterBoundary = '';
            $this->filterOperator = in_array($this->filterField, ['created', 'updated', 'replyAge', 'reminderAge'], true) ? 'after' : 'include';
            $this->resetValidation(['filterValues', 'filterValues.*', 'filterBoundary', 'filterOperator']);
        }
        if (in_array($property, ['filters', 'searchSource', 'liveQuery']) || str_starts_with($property, 'filters.')) {
            if ($property === 'liveQuery') {
                $this->liveSearchKey = null;
            }
            $this->resetPage();
            $this->resetPage('actionsPage');
            $this->aiActionIds = [];
            $this->aiTicketIds = [];
            $this->showAiBulk = $this->aiBulkConfirmed = false;
            $this->reviewLabelPreview = [];
        }
        if (in_array($property, ['proposedField', 'proposedTagOperation'], true)) {
            $this->resetValidation(['proposedValue', 'proposedField', 'proposedTagOperation']);
            $this->proposedValue = '';
            $this->dispatch('desk-saved', models: ['proposedField', 'proposedTagOperation', 'proposedValue']);
        }
        if (in_array($property, ['aiFieldFilter', 'aiStateFilter', 'aiConfidence', 'aiSuggestedValue', 'aiOrigin', 'aiCreatedAfter', 'aiCreatedBefore'], true)) {
            $this->resetPage('actionsPage');
            $this->aiActionIds = [];
            $this->showAiBulk = $this->aiBulkConfirmed = false;
        }
        if (in_array($property, ['aiActionIds', 'aiBulkMode'], true)) {
            $this->showAiBulk = false;
            $this->aiBulkConfirmed = false;
        }
        if (in_array($property, ['reminderSearch', 'reminderFilter', 'reminderAudience'], true)) {
            $this->resetPage('remindersPage');
        }
        if ($property === 'showEmailReminder' && ! $this->showEmailReminder && $this->emailReminderId) {
            $this->markReminderRead($this->emailReminderId);
        }
        if (in_array($property, ['search', 'queue', 'status', 'priority', 'actorFilter', 'sort', 'assigneeFilter', 'reporterFilter', 'typeFilter', 'areaFilter', 'tagFilter', 'includeClosed', 'includeReminded', 'followupDays'])) {
            $this->resetPage();
            $this->resetPage('actionsPage');
            $this->aiActionIds = $this->aiTicketIds = [];
            $this->showAiBulk = $this->aiBulkConfirmed = false;
            $this->reviewLabelPreview = [];
        }
        if ($property === 'queue' && $this->queue !== 'standup') {
            unset($this->filters['meeting']);
        }
        if ($property === 'followupDays') {
            $this->validateOnly('followupDays', ['followupDays' => ['required', 'integer', 'min:1']]);
        }
        if (in_array($property, ['proposalSummary', 'requestSummary'])) {
            $this->duplicatesReviewed = false;
            $this->duplicateSearchHash = null;
        }
    }

    public function hydrate(): void
    {
        $this->notice = $this->problem = '';
    }

    public function saveOpenAi(): void
    {
        $this->validate(['openaiKey' => 'required|string|max:1000', 'openaiModel' => 'required|string|max:100|regex:/^[a-zA-Z0-9._-]+$/']);
        $key = $this->openaiKey;
        $this->openaiKey = '';
        try {
            $response = Http::withToken($key)->acceptJson()->timeout(30)->get('https://api.openai.com/v1/models');
            if (! $response->successful()) {
                $this->problem = '[AI_AUTH_HTTP_'.$response->status().'] '.__('The API key or selected model could not be verified. Existing credentials were retained.');

                return;
            }
            Integration::updateOrCreate(['name' => 'openai'], ['secrets' => ['api_key' => $key], 'settings' => array_merge(Integration::find('openai')?->settings ?? [], ['model' => $this->openaiModel, 'models' => collect($response->json('data', []))->filter(fn ($model) => preg_match('/^(gpt-|o[1-9])/', $model['id']) && ! preg_match('/audio|realtime|transcri|tts|search|image|instruct|embedding/', $model['id']))->map(fn ($model) => ['id' => $model['id'], 'name' => $model['id']])->sortBy('id')->values()->all()]), 'status' => 'connected', 'error' => null]);
            $this->problem = '';
            $this->dispatch('desk-saved', models: ['openaiKey']);
            $this->notice = 'AI credentials verified and encrypted. No ticket content was sent and no analysis was started.';
        } catch (Throwable) {
            $this->problem = 'AI authentication could not be checked. Existing credentials were retained.';
        }
    }

    #[Url]
    public string $standupDay = '';

    #[Url(except: 'developers')]
    public string $standupGroup = 'developers';

    #[Url]
    public string $personalCategory = '';

    #[Locked]
    public ?int $standupItemId = null;

    public bool $showStandupEditor = false;

    public string $standupTitle = '';

    public string $standupOwner = '';

    public string $standupQuestion = '';

    public string $standupDecision = '';

    public string $standupOutcome = 'pending';

    public string $standupDueAt = '';

    public string $standupShareAt = '';

    public array $standupAnalyzeIds = [];

    public array $standupExtraTicketIds = [];

    public bool $standupShareDaily = false;

    public const STANDUP_SHORTCUTS = [
        'blocker' => ['Developer blockers', 'Review problems, failed checks or topics saved as blocked.', ['meeting' => ['include' => ['blocker']]]],
        'verification' => ['Overdue internal verification', 'In IT verification for two weeks of working days or more, longer than expected.', ['meeting' => ['include' => ['verification']]]],
        'pending' => ['Unfinished decisions', 'Agreed in an earlier meeting and not completed yet.', ['meeting' => ['include' => ['pending']]]],
        'overdue' => ['Overdue next checks', 'The agreed next check date has passed.', ['meeting' => ['include' => ['overdue']]]],
        'repeated' => ['Repeatedly discussed', 'Discussed in two or more meetings. Ask what keeps it open.', ['meeting' => ['include' => ['repeated']]]],
        'ownership' => ['Urgent ownership decisions', 'Critical or Show-stopper work without an assigned developer.', ['meeting' => ['include' => ['ownership']]]],
    ];

    public function useStandupShortcut(string $key): void
    {
        abort_unless(isset(self::STANDUP_SHORTCUTS[$key]), 422);
        $filters = self::STANDUP_SHORTCUTS[$key][2];
        $active = $this->filters === $filters && ! $this->search;
        $this->clearStandupFocus();
        $this->filters = $active ? [] : $filters;
    }

    public function clearStandupFocus(): void
    {
        $this->filters = [];
        $this->search = $this->status = $this->priority = $this->actorFilter = $this->assigneeFilter = $this->reporterFilter = $this->typeFilter = $this->areaFilter = $this->tagFilter = '';
        $this->resetPage();
    }

    public function updatedStandupGroup(): void
    {
        $this->validate(['standupGroup' => 'in:developers,agents']);
        $this->standupExtraTicketIds = [];
        $this->standupAnalyzeIds = [];
        $this->resetPage();
    }

    public function updatedStandupDay(): void
    {
        $this->validate(['standupDay' => 'required|date_format:Y-m-d']);
        $this->standupAgenda = DB::table('standup_meetings')->where('day', $this->standupDay)->value('agenda') ?? '';
        $this->showStandupEditor = false;
        $this->standupAnalyzeIds = [];
        $this->dispatch('desk-loaded', models: ['standupAgenda']);
    }

    public function prepareStandup(?int $ticketId = null): void
    {
        $this->validate(['standupDay' => 'required|date_format:Y-m-d']);
        if ($ticketId === null) {
            $this->validate(['standupExtraTicketIds' => 'array|max:100', 'standupExtraTicketIds.*' => 'integer|distinct|exists:tickets,id']);
        }
        $tickets = Ticket::whereIn('id', $ticketId === null ? $this->standupExtraTicketIds : [$ticketId])->standupOwned()->get()
            ->filter(fn ($ticket) => ((empty($ticket->assignee['id']) || Standups::developerName($ticket->assignee) !== null) ? 'developers' : 'agents') === $this->standupGroup);
        app(Standups::class)->prepare($this->standupDay, $tickets, $tickets->pluck('id')->all());
        $this->standupAgenda = app(Standups::class)->agenda($this->standupDay);
        $this->standupExtraTicketIds = $ticketId === null ? [] : array_values(array_diff($this->standupExtraTicketIds, [$ticketId]));
        $this->dispatch('desk-loaded', models: ['standupAgenda']);
        $this->notice = __($this->standupGroup === 'agents' ? 'Agent follow-ups saved. Nothing was sent.' : 'Meeting prepared. Pending topics were carried forward; nothing was sent.');
        $this->problem = '';
    }

    public function openStandupDecision(?int $id = null, string $owner = ''): void
    {
        $item = $id ? app(Standups::class)->data($this->standupDay)['items']->firstWhere('id', $id) : null;
        if ($id && ! $item) {
            $this->showStandupEditor = false;
            $this->problem = __('The meeting day changed. Wait for it to finish loading, then open the topic again.');
            $this->notice = '';

            return;
        }
        $this->standupItemId = $item?->id;
        if ($item) {
            $this->standupGroup = $item->audience;
        }
        $this->standupTitle = $item?->title ?? '';
        $this->standupOwner = $item?->owner ?? $owner;
        $this->standupQuestion = $item?->question ?? '';
        $this->standupDecision = $item?->decision ?? '';
        $this->standupOutcome = $item?->outcome ?? 'pending';
        $this->standupDueAt = $item?->due_at ?? Reminders::workingDate(Carbon::parse($this->standupDay, 'Africa/Kigali')->addDay())->toDateString();
        $this->showStandupEditor = true;
        $this->dispatch('desk-loaded', models: ['standupTitle', 'standupOwner', 'standupQuestion', 'standupDecision', 'standupOutcome', 'standupDueAt']);
        $this->resetValidation();
    }

    public function saveStandupDecision(bool $discussed = true): void
    {
        $this->standupOwner = preg_replace('/\s+/u', ' ', trim($this->standupOwner));
        $this->validate(['standupDay' => 'required|date_format:Y-m-d', 'standupTitle' => 'required|string|max:255', 'standupOwner' => 'required|string|max:255', 'standupQuestion' => 'required|string|max:1500', 'standupDecision' => ($discussed ? 'required' : 'nullable').'|string|max:3000', 'standupOutcome' => 'required|in:pending,blocked,done', 'standupDueAt' => ($this->standupOutcome === 'done' ? 'nullable' : 'required').'|date_format:Y-m-d']);
        if ($this->standupOutcome !== 'done') {
            $this->standupDueAt = Reminders::workingDate(Carbon::parse($this->standupDueAt, 'Africa/Kigali'))->toDateString();
        }
        abort_if($discussed && $this->standupDay > now()->timezone('Africa/Kigali')->toDateString(), 422, __('A future meeting cannot be recorded as discussed.'));
        DB::transaction(function () use ($discussed) {
            if (! $this->standupItemId) {
                app(Standups::class)->prepare($this->standupDay, []);
            }
            $meeting = DB::table('standup_meetings')->where('day', $this->standupDay)->first();
            $item = $this->standupItemId ? DB::table('standup_items')->where('meeting_id', $meeting->id)->where('id', $this->standupItemId)->firstOrFail() : null;
            $key = $item?->topic_key ?? 'topic:'.Str::uuid();
            $values = ['meeting_id' => $meeting->id, 'topic_key' => $key, 'title' => $this->standupTitle, 'owner' => $this->standupOwner, 'question' => $this->standupQuestion, 'decision' => $this->standupDecision, 'outcome' => $this->standupOutcome, 'due_at' => $this->standupOutcome === 'done' ? null : $this->standupDueAt, 'discussed_at' => $discussed ? ($item?->discussed_at ?? now()) : null, 'updated_at' => now()];
            $ticket = $item?->ticket_id ? Ticket::find($item->ticket_id, ['identifier', 'version', 'status', 'priority']) : null;
            if ($ticket) {
                $source = json_decode($item->source ?: '{}', true);
                $values['source'] = json_encode([...$source, 'version' => $ticket->version, 'status' => $ticket->status, 'priority' => $ticket->priority]);
            }
            if ($item && ! collect($values)->except('updated_at')->contains(fn ($value, $field) => (string) $item->$field !== (string) $value)) {
                return;
            }
            if ($item) {
                DB::table('standup_items')->where('id', $item->id)->update($values);
            } else {
                $this->standupItemId = DB::table('standup_items')->insertGetId([...$values, 'created_at' => now()]);
            }
            if ($this->standupOutcome === 'done') {
                PersonalReminder::where('origin_key', 'standup-topic:'.$key)->update(['status' => 'completed']);
            } else {
                app(Standups::class)->remind('standup-topic:'.$key, $this->standupTitle, $this->standupDecision ?: $this->standupQuestion, Carbon::parse($this->standupDueAt, 'Africa/Kigali')->setTime(9, 0), $ticket ? url('/tickets/'.$ticket->identifier) : route('dashboard', ['queue' => 'standup', 'standupDay' => $this->standupDay]));
            }
            Workspace::record($discussed ? 'Recorded stand-up decision' : 'Added stand-up topic', $this->standupTitle, $this->standupOutcome, ['meeting_day' => $this->standupDay, 'item' => $this->standupItemId, 'owner' => $this->standupOwner], 'standup-decision:'.$this->standupItemId.':'.hash('sha256', json_encode(array_diff_key($values, ['updated_at' => true, 'discussed_at' => true]))));
        });
        $data = app(Standups::class)->data($this->standupDay);
        $this->standupGroup = $data['items']->firstWhere('id', $this->standupItemId)?->audience ?? $this->standupGroup;
        $this->standupAgenda = app(Standups::class)->agenda($this->standupDay, $data);
        $this->dispatch('desk-loaded', models: ['standupAgenda']);
        $this->showStandupEditor = false;
        $this->problem = '';
        $this->notice = __('Meeting saved. Pending work has a personal reminder; YouTrack is unchanged.');
        $this->dispatch('desk-saved', models: ['standupTitle', 'standupOwner', 'standupQuestion', 'standupDecision', 'standupOutcome', 'standupDueAt']);
    }

    public function remindStandupSharing(): void
    {
        $this->validate(['standupDay' => 'required|date_format:Y-m-d', 'standupShareAt' => 'required|date_format:H:i']);
        app(Standups::class)->remind('standup-share:'.$this->standupDay, __('Share the dev meeting agenda'), __('Copy the saved agenda to the dev group before the meeting so everyone can prepare.'), Carbon::parse($this->standupDay.' '.$this->standupShareAt, 'Africa/Kigali'), route('dashboard', ['queue' => 'standup', 'standupDay' => $this->standupDay]));
        Workspace::put('standup_sharing', ['time' => $this->standupShareAt, 'enabled' => $this->standupShareDaily]);
        Workspace::record('Set stand-up sharing reminder', $this->standupDay, $this->standupShareAt, ['meeting_day' => $this->standupDay], 'standup-share-reminder:'.$this->standupDay.':'.$this->standupShareAt.':'.(int) $this->standupShareDaily);
        $this->notice = __('Sharing reminder saved. No message was sent to the dev group.');
        $this->problem = '';
    }

    public function markStandupShared(): void
    {
        $data = app(Standups::class)->data($this->standupDay);
        $meeting = $data['meeting'];
        abort_unless($meeting && trim($meeting->agenda), 422, __('Generate the agenda before recording that you shared it.'));
        abort_unless($data['items']->contains('developer', true), 422, __('Add a topic for a named developer before sharing the meeting agenda.'));
        abort_unless(app(Standups::class)->agenda($this->standupDay, $data) === $this->standupAgenda, 409, __('The agenda changed. Review it before confirming that you shared it.'));
        DB::transaction(function () use ($meeting) {
            DB::table('standup_meetings')->where('id', $meeting->id)->update(['shared_at' => now(), 'shared_hash' => hash('sha256', $meeting->agenda)]);
            PersonalReminder::where('origin_key', 'standup-share:'.$this->standupDay)->update(['status' => 'completed']);
            Workspace::record('Shared stand-up agenda manually', $this->standupDay, 'Owner confirmation; not provider-verified', ['meeting_day' => $this->standupDay], 'standup-shared:'.$meeting->id.':'.hash('sha256', $meeting->agenda));
        });
        $this->notice = __('Sharing recorded. This is your confirmation, not a verified Teams delivery.');
        $this->problem = '';
    }

    public function pauseStandupSharing(): void
    {
        if (Workspace::preference('standup_sharing', [])['enabled'] ?? false) {
            Workspace::record('Paused stand-up sharing reminders', now()->timezone('Africa/Kigali')->toDateString(), 'Local only');
        }
        Workspace::put('standup_sharing', array_merge(Workspace::preference('standup_sharing', []), ['enabled' => false]));
        $this->standupShareDaily = false;
        $this->notice = __('Weekday sharing reminders paused. Existing personal reminders remain.');
        $this->problem = '';
    }

    public function openStandup(?string $day = null): void
    {
        $this->standupDay = $day ?? now()->timezone('Africa/Kigali')->toDateString();
        $this->resetFilters();
        $this->standupGroup = 'developers';
        $this->queue = 'standup';
        $this->view = 'overview';
        $this->bulkRecipientRole = 'assignee';
        $this->updatedStandupDay();
    }

    public function saveStandupFilters(): void
    {
        $tags = array_column($this->filterOptions()['tag']['values'], 'id');
        $this->validate(['standupTagIds' => 'array', 'standupTagIds.*' => ['string', 'distinct', Rule::in($tags)], 'standupIncludeDevelopment' => 'boolean', 'standupIncludeExamination' => 'boolean', 'standupQuietDays' => 'integer|min:1|max:365']);
        $settings = ['tags' => $this->standupTagIds, 'include_development' => $this->standupIncludeDevelopment, 'include_examination' => $this->standupIncludeExamination, 'quiet_days' => $this->standupQuietDays];
        if (Ticket::standupSettings() !== $settings) {
            Workspace::put('standup_view', $settings);
            Workspace::record('Saved stand-up selection', $this->standupDay, 'Local discussion filter', ['meeting_day' => $this->standupDay]);
        }
        $this->resetPage();
        $this->dispatch('desk-saved', models: ['standupTagIds', 'standupIncludeDevelopment', 'standupIncludeExamination', 'standupQuietDays', 'standupAgenda']);
        $this->problem = '';
        $this->notice = __('Stand-up selection saved. Matching tags are combined with OR; resolved tickets stay excluded.');
    }

    public function deferStandup(int $ticketId, bool $remind = false): void
    {
        abort_unless($this->standupDay === now()->timezone('Africa/Kigali')->toDateString(), 422);
        $ticket = Ticket::findOrFail($ticketId);
        $rows = Workspace::preference('standup_deferred', []);
        $tomorrow = Reminders::workingDate(now()->timezone('Africa/Kigali')->addDay());
        $previous = $rows[$ticketId] ?? null;
        $rows[$ticketId] = ['until' => $tomorrow->toDateString(), 'remind_at' => $remind ? $tomorrow->setTime(9, 0)->toIso8601String() : null];
        Workspace::put('standup_deferred', $rows);
        if ($this->standupDay >= now()->timezone('Africa/Kigali')->toDateString()) {
            $this->standupAgenda = DB::table('standup_meetings')->where('day', $this->standupDay)->value('agenda') ? app(Standups::class)->agenda($this->standupDay) : '';
        }
        $this->dispatch('desk-loaded', models: ['standupAgenda']);
        $this->resetPage();
        $this->problem = '';
        $this->notice = __($remind ? 'Hidden for today. Your personal reminder is set for :date at 09:00 Kigali.' : 'Hidden for today. It returns on :date if it still belongs in stand-up.', ['date' => $tomorrow->translatedFormat('d M')]);
        if ($previous !== $rows[$ticketId]) {
            Workspace::record('Deferred stand-up ticket', $ticket->identifier, $this->notice, ['ticket_id' => $ticketId]);
        }
    }

    public function restoreStandup(int $ticketId): void
    {
        $rows = Workspace::preference('standup_deferred', []);
        if (isset($rows[$ticketId])) {
            Workspace::record('Restored stand-up ticket', Ticket::findOrFail($ticketId)->identifier, 'Returned to discussion', ['ticket_id' => $ticketId]);
        }
        unset($rows[$ticketId]);
        Workspace::put('standup_deferred', $rows);
        if ($this->standupDay >= now()->timezone('Africa/Kigali')->toDateString()) {
            $this->standupAgenda = DB::table('standup_meetings')->where('day', $this->standupDay)->value('agenda') ? app(Standups::class)->agenda($this->standupDay) : '';
        }
        $this->dispatch('desk-loaded', models: ['standupAgenda']);
        $this->resetPage();
        $this->notice = __('Ticket returned to the stand-up selection.');
    }

    public function openStandupReminder(int $ticketId): void
    {
        $rows = Workspace::preference('standup_deferred', []);
        if (isset($rows[$ticketId])) {
            $rows[$ticketId]['remind_at'] = null;
            Workspace::put('standup_deferred', $rows);
        }
        $this->openStandup();
        $ticket = Ticket::findOrFail($ticketId);
        $this->standupGroup = empty($ticket->assignee['id']) || Standups::developerName($ticket->assignee) !== null ? 'developers' : 'agents';
        $this->visitWorkspace('ticket', $ticketId, 'conversation');
    }

    public function buildStandupAgenda(): void
    {
        abort_unless($this->queue === 'standup', 422);
        app(Standups::class)->prepare($this->standupDay, []);
        $data = app(Standups::class)->data($this->standupDay);
        $this->standupAgenda = app(Standups::class)->agenda($this->standupDay, $data);
        $ids = $data['items']->where('developer', true)->pluck('identifier')->filter()->all();
        $this->dispatch('desk-loaded', models: ['standupAgenda']);
        Workspace::record('Prepared stand-up agenda', $this->standupDay, 'Local only', ['ticket_identifiers' => $ids, 'meeting_day' => $this->standupDay], 'standup:'.$this->standupDay.':'.hash('sha256', $this->standupAgenda));
        $this->problem = '';
        $this->notice = __('The developer agenda is ready. Agent follow-ups are kept separately.');
    }

    public function recordStandupCopy(string $content): void
    {
        $this->validate(['standupDay' => 'required|date_format:Y-m-d']);
        abort_unless(trim($content) !== '' && DB::table('standup_meetings')->where('day', $this->standupDay)->exists(), 422);
        $hash = hash('sha256', $content);
        Workspace::record('Copied stand-up agenda', $this->standupDay, 'Browser reported clipboard success; nothing was sent', ['meeting_day' => $this->standupDay, 'agenda_hash' => $hash], 'standup-copy:'.now()->timezone('Africa/Kigali')->toDateString().':'.$this->standupDay.':'.$hash);
        $this->skipRender();
    }

    public function useActionPreset(string $preset): void
    {
        abort_unless(in_array($preset, ['reporter', 'assignee', 'tags'], true), 422);
        $this->resetFilters();
        $this->queue = $preset === 'tags' ? 'all' : 'followup';
        $this->aiTab = $preset === 'tags' ? 'labels' : 'analyze';
        if ($preset === 'tags') {
            $this->status = '';
            $this->includeReminded = true;
            $this->filters = [];
            $this->reviewLabelPreview = [];
            $this->notice = '';
        } else {
            $this->bulkRecipientRole = $preset;
            $this->filters = ['status' => ['include' => $preset === 'reporter' ? ['Waiting for review'] : ['IT verification', 'Confirmed', 'Being handled']], 'lastReplyRole' => ['exclude' => [$preset]], 'reminderAge' => ['after' => 3], 'reminder' => ['exclude' => ['scheduled', 'review']]];
            $this->notice = __('Candidates only: read the conversation before requesting another response. Bulk preview rechecks current replies and sending history.');
        }
    }

    public function setReviewLabelView(string $state): void
    {
        abort_unless(in_array($state, ['all', 'missing', 'blue', 'green', 'both', 'peer'], true), 422);
        if ($state === 'all') {
            unset($this->filters['reviewLabel']);
        } else {
            $this->filters['reviewLabel'] = ['include' => [$state]];
        }
        $this->updated('filters');
    }

    public function prepareReviewLabels(): void
    {
        abort_unless($this->section === 'actions' && $this->aiTab === 'labels', 422);
        $this->validate(['aiTicketIds' => 'required|array|min:1|max:20', 'aiTicketIds.*' => 'integer|distinct|exists:tickets,id', 'reviewLabelTarget' => 'required|in:blue,green', 'reviewLabelReason' => 'required|string|min:3|max:3000']);
        $ids = array_map('intval', $this->aiTicketIds);
        if ($this->ticketQuery()->whereIn('id', $ids)->count() !== count($ids)) {
            $this->addError('aiTicketIds', __('The selection no longer matches these filters. Select the tickets again.'));

            return;
        }
        $tags = collect(Integration::find('youtrack')?->settings['tags'] ?? [])->keyBy('name');
        $target = $tags->get(Ticket::REVIEW_LABELS[$this->reviewLabelTarget]);
        if (! $target) {
            $this->addError('reviewLabelTarget', __('Refresh YouTrack tag discovery to use this optional tag. Status-based actions do not need review tags.'));

            return;
        }
        $this->reviewLabelPreview = [];
        try {
            app(YouTrack::class)->importMatches(Ticket::whereIn('id', $ids)->pluck('remote_id')->all());
        } catch (Throwable $exception) {
            $this->problem = __('The selected tickets could not be refreshed. No label changes were prepared.').' '.$exception->getMessage();

            return;
        }
        $matching = $this->ticketQuery()->whereIn('id', $ids)->pluck('id')->all();
        $this->aiTicketIds = $matching;
        $uncertain = Proposal::whereIn('ticket_id', $ids)->where('kind', 'tag')->whereIn('state', ['applying', 'uncertain'])->pluck('ticket_id')->all();
        $tickets = Ticket::whereIn('id', $ids)->get();
        $rows = $eligible = [];
        foreach ($tickets as $ticket) {
            $names = collect($ticket->tags)->pluck('name')->all();
            $last = collect($ticket->comments)->reject(fn ($comment) => $comment['deleted'] ?? false)->sortByDesc(fn ($comment) => [$comment['created'] ?? 0, $comment['id'] ?? ''])->first();
            $row = ['id' => $ticket->id, 'identifier' => $ticket->identifier, 'summary' => $ticket->summary, 'before' => $names, 'after' => $names, 'state' => 'blocked', 'reason' => '', 'proposal' => null, 'author' => $last['author']['fullName'] ?? $last['author']['login'] ?? __('No replies yet'), 'reply_at' => $last['created'] ?? null, 'text' => $last['text'] ?? ''];
            $hasTarget = in_array($target['name'], $names, true);
            if (! in_array($ticket->id, $matching, true) || $ticket->resolved) {
                $row['reason'] = __('The fresh ticket no longer matches this selection.');
            } elseif (in_array($ticket->id, $uncertain, true)) {
                $row['reason'] = __('A tag update is pending or uncertain. Review its saved outcome before preparing another.');
            } elseif ($hasTarget) {
                $row['state'] = 'unchanged';
                $row['reason'] = __('Already has the chosen optional tag. Status still guides the next action.');
            } else {
                $eligible[] = $ticket->id;
                $row['state'] = 'change';
                $row['reason'] = __('Add the chosen optional tag; keep every existing tag and the current status.');
                $row['after'] = [...$names, $target['name']];
                $row['key'] = hash('sha256', $ticket->id.'|'.$ticket->version.'|tag|add|'.$target['id']);
            }
            $rows[$ticket->id] = $row;
        }
        if ($eligible) {
            app(AiReviews::class)->manual($eligible, [], $this->reviewLabelReason, ['id' => $target['id'], 'operation' => 'add']);
        }
        $drafts = Proposal::whereIn('ticket_id', $ids)->where('kind', 'tag')->where('state', 'draft')->where('data->origin', 'manual-action')->get(['id', 'data'])->keyBy('data.manual_key');
        foreach ($rows as &$row) {
            if ($row['state'] === 'change') {
                $row['proposal'] = $drafts->get($row['key'])->id;
                unset($row['key']);
            }
        }
        unset($row);
        $this->reviewLabelPreview = array_values($rows);
        $this->aiActionIds = array_values(array_filter(array_column($rows, 'proposal')));
        $this->aiBulkMode = 'tags';
        $this->problem = '';
        $this->notice = __('Fresh label preview saved locally. Review the exact affected tickets before publishing.');
        $this->dispatch('desk-saved', models: ['reviewLabelReason', 'reviewLabelTarget']);
    }

    public function beginInvestigations(string $preset = 'held'): void
    {
        $this->resetFilters();
        $this->investigationView = $preset === 'person' ? 'person' : 'start';
        $this->investigationBatch = '';
        $this->queue = 'all';
        $this->includeReminded = true;
        $this->filters = $preset !== 'all' ? ['status' => ['include' => Ticket::decisionStatuses()]] : [];
        $this->bulkInvestigationStart = 'new';
        $this->setInvestigationPurpose('reassess');
    }

    public function setInvestigationPurpose(string $purpose): void
    {
        abort_unless(in_array($purpose, ['reassess', 'reproduce', 'verify', 'custom'], true), 422);
        $this->bulkInvestigationPurpose = $purpose;
        if ($purpose !== 'custom') {
            $this->bulkInvestigationQuestion = __(match ($purpose) {
                'reassess' => 'Check if this ticket still needs work. Use the latest ticket, screenshots, related work, current behavior and developer context first. Suggest Pending for clear work that remains, or closure when the work is done or an explicit decision says it is no longer needed. Ask the reporter only if an important missing business answer blocks the work and no other source can answer it. A tooling gap is not a reporter question. Check only the reported outcome and directly affected behavior. Save findings in easy English. Do not change YouTrack or fix code.',
                'reproduce' => 'Reproduce the reported issue locally using its stated requirements, records and role. Save observed behavior, screenshots, limitations and the next action. Do not implement fixes or change YouTrack.',
                'verify' => 'Check the reported fix locally using the latest ticket and its important expected results. Test only the change and directly affected behavior. Do not add unrelated requirements. Do not ask for routine reporter confirmation when the result is clear. Keep real gaps in the private findings; never mark an untested check as passed. Save useful evidence and a short next step in easy English. Do not change YouTrack.',
            });
        }
    }

    public function openBulkInvestigations(): void
    {
        abort_unless(in_array($this->section, ['actions', 'qa'], true), 422);
        $this->validate(['aiTicketIds' => 'required|array|min:1|max:20', 'aiTicketIds.*' => 'integer|distinct|exists:tickets,id']);
        if ($this->ticketQuery()->whereIn('id', $this->aiTicketIds)->count() !== count($this->aiTicketIds)) {
            $this->addError('aiTicketIds', __('The selection no longer matches these filters. Select the tickets again.'));

            return;
        }
        $this->bulkInvestigationModel = $this->bulkInvestigationModel ?: Workspace::preference('codex_model', '');
        $this->bulkInvestigationQuestion = $this->bulkInvestigationQuestion ?: __('Investigate the requirements locally, check the latest evidence and save findings, limitations and recommended next steps. Do not implement fixes or publish changes.');
        $this->bulkInvestigationResults = [];
        $this->bulkInvestigationBatchId = (string) Str::uuid();
        $this->showBulkInvestigations = true;
        $this->problem = $this->notice = '';
    }

    public function saveBulkInvestigations(bool $run = false): void
    {
        abort_unless(in_array($this->section, ['actions', 'qa'], true) && $this->showBulkInvestigations, 422);
        $this->validate(['aiTicketIds' => 'required|array|min:1|max:20', 'aiTicketIds.*' => 'integer|distinct|exists:tickets,id', 'bulkInvestigationQuestion' => 'required|string|max:10000', 'bulkInvestigationModel' => 'nullable|string|max:200', 'bulkInvestigationPurpose' => 'in:reassess,reproduce,verify,custom', 'bulkInvestigationStart' => 'in:new,resume']);
        try {
            $this->bulkInvestigationResults = Cache::lock('bulk-investigations:'.auth()->id(), 30)->block(2, function () use ($run) {
                $tickets = $this->ticketQuery()->whereIn('id', $this->aiTicketIds)->when($run, fn ($query) => $query->with('latestFinding'))->get();
                if ($tickets->count() !== count($this->aiTicketIds)) {
                    throw ValidationException::withMessages(['aiTicketIds' => __('The selection no longer matches these filters. Select the tickets again.')]);
                }
                $reports = QaReport::whereIn('ticket_id', $tickets->modelKeys())->where('mode', 'notes')->whereNull('report->callback_hash')
                    ->when($this->bulkInvestigationStart === 'new', fn ($q) => $q->where('report->batch_id', $this->bulkInvestigationBatchId))
                    ->when($this->bulkInvestigationStart === 'resume', fn ($q) => $q->whereRaw("id = (SELECT recent.id FROM qa_reports AS recent WHERE recent.ticket_id = qa_reports.ticket_id AND recent.mode = ? AND json_extract(recent.report, '$.callback_hash') IS NULL ORDER BY recent.updated_at DESC, recent.id DESC LIMIT 1)", ['notes']))->get()->keyBy('ticket_id');
                $missing = $tickets->reject(fn ($ticket) => $reports->has($ticket->id));
                if ($missing->isNotEmpty()) {
                    QaReport::insert($missing->map(fn ($ticket) => ['ticket_id' => $ticket->id, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => json_encode(['title' => $ticket->identifier.' '.__('investigation'), 'question' => $this->bulkInvestigationQuestion, 'text' => '', 'purpose' => $this->bulkInvestigationPurpose, 'batch_id' => $this->bulkInvestigationBatchId, 'source_version' => $ticket->version]), 'created_at' => now(), 'updated_at' => now()])->all());
                    $reports = $reports->union(QaReport::whereIn('ticket_id', $missing->modelKeys())->where('report->batch_id', $this->bulkInvestigationBatchId)->get()->keyBy('ticket_id'));
                }
                $running = AgentRun::whereIn('qa_report_id', $reports->modelKeys())->whereIn('state', ['queued', 'starting', 'running', 'waiting', 'cancelling'])->get(['qa_report_id', 'model'])->keyBy('qa_report_id');
                $results = [];
                foreach ($tickets as $ticket) {
                    $report = $reports->get($ticket->id);
                    $existing = ! $missing->contains('id', $ticket->id);
                    $state = $existing ? 'Saved investigation reused' : 'Investigation saved';
                    $error = '';
                    $model = $run ? $this->bulkInvestigationModel : '';
                    if ($run && $running->has($report->id)) {
                        $model = $running->get($report->id)->model;
                        $state = 'Already running';
                    } elseif ($run) {
                        try {
                            $runRecord = app(Handoffs::class)->queue('investigation', app(Handoffs::class)->prepare($ticket, $ticket->suggestedAction()['mode'], $report->report['question'] ?? $this->bulkInvestigationQuestion, $report), $report->id, model: $this->bulkInvestigationModel ?: null);
                            Workspace::record('Investigation queued', $ticket->identifier, 'Saved local Codex run; nothing published', ['report' => $report->id, 'run' => $runRecord->id], 'investigation-queued:'.$runRecord->id);
                            $model = $runRecord->model;
                            $state = 'Queued';
                        } catch (Throwable $exception) {
                            $state = 'Saved; run not started';
                            $error = $exception->getMessage();
                        }
                    }
                    if (! $existing) {
                        Workspace::record('Saved investigation', $ticket->identifier, 'Local notes; not an acceptance verdict', ['report' => $report->id], 'investigation-saved:'.$report->id);
                    }
                    $results[] = ['ticket' => $ticket->identifier, 'report' => $report->id, 'state' => $state, 'error' => $error, 'model' => $model];
                }

                return $results;
            });
        } catch (LockTimeoutException) {
            $this->problem = __('[INVESTIGATION_BATCH_BUSY] Another investigation batch is being prepared. Wait for its result before trying again.');

            return;
        }
        $this->dispatch('desk-saved', models: ['bulkInvestigationQuestion', 'bulkInvestigationModel', 'bulkInvestigationPurpose', 'bulkInvestigationStart', 'aiTicketIds']);
        $this->problem = '';
        $this->notice = __('Batch recorded. Check each ticket outcome below; no emails or YouTrack changes were made.');
    }

    public function scheduleSelectedReminders(): void
    {
        $this->validate(['aiTicketIds' => 'required|array|min:1|max:20', 'aiTicketIds.*' => 'integer|distinct|exists:tickets,id']);
        $this->dispatch('desk-saved', models: ['aiTicketIds']);
        $this->redirectRoute('desk', ['section' => 'reminders', 'reminderKind' => 'schedules', 'scheduleTickets' => implode(',', array_map('intval', $this->aiTicketIds))], navigate: true);
    }

    public function openBulkReminders(): void
    {
        $this->validate(['aiTicketIds' => 'required|array|min:1|max:20', 'aiTicketIds.*' => 'integer|distinct|exists:tickets,id']);
        $this->showBulkReminders = true;
        $this->bulkReminderPreview = $this->bulkTicketIds = [];
        $this->bulkVerified = false;
        $this->setBulkMessage($this->bulkRecipientRole === 'assignee' ? 'progress' : 'review');
        $this->dispatch('desk-loaded', models: ['bulkMessage', 'bulkRecipientRole', 'bulkDays']);
        $this->problem = $this->notice = '';
    }

    public function setBulkMessage(string $purpose): void
    {
        abort_unless(in_array($purpose, ['review', 'question', 'progress'], true), 422);
        $text = match ($purpose) {
            'progress' => 'Please share a progress update on this ticket, including any blockers and the next step. Please add your response in the ticket:',
            'question' => 'Could you please respond to the open question on this ticket? Your answer will help us move forward:',
            default => 'Please take a look at this ticket and add a comment confirming whether your request has been fulfilled or if anything remains to be done:',
        };
        $this->bulkMessage = "{name},\n\n".__($text)."\n\n[{ticket}]({url}) {title}\n\n".__('Best regards,')."  \nEddy";
        $this->bulkReminderPreview = $this->bulkTicketIds = [];
        $this->bulkVerified = false;
    }

    public function previewBulkReminders(): void
    {
        $this->bulkReminderPreview = app(Reminders::class)->previewBulk(array_map('intval', $this->aiTicketIds), $this->bulkRecipientRole, $this->bulkDays, $this->bulkMessage);
        $this->bulkTicketIds = array_keys(array_filter($this->bulkReminderPreview, fn ($row) => $row['eligible']));
        $this->bulkVerified = false;
        $this->problem = '';
        $this->notice = __('Preview refreshed. Nothing was sent or saved. Review every selected recipient and message.');
        $this->dispatch('bulk-preview-ready');
    }

    public function prepareBulkReminders(): void
    {
        $this->validate(['bulkVerified' => 'accepted', 'bulkTicketIds' => 'required|array|min:1|max:20', 'bulkTicketIds.*' => ['integer', 'distinct', Rule::in(array_keys(array_filter($this->bulkReminderPreview, fn ($row) => $row['eligible'])))]]);
        $selected = array_intersect_key($this->bulkReminderPreview, array_flip($this->bulkTicketIds));
        $result = app(Reminders::class)->prepareBulk($selected, $this->bulkRecipientRole, $this->bulkDays, $this->bulkMessage);
        $this->bulkReminderPreview = array_replace($this->bulkReminderPreview, $result);
        $this->bulkTicketIds = array_keys(array_filter($result, fn ($row) => $row['result'] === 'prepared'));
        $this->bulkVerified = false;
        $this->dispatch('desk-saved', models: ['bulkMessage', 'bulkRecipientRole', 'bulkDays']);
        $this->problem = '';
        $this->notice = __(':count reminders saved as Not sent. Changed or ineligible tickets were skipped with their reasons.', ['count' => count($this->bulkTicketIds)]);
    }

    public function sendBulkReminders(?int $ticketId = null): void
    {
        if ($ticketId === null) {
            $this->validate(['bulkVerified' => 'accepted']);
        }
        $ids = $ticketId !== null ? [$ticketId] : $this->bulkTicketIds;
        validator(['bulkTicketIds' => $ids], ['bulkTicketIds' => 'required|array|min:1|max:20', 'bulkTicketIds.*' => ['integer', 'distinct', Rule::in(array_keys(array_filter($this->bulkReminderPreview, fn ($row) => $row['result'] === 'prepared')))]])->validate();
        $selected = array_intersect_key($this->bulkReminderPreview, array_flip($ids));
        $rules = ReminderRule::whereIn('id', array_column($selected, 'rule_id'))->get()->keyBy('id');
        $reminders = app(Reminders::class);
        $accepted = 0;
        foreach ($selected as $id => $row) {
            try {
                $channel = $reminders->sendManual($rules->get($row['rule_id']));
                $this->bulkReminderPreview[$id]['result'] = 'accepted';
                $this->bulkReminderPreview[$id]['reason'] = __($channel === 'smtp' ? 'SMTP accepted this email. Receipt is not confirmed.' : 'Gmail accepted this email. Receipt is not confirmed.');
                $this->bulkReminderPreview[$id]['channel'] = $channel;
                $accepted++;
            } catch (Throwable $exception) {
                $this->bulkReminderPreview[$id]['result'] = $exception instanceof ReminderBlocked && $exception->reasonCode === 'gmail_unavailable' ? 'prepared' : ($exception instanceof ReminderBlocked && in_array($exception->reasonCode, ['send_uncertain', 'smtp_uncertain', 'uncertain_send'], true) ? 'uncertain' : 'blocked');
                $this->bulkReminderPreview[$id]['reason'] = $exception instanceof \RuntimeException ? $exception->getMessage() : __('Sending could not be confirmed. Review this reminder history before trying again.');
            }
            $this->bulkReminderPreview[$id]['eligible'] = $this->bulkReminderPreview[$id]['result'] === 'prepared';
        }
        $this->bulkTicketIds = array_values(array_diff($this->bulkTicketIds, array_keys(array_filter($this->bulkReminderPreview, fn ($row) => $row['result'] !== 'prepared'))));
        $this->bulkVerified = false;
        $this->notice = __(':count emails accepted for sending. Review each remaining outcome; nothing is retried automatically.', ['count' => $accepted]);
        $this->problem = '';
    }

    public function recordBulkManualSent(int $ticketId): void
    {
        $row = $this->bulkReminderPreview[$ticketId] ?? null;
        abort_unless($row && $row['result'] === 'prepared', 422);
        try {
            app(Reminders::class)->recordManualSent(ReminderRule::findOrFail($row['rule_id']));
            $this->bulkReminderPreview[$ticketId]['result'] = 'manual';
            $this->bulkReminderPreview[$ticketId]['eligible'] = false;
            $this->bulkReminderPreview[$ticketId]['reason'] = __('Recorded as sent manually. The application did not send it or verify delivery.');
            $this->bulkTicketIds = array_values(array_diff($this->bulkTicketIds, [$ticketId]));
            $this->bulkVerified = false;
            $this->problem = '';
            $this->notice = __('Manual sending recorded for :ticket. Continue with the next reminder.', ['ticket' => $row['identifier']]);
            $this->dispatch('bulk-reminder-completed', id: $ticketId);
        } catch (ReminderBlocked $exception) {
            $this->problem = $exception->getMessage();
        }
    }

    public function remindBulkTomorrow(int $ticketId): void
    {
        $row = $this->bulkReminderPreview[$ticketId] ?? null;
        abort_unless($row && $row['result'] === 'prepared', 422);
        $rule = ReminderRule::findOrFail($row['rule_id']);
        if ($rule->sent_at || DB::table('deliveries')->where('reminder_rule_id', $rule->id)->exists()) {
            $this->problem = (new ReminderBlocked('already_dispatched'))->getMessage();

            return;
        }
        $date = Reminders::workingDate(now()->timezone('Africa/Kigali')->addDay()->setTime(9, 0))->utc();
        $rule->update(['due_at' => $date]);
        $this->bulkReminderPreview[$ticketId]['due_at'] = $date->toIso8601String();
        Workspace::record('Updated follow-up', $row['identifier'], 'Local only', ['rule' => $rule->id, 'due_at' => $date->toIso8601String()], 'follow-up:'.$rule->id.':'.$date->getTimestamp());
        $this->problem = '';
        $this->notice = __('Saved as Not sent. Your next check is :date Kigali; no email is scheduled.', ['date' => $date->timezone('Africa/Kigali')->translatedFormat('d M, H:i')]);
    }

    public function selectAiTickets(int $limit = 20): void
    {
        abort_unless($limit >= 1 && $limit <= 20, 422);
        $this->aiTicketIds = $this->ticketQuery()->paginate(20)->take($limit)->pluck('id')->all();
    }

    public function showActionTickets(bool $preserveReminded = false): void
    {
        if ($this->aiTab === 'labels') {
            unset($this->filters['reviewLabel']);
            if (! $preserveReminded) {
                $this->includeReminded = false;
            }
            $this->reviewLabelPreview = [];
            $this->aiTicketIds = $this->aiActionIds = [];
        }
        $this->aiTab = 'analyze';
    }

    public function prepareAiReview(): void
    {
        $this->validate(['aiTicketIds' => 'required|array|min:1|max:20', 'aiTicketIds.*' => 'required|integer|distinct', 'aiProvider' => 'required|in:codex,openai']);
        if ($this->aiProvider === 'openai' && empty(Integration::find('openai')?->secrets['api_key'])) {
            $this->problem = 'Add and verify an OpenAI API key in Settings, or use the Codex handoff.';

            return;
        }
        if ($this->analysisModel !== '') {
            $this->validate(['analysisModel' => ['required', Rule::in(array_column(app(AiReviews::class)->models($this->aiProvider), 'id'))]]);
        }
        $review = app(AiReviews::class)->prepare(array_map('intval', $this->aiTicketIds), $this->aiProvider, $this->analysisModel ?: null);
        $this->aiReviewId = $review->id;
        $this->assistantReviewId = $review->id;
        $this->aiTab = 'analyze';
        $this->aiImport = '';
        if ($review->state !== 'prepared' || ($this->aiProvider === 'codex' && ! $review->wasRecentlyCreated)) {
            $this->problem = '';
            $this->notice = __('Reused the saved analysis for unchanged tickets and model. No additional AI request was queued.');

            return;
        }
        if ($this->aiProvider === 'openai') {
            AnalyzeTickets::dispatch($review->id);
            $this->problem = '';
            $this->notice = 'AI analysis queued. Selected ticket text will be sent to OpenAI; suggestions return here without changing YouTrack.';
        } else {
            $this->problem = '';
            $this->notice = 'Codex review prepared. Open the task; results return automatically for your review. Manual import remains available if the local connection is unavailable.';
        }
    }

    public function openActionNotification(int $id): void
    {
        $proposal = Proposal::whereIn('data->origin', ['ai-review', 'manual-action'])->findOrFail($id);
        Workspace::put('action_seen:'.auth()->id(), array_values(array_unique([...Workspace::preference('action_seen:'.auth()->id(), []), $proposal->id.':'.$proposal->state])));
        $this->redirectRoute('workspace.proposal', ['reference' => $proposal->id], navigate: true);
    }

    public function openAiReview(string $id): void
    {
        $review = AiReview::findOrFail($id);
        $this->aiReviewId = $review->id;
        $this->assistantReviewId = $review->id;
        $this->aiProvider = $review->provider;
        $this->analysisModel = $review->input['model'] ?? '';
        $this->aiTab = 'analyze';
        $this->aiImport = '';
        Workspace::put('ai_seen:'.auth()->id(), array_values(array_unique([...Workspace::preference('ai_seen:'.auth()->id(), []), $review->id.':'.$review->state])));
    }

    public function openAiCodex(): void
    {
        $review = AiReview::findOrFail($this->aiReviewId);
        $this->dispatch('open-codex', url: app(AiReviews::class)->codexLink($review));
    }

    public function refineAiReview(): void
    {
        $this->validate(['assistantQuestion' => 'required|string|min:3|max:3000', 'aiProvider' => 'required|in:codex,openai']);
        if ($this->analysisModel !== '') {
            $this->validate(['analysisModel' => ['required', Rule::in(array_column(app(AiReviews::class)->models($this->aiProvider), 'id'))]]);
        }
        $parent = AiReview::findOrFail($this->aiReviewId);
        abort_if(isset($parent->input['purpose']), 422);
        $review = app(AiReviews::class)->prepare(array_column($parent->input['tickets'], 'id'), $this->aiProvider, $this->analysisModel ?: null, false, $this->assistantQuestion, $parent);
        $this->aiReviewId = $review->id;
        $this->assistantReviewId = $review->id;
        if ($review->wasRecentlyCreated && $review->provider === 'openai') {
            AnalyzeTickets::dispatch($review->id);
        } elseif ($review->provider === 'codex' && $review->state === 'prepared') {
            $this->dispatch('open-codex', url: app(AiReviews::class)->codexLink($review));
        }
        $this->assistantQuestion = '';
        $this->problem = '';
        $this->notice = __('Feedback saved as a new revision. Previous findings and proposals are preserved.');
    }

    public function downloadAiReview()
    {
        $review = AiReview::findOrFail($this->aiReviewId);

        return response()->streamDownload(fn () => print (json_encode(['instructions' => app(AiReviews::class)->instructions(), 'input' => app(AiReviews::class)->context($review), 'return' => ['url' => url('/local-agent/reviews/'.$review->id.'/result'), 'token_file' => Workspace::preference('dashboard_host_path') ? rtrim(Workspace::preference('dashboard_host_path'), '/').'/storage/app/private/local-agent-token' : null]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 'ticket-review-'.$review->id.'.json', ['Content-Type' => 'application/json']);
    }

    public function importAiReview(): void
    {
        $this->validate(['aiImport' => 'required|string|max:500000']);
        try {
            $json = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($this->aiImport));
            $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($result)) {
                throw new \JsonException;
            }
        } catch (\JsonException) {
            $this->addError('aiImport', __('Paste the complete JSON object returned by Codex. Nothing was imported.'));

            return;
        }
        $review = AiReview::findOrFail($this->aiReviewId);
        abort_unless($review->provider === 'codex', 422);
        app(AiReviews::class)->import($review, $result);
        $this->aiImport = '';
        $this->aiTab = 'suggestions';
        $this->assistantReviewId = null;
        $this->problem = '';
        $this->dispatch('desk-saved', models: ['aiImport']);
        $this->notice = 'Suggestions saved for review. Nothing was changed in YouTrack.';
    }

    public function selectAiActions(): void
    {
        $this->aiActionIds = $this->aiActionsQuery()->paginate(20, pageName: 'actionsPage')->getCollection()->where('state', 'draft')->pluck('id')->all();
    }

    public function prepareManualActions(): void
    {
        $changes = array_filter(['Status' => $this->manualStatus, 'Priority' => $this->manualPriority, 'Assignee' => $this->manualAssignee], fn ($value) => $value !== '');
        $count = app(AiReviews::class)->manual(array_map('intval', $this->aiTicketIds), $changes, $this->manualReason, $this->manualTag ? ['id' => $this->manualTag, 'operation' => $this->manualTagOperation] : null);
        $this->aiTab = 'suggestions';
        $this->showManualActions = false;
        $this->aiStateFilter = 'draft';
        $this->aiOrigin = '';
        $this->aiConfidence = '';
        $this->aiFieldFilter = '';
        $this->problem = '';
        $this->dispatch('desk-saved', models: ['manualReason', 'manualStatus', 'manualPriority', 'manualAssignee', 'manualTag', 'manualTagOperation']);
        $this->notice = __(':count manual proposals prepared. Existing identical drafts and unchanged values were skipped. Nothing was published.', ['count' => $count]);
    }

    public function reviewAiBulk(): void
    {
        $this->validate(['aiActionIds' => 'required|array|min:1|max:60', 'aiActionIds.*' => 'integer|distinct', 'aiBulkMode' => 'required|in:both,status,priority,assignee,tags']);
        $this->aiBulkConfirmed = false;
        $this->showAiBulk = true;
    }

    public function applyAiBulk(): void
    {
        $this->validate(['aiBulkConfirmed' => 'accepted']);
        abort_unless($this->showAiBulk, 422);
        $outcomes = app(AiReviews::class)->apply(array_map('intval', $this->aiActionIds), $this->aiBulkMode);
        $refreshPending = Proposal::whereIn('id', $this->aiActionIds)->where('state', 'applied')->get(['result'])->contains(fn ($proposal) => $proposal->sourceRefreshPending());
        $this->showAiBulk = false;
        $this->aiActionIds = [];
        if ($this->aiTab === 'labels') {
            $this->reviewLabelPreview = [];
            $this->aiTicketIds = [];
            $this->aiTab = 'suggestions';
            $this->aiStateFilter = '';
            unset($this->filters['reviewLabel']);
        }
        $applied = count(array_filter($outcomes, fn ($state) => $state === 'applied'));
        $remaining = count($outcomes) - $applied;
        $this->notice = '';
        if ($refreshPending) {
            $this->problem = __('YouTrack accepted changes, but some local tickets could not refresh. Open their recorded outcomes and refresh the local ticket without publishing again.');
        } elseif ($remaining) {
            $this->problem = __(':applied tickets updated; :remaining need review. Check each recorded outcome before retrying.', compact('applied', 'remaining'));
        } else {
            $this->problem = '';
            $this->notice = __(':applied tickets updated in YouTrack. Reporter acceptance was not inferred.', compact('applied'));
        }
        if ($applied) {
            $this->refreshSources(true);
        }
    }

    public function refreshAiOutcome(int $id): void
    {
        $suggestion = Proposal::whereIn('data->origin', ['ai-review', 'manual-action'])->findOrFail($id);
        $result = json_decode($suggestion->result ?? '', true);
        $batch = ! empty($result['batch_id']) ? Proposal::where('data->origin', 'ai-batch')->find($result['batch_id']) : null;
        if (! $batch || ! in_array($id, $batch->data['suggestion_ids'] ?? [], true)) {
            $this->problem = 'The saved bulk outcome could not be matched. Review it in Drafts; no external action was attempted.';

            return;
        }
        $suggestion->update(['state' => $batch->state, 'result' => json_encode(['batch_id' => $batch->id, 'outcome' => $batch->result])]);
        $this->problem = '';
        $this->notice = 'Saved bulk outcome refreshed. No external action was attempted.';
    }

    public function refreshPublishedTicket(int $id): void
    {
        $proposal = Proposal::findOrFail($id);
        $result = json_decode($proposal->result ?? '', true) ?: [];
        if (isset($result['batch_id'])) {
            $proposal = Proposal::where('data->origin', 'ai-batch')->findOrFail($result['batch_id']);
            abort_unless(in_array($id, $proposal->data['suggestion_ids'] ?? [], true), 422);
        }
        $refreshed = app(Proposals::class)->refreshSource($proposal);
        if (($proposal->data['origin'] ?? '') === 'ai-batch') {
            Proposal::whereIn('id', $proposal->data['suggestion_ids'])->where('state', 'applied')->update(['result' => json_encode(['batch_id' => $proposal->id, 'outcome' => $proposal->result])]);
        }
        $this->notice = '';
        $this->problem = '';
        if ($refreshed) {
            $this->notice = __('Local ticket refreshed from YouTrack. Lists and counts now use the latest source. Nothing was published again.');
            $this->refreshSources(true);
        } else {
            $this->problem = __('The action is already applied in YouTrack. Local refresh failed; retry Refresh local ticket. This does not publish again.');
        }
    }

    public function dismissAiAction(int $id): void
    {
        $proposal = Proposal::whereKey($id)->whereIn('data->origin', ['ai-review', 'manual-action'])->where('state', 'draft')->first();
        if ($proposal) {
            $proposal->update(['state' => 'dismissed']);
            if (($proposal->data['origin'] ?? '') === 'ai-review') {
                Workspace::record('Reviewed AI suggestion', Ticket::findOrFail($proposal->ticket_id)->identifier, 'Dismissed locally', ['proposal' => $id], 'ai-reviewed:'.$id);
            }
        }
        $this->aiActionIds = array_values(array_diff($this->aiActionIds, [$id]));
        $this->problem = '';
        $this->notice = 'Suggestion dismissed locally. Nothing was changed in YouTrack.';
    }

    public function logout(): void
    {
        auth()->guard('web')->logout();
        session()->invalidate();
        session()->regenerateToken();
        $this->redirectRoute('login', navigate: true);
    }

    public function checkEmailReminder(): void
    {
        $this->saveEmailReminder();
        if ($this->getErrorBag()->isNotEmpty() || ! $this->emailReminderId) {
            return;
        }
        try {
            app(Reminders::class)->checkBeforeSending(ReminderRule::findOrFail($this->emailReminderId));
            $this->problem = '';
            $this->notice = 'Checks passed: no recent recorded send or current YouTrack/linked-email reply blocks this reminder. This is a point-in-time check; send through Gmail rechecks immediately before sending. Unlinked mailbox messages cannot be checked.';
        } catch (ReminderBlocked $exception) {
            $this->problem = $exception->getMessage();
        }
    }

    public function dismissFeedback(): void
    {
        $this->notice = $this->problem = '';
        $this->resetValidation();
        session()->forget('integration_error');
    }

    public function refreshSources(bool $afterPublication = false): void
    {
        SyncWorkspace::dispatch(true);
        if ($afterPublication) {
            $notice = $this->notice;
            $problem = $this->problem;
            if ($this->searchSource === 'live') {
                $this->runLiveSearch(false);
                $this->problem = $this->liveSearchKey ? $problem : trim($problem.' '.$this->problem);
                $this->notice = $notice;
            }
            $this->resetPage();
            $this->resetPage('actionsPage');

            return;
        }
        $this->problem = '';
        $this->notice = 'Refresh queued. Existing data stays available while the worker synchronizes.';
    }

    public function saveYouTrack(): void
    {
        $this->validate(['youtrackToken' => ['required', 'string', 'min:10', 'max:3000']]);
        Integration::updateOrCreate(['name' => 'youtrack'], ['secrets' => ['token' => $this->youtrackToken], 'status' => 'configured', 'error' => null]);
        $this->youtrackToken = '';
        $this->verifyYouTrack();
    }

    public function verifyYouTrack(): void
    {
        try {
            app(YouTrack::class)->discover();
            $this->problem = '';
            $this->notice = 'YouTrack MCP verified. Actual project fields and accessible tag colors discovered.';
        } catch (Throwable) {
            $this->problem = 'YouTrack discovery failed. Check the connection’s token and project permissions. Cached data was retained.';
            Integration::where('name', 'youtrack')->update(['status' => 'attention', 'error' => $this->problem]);
        }
    }

    public function saveCodexWorkspace(): void
    {
        $this->validate(['codexWorkspacePath' => ['nullable', 'string', 'max:2000', 'regex:~^/[^\r\n]*$~']]);
        Workspace::put('codex_workspace_path', $this->codexWorkspacePath);
        $this->problem = '';
        $this->dispatch('desk-saved', models: ['codexWorkspacePath']);
        $this->notice = 'Codex workspace saved. Investigations open in the native app; press Send there to begin.';
    }

    public function saveGoogle(): void
    {
        $this->validate(['googleClientId' => ['nullable', 'string', 'max:1000'], 'googleClientSecret' => ['nullable', 'string', 'max:3000']]);
        $integration = Integration::firstOrNew(['name' => 'gmail']);
        $secrets = $integration->secrets ?? [];
        $changed = ($this->googleClientId !== '' && $this->googleClientId !== ($secrets['client_id'] ?? '')) || ($this->googleClientSecret !== '' && $this->googleClientSecret !== ($secrets['client_secret'] ?? ''));
        if ($this->googleClientId !== '') {
            $secrets['client_id'] = trim($this->googleClientId);
        }
        if ($this->googleClientSecret !== '') {
            $secrets['client_secret'] = trim($this->googleClientSecret);
        }
        if (empty($secrets['client_id']) || empty($secrets['client_secret'])) {
            $this->addError('googleClientId', 'Enter the OAuth client ID and client secret.');

            return;
        }
        $settings = $integration->settings ?? [];
        if ($changed) {
            unset($secrets['token'], $settings['sync_run']);
            $settings['send_enabled'] = false;
            $settings['scopes'] = [];
        }
        $integration->fill(['secrets' => $secrets, 'settings' => $settings, 'status' => $changed ? 'configured' : $integration->status, 'error' => null])->save();
        $this->googleClientId = $this->googleClientSecret = '';
        $this->problem = '';
        $this->dispatch('desk-saved', models: ['googleClientId', 'googleClientSecret']);
        $this->notice = 'Google client credentials stored encrypted. Connect the mailbox when ready. No email sent.';
    }

    public function saveGmailQuery(): void
    {
        $this->validate(['gmailQuery' => ['required', 'string', 'max:1000']]);
        $integration = Integration::firstOrNew(['name' => 'gmail']);
        $settings = $integration->settings ?? [];
        $settings['query'] = trim($this->gmailQuery);
        unset($settings['sync_run']);
        $integration->fill(['settings' => $settings, 'synced_at' => null])->save();
        $this->problem = '';
        $this->dispatch('desk-saved', models: ['gmailQuery']);
        $this->notice = 'Gmail search saved. The next complete refresh starts a new preview.';
    }

    public function disconnectGmail(): void
    {
        $integration = Integration::find('gmail');
        if ($integration) {
            $secrets = $integration->secrets ?? [];
            unset($secrets['token']);
            $settings = $integration->settings ?? [];
            unset($settings['sync_run']);
            $settings['send_enabled'] = false;
            $settings['scopes'] = [];
            $integration->update(['secrets' => $secrets, 'settings' => $settings, 'status' => 'configured', 'error' => null]);
        }
        ReminderRule::where('status', 'enabled')->update(['status' => 'paused', 'reason' => 'Gmail disconnected. Review channels before resuming.']);
        $this->problem = '';
        $this->notice = 'Local Gmail tokens removed. Manual reminders and cached evidence retained. Revoke access in Google to revoke the grant itself.';
    }

    public function saveMapping(): void
    {
        $tags = array_column(Integration::find('youtrack')?->settings['tags'] ?? [], 'id');
        $this->validate(['greenTag' => ['required', Rule::in($tags)], 'blueTag' => ['required', 'different:greenTag', Rule::in($tags)], 'tagsConfirmed' => ['accepted']]);
        Workspace::put('tag_mapping', ['green' => $this->greenTag, 'blue' => $this->blueTag, 'confirmed' => true]);
        $this->problem = '';
        $this->dispatch('desk-saved', models: ['greenTag', 'blueTag', 'tagsConfirmed']);
        $this->notice = 'Existing tag conventions confirmed. No tags created or changed in YouTrack.';
    }

    public function workspaceUrl(?string $kind = null, int|string|null $reference = null, string $tab = 'overview'): string
    {
        $fields = ['standupDay', 'standupGroup', 'personalCategory', 'reminderKind', 'personalFilter', 'personalSearch', 'filters', 'searchSource', 'liveQuery', 'queue', 'search', 'status', 'priority', 'actorFilter', 'sort', 'assigneeFilter', 'reporterFilter', 'typeFilter', 'areaFilter', 'tagFilter', 'followupDays', 'includeClosed', 'includeReminded'];
        $query = array_filter($this->only($fields), fn ($value) => $value !== '' && $value !== [] && $value !== false);
        if ($this->queue !== 'standup' || $this->standupGroup === 'developers') {
            unset($query['standupGroup']);
        }
        if ($this->queue !== 'standup' || $this->standupDay === now()->timezone('Africa/Kigali')->toDateString()) {
            unset($query['standupDay']);
        }
        foreach (['reminderKind' => 'email', 'personalFilter' => 'active', 'queue' => 'all', 'sort' => 'attention', 'searchSource' => 'local', 'followupDays' => 3] as $field => $default) {
            if (($query[$field] ?? null) === $default) {
                unset($query[$field]);
            }
        }
        if ($kind === null) {
            return $this->section === 'dashboard' || ($this->queue === 'standup' && $this->section === 'tickets') ? route('dashboard', $query) : route('desk', ['section' => $this->section, ...$query]);
        }
        if (in_array($kind, ['ticket', 'new-reminder'], true) && (! is_string($reference) || ctype_digit($reference))) {
            $reference = Ticket::findOrFail((int) $reference, ['identifier'])->identifier;
        }
        $route = match ($kind) {
            'ticket' => 'workspace.ticket', 'new-reminder' => 'workspace.ticket-reminder', 'investigation' => 'workspace.investigation',
            'reminder' => 'workspace.reminder', 'personal' => 'workspace.personal', 'proposal' => 'workspace.proposal', 'request' => 'workspace.request', 'assistance' => 'workspace.assistance',
            default => abort(422),
        };

        return route($route, ['reference' => $reference ?? 'new', ...($kind === 'ticket' && $tab !== 'overview' ? ['tab' => $tab] : []), ...$query]);
    }

    public function visitWorkspace(string $kind, int|string|null $reference = null, string $tab = 'overview'): void
    {
        $this->dispatch('desk-workspace-open', url: $this->workspaceUrl($kind, $reference, $tab));
        $this->skipRender();
    }

    public function closeWorkspace(bool $single = false): void
    {
        $this->dispatch('desk-workspace-back', fallback: $this->workspaceUrl(), single: $single, notice: $this->notice);
        $this->skipRender();
    }

    public function closeRequestWorkspace(): void
    {
        if ($this->activeWorkspace !== '') {
            $this->closeWorkspace();
        } else {
            $this->showDraft = false;
        }
    }

    public function closeReminderWorkspace(): void
    {
        if ($this->activeWorkspace !== '') {
            $this->closeWorkspace();
        } else {
            $this->showEmailReminder = false;
        }
    }

    public function openTicket(int $id, string $tab = 'overview'): void
    {
        $ticket = Ticket::findOrFail($id);
        $this->ticketId = $id;
        $this->conversationOrder = 'newest';
        $this->conversationSearch = '';
        $this->ticketTab = in_array($tab, ['overview', 'conversation', 'qa', 'reminders', 'manage'], true) ? $tab : 'overview';
        $this->seenVersion = $ticket->version;
        $this->notes = $ticket->notes ?? '';
        $this->draft = $ticket->draft ?? '';
        $this->nextActor = $ticket->next_actor;
        $this->actionEvidence = $ticket->action_evidence ?? '';
        $this->impact = $ticket->impact ?? [];
        $discussion = $this->impact['discussion'] ?? [];
        $this->discussionRole = $discussion['role'] ?? 'manager';
        $this->discussionName = $discussion['name'] ?? '';
        $this->discussionEmail = $discussion['email'] ?? '';
        $this->discussionQuestion = $discussion['question'] ?? '';
        $this->discussionBrief = $discussion['brief'] ?? '';
        $this->question = __('Investigate this request, reproduce a reported issue where appropriate, and suggest the next actions with evidence.');
        $this->proposedField = 'Tags';
        $this->proposedTagOperation = 'add';
        $this->proposedValue = '';
        $this->proposedComment = '';
        $this->feedbackText = '';
        $this->feedbackAction = 'comment';
        $this->feedbackStatus = '';
        $this->feedbackProposalId = null;
        $saved = QaReport::where('ticket_id', $id)->where('mode', 'notes')->orderByDesc('updated_at')->orderByDesc('id')->first();
        $this->investigationId = $saved?->id;
        $this->investigationTitle = $saved?->report['title'] ?? __(':ticket investigation', ['ticket' => $ticket->identifier]);
        $this->pastedReport = $saved?->report['text'] ?? $saved?->report['narrative'] ?? '';
        if ($saved) {
            $this->question = $saved->report['question'] ?? $this->question;
        }
        $this->resetValidation();
        $this->dispatch('desk-loaded', models: ['notes', 'draft', 'nextActor', 'actionEvidence', 'question', 'pastedReport', 'investigationTitle', 'discussionRole', 'discussionName', 'discussionEmail', 'discussionQuestion', 'proposedField', 'proposedTagOperation', 'proposedValue']);
    }

    public function closeTicket(): void
    {
        if ($this->activeWorkspace !== '') {
            $this->closeWorkspace();

            return;
        }
        $this->ticketId = null;
    }

    public function showFirstComment(): void
    {
        $this->conversationSearch = '';
        $this->conversationOrder = 'oldest';
        $this->ticketTab = 'conversation';
    }

    public function reviewTicket(): void
    {
        $ticket = Ticket::findOrFail($this->ticketId);
        $ticket->update(['reviewed_version' => $this->seenVersion, 'reviewed_at' => now()]);
        Workspace::record('Reviewed activity', $ticket->identifier, 'Local acknowledgement', ['version' => $this->seenVersion], 'review:'.$ticket->id.':'.$this->seenVersion);
        $this->problem = '';
        $this->notice = 'Acknowledged the snapshot you opened. Later updates remain unread. YouTrack status is unchanged.';
    }

    public function prepareDiscussion(): void
    {
        $this->validate(['discussionRole' => 'required|in:reporter,manager', 'discussionName' => 'required|string|max:200', 'discussionEmail' => 'nullable|email|max:254', 'discussionQuestion' => 'required|string|min:5|max:3000']);
        $ticket = Ticket::findOrFail($this->ticketId);
        $this->discussionBrief = $this->discussionName.",\n\n".$this->discussionQuestion."\n\n[".$ticket->identifier.' '.$ticket->summary.']('.$ticket->sourceUrl().")\n\nBest regards,\nEddy";
        $impact = $ticket->impact ?? [];
        $impact['discussion'] = ['role' => $this->discussionRole, 'name' => $this->discussionName, 'email' => $this->discussionEmail, 'question' => $this->discussionQuestion, 'brief' => $this->discussionBrief];
        if (($ticket->impact ?? []) !== $impact) {
            $ticket->update(['impact' => $impact]);
            Workspace::record('Prepared discussion', $ticket->identifier, 'Local draft; not sent', ['ticket_id' => $ticket->id, 'audience' => $this->discussionRole]);
        }
        $this->impact = $impact;
        $this->dispatch('desk-saved', models: ['discussionRole', 'discussionName', 'discussionEmail', 'discussionQuestion']);
        $this->problem = '';
        $this->notice = __('Discussion saved. Copy the brief for a meeting or message. Nothing was sent.');
    }

    public function useReporterContact(): void
    {
        $ticket = Ticket::findOrFail($this->ticketId);
        $this->discussionRole = 'reporter';
        $this->discussionName = $ticket->reporter['fullName'] ?? $ticket->reporter['login'] ?? '';
        $this->discussionEmail = $ticket->reporter['email'] ?? '';
        foreach (['discussionRole', 'discussionName', 'discussionEmail'] as $model) {
            $this->dispatch('desk-dirty', model: $model, dirty: true);
        }
    }

    public function reassessTicket(): void
    {
        $this->newInvestigation();
        $this->question = __('Check whether this request is still needed. Read the latest comments, related tickets, existing examples and saved findings first. Check whether the feature or interface has changed. Reuse an existing example before asking for a new sample. Recommend closing only when the work is complete or no longer needed, with evidence. Recommend Confirmed when the next development step is clear. Ask the reporter only as a last resort for an important missing decision. Return a short, easy-English public reply and the proposed next action to this dashboard.');
        $this->savePastedReport('reassess');
        if (! $this->problem) {
            $this->visitWorkspace('investigation', $this->investigationId);
        }
    }

    public function saveLocal(): void
    {
        $ticket = Ticket::findOrFail($this->ticketId);
        $this->nextActor = Ticket::STATUS_ACTORS[$ticket->status] ?? $this->nextActor;
        $this->validate(['notes' => ['nullable', 'string', 'max:30000'], 'draft' => ['nullable', 'string', 'max:30000'], 'nextActor' => [Rule::in(['Product manager', 'Developer', 'Reporter', 'Nobody', 'Unclear'])], 'actionEvidence' => [isset(Ticket::STATUS_ACTORS[$ticket->status]) ? 'nullable' : 'required_unless:nextActor,Unclear', 'string', 'max:10000'], 'impact' => ['array']]);
        if ($ticket->next_actor !== $this->nextActor) {
            Workspace::record('Next action owner changed', $ticket->identifier, $this->nextActor, ['previous' => $ticket->next_actor, 'evidence' => $this->actionEvidence, 'snapshot' => $this->seenVersion]);
        }
        if ($this->notes !== ($ticket->notes ?? '') && trim($this->notes)) {
            PersonalReminder::updateOrCreate(['origin_key' => 'ticket-notes:'.$ticket->id], ['title' => mb_substr($ticket->identifier.' · '.$ticket->summary, 0, 255), 'notes' => $this->notes, 'due_at' => now()->timezone('Africa/Kigali')->addDay()->setTime(9, 0)->utc(), 'source_url' => route('workspace.ticket', ['reference' => $ticket->identifier]), 'status' => 'open']);
        }
        $ticket->fill(['notes' => $this->notes, 'draft' => $this->draft, 'next_actor' => $this->nextActor, 'action_evidence' => $this->actionEvidence, 'action_version' => $this->seenVersion, 'impact' => $this->impact]);
        if ($ticket->isDirty(['notes', 'draft', 'next_actor', 'action_evidence', 'impact'])) {
            Workspace::record('Saved ticket notes', $ticket->identifier, 'Local only');
        }
        $ticket->save();
        $this->dispatch('desk-saved', models: ['notes', 'draft', 'actionEvidence', 'nextActor']);
        $this->problem = '';
        $this->notice = 'Next-action evidence saved locally.';
    }

    public function togglePriorityReview(): void
    {
        $ticket = Ticket::findOrFail($this->ticketId);
        $ticket->update(['priority_review' => ! $ticket->priority_review]);
        $this->problem = '';
        $this->notice = $ticket->priority_review ? 'Flagged for priority review.' : 'Priority review flag removed.';
    }

    public function saveView(): void
    {
        $this->validate(['viewName' => ['required', 'string', 'max:80']]);
        $views = Workspace::preference('saved_views', []);
        $views[$this->viewName] = ['filters' => $this->filters, 'searchSource' => $this->searchSource, 'liveQuery' => $this->liveQuery, 'queue' => $this->queue, 'search' => $this->search, 'status' => $this->status, 'priority' => $this->priority, 'actorFilter' => $this->actorFilter, 'sort' => $this->sort, 'assigneeFilter' => $this->assigneeFilter, 'reporterFilter' => $this->reporterFilter, 'typeFilter' => $this->typeFilter, 'areaFilter' => $this->areaFilter, 'tagFilter' => $this->tagFilter, 'followupDays' => $this->followupDays, 'includeClosed' => $this->includeClosed, 'includeReminded' => $this->includeReminded];
        Workspace::put('saved_views', $views);
        $this->problem = '';
        $this->notice = 'View saved.';
        $this->dispatch('desk-saved', models: ['viewName']);
    }

    public function loadView(string $name): void
    {
        $this->resetFilters();
        foreach (Workspace::preference('saved_views', [])[$name] ?? [] as $key => $value) {
            if (in_array($key, ['filters', 'searchSource', 'liveQuery', 'queue', 'search', 'status', 'priority', 'actorFilter', 'sort', 'assigneeFilter', 'reporterFilter', 'typeFilter', 'areaFilter', 'tagFilter', 'followupDays', 'includeClosed', 'includeReminded'], true)) {
                $this->$key = $value;
            }
        }
        $this->aiTicketIds = $this->aiActionIds = [];
        if ($this->searchSource === 'live') {
            $this->runLiveSearch();
        }
        $this->resetPage();
    }

    public function closeReader(): void
    {
        if ($this->activeWorkspace !== '') {
            $this->closeWorkspace();

            return;
        }
        $this->messageId = $this->proposalId = null;
        $this->mailSeenIds = [];
    }

    public function openMail(int $id): void
    {
        $message = MailMessage::findOrFail($id);
        $this->messageId = $id;
        try {
            app(Gmail::class)->thread($message->thread_id);
        } catch (Throwable) {
            $this->problem = 'Showing cached conversation. Gmail could not refresh the thread; connect or reconnect in Settings.';
        }
        $this->mailSeenIds = MailMessage::where('thread_id', $message->thread_id)->pluck('remote_id')->all();
    }

    public function reviewMail(): void
    {
        Workspace::put('reviewed_mail_ids', array_values(array_unique(array_merge(Workspace::preference('reviewed_mail_ids', []), $this->mailSeenIds))));
        $this->problem = '';
        $this->notice = 'Acknowledged only the messages in the thread snapshot you opened. Later messages remain unread.';
    }

    public function selectMail(int $id): void
    {
        $message = MailMessage::findOrFail($id);
        $message->update(['selected' => ! $message->selected]);
        $this->problem = '';
        $this->notice = $message->selected ? 'Selected for product intake. Your mailbox is unchanged.' : 'Removed from product intake. Your mailbox is unchanged.';
    }

    public function createDraft(?int $mailId = null): void
    {
        $this->resetValidation();
        $this->ticketId = null;
        $this->showEmailReminder = false;
        $this->proposalId = null;
        $this->requestParts = [];
        $this->reset('intakeInvestigationType', 'intakeTicketId', 'intakePublicText', 'intakeEditing');
        $this->requestOriginal = '';
        $this->intakeSourceId = null;
        $this->showDraft = true;
        $this->messageId = $mailId;
        if ($mailId) {
            $message = MailMessage::findOrFail($mailId);
            if (! $message->selected) {
                $this->problem = 'Select this message as a relevant product request first.';
                $this->showDraft = false;

                return;
            }
            if (Proposal::where('mail_message_id', $mailId)->whereIn('state', ['draft', 'applying', 'uncertain', 'applied'])->exists()) {
                $this->problem = 'This message already has a proposal. Review it in Drafts to avoid creating a duplicate.';
                $this->showDraft = false;

                return;
            }
            $this->requestSummary = $message->subject;
            $this->requestDescription = $message->body;
            $this->requester = $message->sender;
            $this->source = 'Gmail message '.$message->remote_id.' · Message-ID: '.($message->message_id ?? 'Unknown').' · https://mail.google.com/mail/u/0/#all/'.$message->thread_id;
        } else {
            $this->requestSummary = $this->requester = $this->source = '';
            $this->requestDescription = '';
        }
        $this->duplicates = [];
        $this->duplicatesReviewed = false;
        $this->duplicateSearchHash = null;
        $this->dispatch('desk-loaded', models: ['requestSummary', 'requestDescription', 'requester', 'source', 'requestPriority', 'requestType', 'requestParts']);
    }

    public function discardRequestDraft(): void
    {
        $this->reset('intakeInvestigationType', 'intakeTicketId', 'intakePublicText', 'intakeEditing', 'requestSummary', 'requestDescription', 'requester', 'source', 'requestPriority', 'requestType', 'requestParts', 'requestOriginal', 'intakeSourceId', 'eml', 'showDraft');
        $this->resetValidation();
        $this->dispatch('desk-saved', models: ['requestSummary', 'requestDescription', 'requester', 'source', 'requestPriority', 'requestType', 'requestParts']);
        $this->problem = '';
        $this->notice = __('Unsaved draft discarded. Saved drafts and original sources were kept.');
        if ($this->activeWorkspace === 'request') {
            session()->flash('desk_notice', $this->notice);
            $this->closeWorkspace();
        }
    }

    public function storeImage(): array
    {
        $this->validate(['pastedImage' => ['required', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:10240']]);
        $result = Workspace::image($this->pastedImage);
        $this->pastedImage->delete();
        $this->pastedImage = null;

        return $result;
    }

    public function importEml(): void
    {
        $this->validate(['eml' => ['required', 'file', 'max:10240', 'extensions:eml']]);
        $message = (new MailMimeParser)->parse(fopen($this->eml->getRealPath(), 'r'), false);
        $this->requestSummary = $message->getHeaderValue('subject') ?: '(Imported email)';
        $this->requester = $message->getHeader('from')?->getRawValue() ?? '';
        $this->requestDescription = $message->getTextContent() ?: strip_tags($message->getHtmlContent() ?: '');
        $this->requestParts = [];
        $this->source = 'Imported .eml · Message-ID: '.($message->getHeaderValue('message-id') ?: 'Unknown');
        $existing = $message->getHeaderValue('message-id') ? DB::table('intake_sources')->where('reference', $this->source)->first(['id', 'text']) : null;
        if ($existing) {
            $this->intakeSourceId = $existing->id;
            $this->requestDescription = $existing->text;
            $this->requestOriginal = $existing->text;
            $this->dispatch('desk-loaded', models: ['requestSummary', 'requestDescription', 'requester', 'source']);
            $this->eml->delete();
            $this->eml = null;
            $this->problem = '';
            $this->notice = __('This email was already imported. Its original source and attachments were reused.');
            $proposal = Proposal::where('intake_source_id', $existing->id)->oldest('id')->value('id');
            if ($proposal) {
                $this->showDraft = false;
                $this->openProposal($proposal);
                $this->redirectRoute('workspace.proposal', ['reference' => $proposal], navigate: true);
            }

            return;
        }
        $attachments = [];
        $images = [];
        foreach ($message->getAllAttachmentParts() as $part) {
            $bytes = $part->getBinaryContentStream()?->getContents() ?? '';
            $name = Str::limit($part->getFilename() ?: 'attachment', 255, '');
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $attachments[] = ['name' => $name, 'mime' => $mime, 'size' => strlen($bytes)];
            if (in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true) && @getimagesizefromstring($bytes)) {
                $id = (string) Str::uuid();
                $images[] = ['id' => $id, 'name' => $name, 'mime' => $mime, 'content' => $bytes, 'created_at' => now()];
                $this->requestDescription .= "\n\n![".str_replace(['[', ']'], ['', ''], $name).'](/media/'.$id.')';
            }
        }
        if ($images) {
            DB::table('draft_images')->insert($images);
        }
        $this->intakeSourceId = (string) Str::uuid();
        DB::table('intake_sources')->insert(['id' => $this->intakeSourceId, 'subject' => $this->requestSummary, 'sender' => $this->requester, 'reference' => $this->source, 'text' => $this->requestDescription, 'raw_email' => $this->eml->getContent(), 'attachments' => json_encode($attachments), 'created_at' => now()]);
        $this->eml->delete();
        $this->eml = null;
        $this->duplicateSearchHash = null;
        $this->requestOriginal = $this->requestDescription;
        $this->notice = __('Email and attachments saved locally. Choose the investigation type before continuing.');
        $this->dispatch('desk-loaded', models: ['requestSummary', 'requestDescription', 'requester', 'source']);
    }

    private function intakeQuestion(string $type): string
    {
        return __(match ($type) {
            'requirements' => 'Compare the requested change with current behavior. Identify the exact need, affected screens, existing functionality and clear acceptance criteria. A change request can be valid without a current error.',
            'reassess' => 'Check whether this request is still needed. Compare the documents, current interface, related tickets and existing examples. Recommend no ticket if evidence shows no work remains.',
            'verify' => 'Verify the reported fix against the original request, record and role. Record each required check and any remaining issue. Keep local and production evidence separate.',
            'custom' => 'Investigate the question described in this source. Record the exact steps, URLs, evidence and one useful next action.',
            default => 'Reproduce the reported issue using the email, documents, exact records and role. Record steps, URLs, expected and actual behavior and screenshots. Do not call an untested claim a reproduced issue.',
        });
    }

    public function startIntakeInvestigation(?int $proposalId = null): void
    {
        $this->validate(['intakeInvestigationType' => ['required', Rule::in(array_keys(self::INTAKE_INVESTIGATIONS))]]);
        $draft = null;
        if ($proposalId !== null) {
            $draft = Proposal::findOrFail($proposalId);
            abort_unless($this->proposalId === $draft->id && $draft->kind === 'create', 422);
            $this->saveProposal();
            if ($this->problem) {
                return;
            }
            $draft->refresh();
            $original = $draft->intake_source_id ? DB::table('intake_sources')->where('id', $draft->intake_source_id)->first(['id', 'text']) : null;
            $this->intakeSourceId = $original?->id;
            $this->requestOriginal = $original?->text ?: $this->proposalText;
            $this->requestSummary = $this->proposalSummary;
            $this->requestDescription = $this->proposalText;
            $this->requester = $this->proposalRequester;
            $this->source = $this->proposalSource;
            $this->messageId = $draft->mail_message_id;
            $this->requestParts = [];
            $fields = collect(Integration::find('youtrack')?->settings['fields'] ?? []);
            foreach (['Priority' => 'requestPriority', 'Request type' => 'requestType'] as $name => $property) {
                $field = $fields->firstWhere('field.name', $name);
                $value = collect($draft->data['customFields'] ?? [])->firstWhere('id', $field['id'] ?? '')['value']['id'] ?? null;
                $this->$property = collect($field['bundle']['values'] ?? [])->firstWhere('id', $value)['name'] ?? ($name === 'Priority' ? 'Normal' : '');
            }
        }
        $this->validate(['requestSummary' => 'required|string|min:3|max:255', 'requestDescription' => 'nullable|string|max:50000', 'requester' => 'required|string|max:1000', 'source' => 'nullable|string|max:2000', 'intakeTicketId' => 'nullable|integer|exists:tickets,id']);
        if (! trim($this->requestDescription) && ! $this->intakeSourceId) {
            $this->addError('requestDescription', __('Paste the request or import an email with its documents first.'));

            return;
        }
        if (! $this->intakeSourceId) {
            $message = $this->messageId ? MailMessage::findOrFail($this->messageId) : null;
            $this->intakeSourceId = (string) Str::uuid();
            DB::table('intake_sources')->insert(['id' => $this->intakeSourceId, 'subject' => $this->requestSummary, 'sender' => $this->requester, 'reference' => $this->source, 'text' => $this->requestOriginal ?: $this->requestDescription, 'attachments' => json_encode(array_map(fn ($item) => array_merge($item, ['mail_message_id' => $message->id]), $message?->attachments ?? [])), 'created_at' => now()]);
        }
        $target = $this->intakeTicketId !== '' ? Ticket::findOrFail($this->intakeTicketId) : null;
        $context = ['investigate' => true, 'investigation_type' => $this->intakeInvestigationType, 'source_id' => $this->intakeSourceId, 'text' => $this->requestDescription, 'title' => $this->requestSummary, 'requester' => $this->requester, 'source' => $this->source, 'message' => $this->messageId, 'priority' => $this->requestPriority, 'type' => $this->requestType, 'reviewed_parts' => $this->requestParts, 'target' => $target ? ['id' => $target->id, 'identifier' => $target->identifier, 'summary' => $target->summary, 'version' => $target->version, 'baseline' => $target->payload] : null];
        if ($draft) {
            $context['proposal_id'] = $draft->id;
            $context['proposal_version'] = hash('sha256', json_encode(collect($draft->data)->except(['duplicates_reviewed'])->all()));
        }
        $parent = ! empty($draft?->data['intake_review_id']) ? AiReview::find($draft->data['intake_review_id']) : null;
        $review = app(AiReviews::class)->prepareAssistance('intake', $context, 'codex', $this->intakeQuestion($this->intakeInvestigationType), parent: $parent);
        if ($review->wasRecentlyCreated) {
            Workspace::record('Prepared email investigation', $this->requestSummary, 'Local only', ['review' => $review->id, 'source_id' => $this->intakeSourceId]);
        }
        $this->dispatch('desk-saved', models: ['intakeInvestigationType', 'intakeTicketId', 'requestSummary', 'requestDescription', 'requester', 'source', 'requestPriority', 'requestType', 'requestParts']);
        $this->redirectRoute('workspace.assistance', ['reference' => $review->id], navigate: true);
    }

    public function prepareIntakeOutcome(): void
    {
        $review = AiReview::findOrFail($this->assistantReviewId);
        if (! app(AiReviews::class)->intakeReady($review) || $this->intakeInvestigationType !== ($review->input['context']['investigation_type'] ?? '')) {
            $this->problem = __('Complete the chosen investigation type before preparing a ticket action. API wording alone is not verification.');

            return;
        }
        $this->validate(['intakePublicText' => 'required|string|min:3|max:30000']);
        $context = $review->input['context'];
        $report = $review->result['report'];
        try {
            app(Handoffs::class)->validatePublicText($this->intakePublicText, $report);
            if (! empty($context['target'])) {
                $ticket = Ticket::findOrFail($context['target']['id']);
                app(YouTrack::class)->importMatches([$ticket->remote_id]);
                $ticket->refresh();
                if ($ticket->version !== $context['target']['version']) {
                    $this->problem = __('The existing ticket changed after this investigation. Review it and run a new revision; saved findings are preserved.');

                    return;
                }
                $status = collect(collect(Integration::find('youtrack')?->settings['fields'] ?? [])->firstWhere('field.name', 'Status')['bundle']['values'] ?? [])->firstWhere('name', 'Confirmed');
                if (! $status) {
                    $this->problem = __('Refresh YouTrack discovery before preparing the Confirmed status. Your case is saved.');

                    return;
                }
                $proposal = Proposal::where('data->intake_review_id', $review->id)->whereIn('state', ['draft', 'failed', 'conflict', 'applying', 'uncertain', 'applied'])->first();
                if (! $proposal) {
                    $proposal = DB::transaction(function () use ($ticket, $report, $context, $review, $status) {
                        $qa = app(Handoffs::class)->import($ticket, array_merge($report, ['source_version' => $ticket->version]));
                        $qa->update(['report' => array_merge($qa->report, ['screenshots' => $report['screenshots'] ?? [], 'text' => $review->result['summary'], 'title' => $context['title'], 'intake_review_id' => $review->id])]);
                        $proposal = app(Handoffs::class)->prepareFeedback($qa, $this->intakePublicText, 'comment', $status['id']);
                        $proposal->update(['intake_source_id' => $context['source_id'], 'data' => array_merge($proposal->data, ['intake_review_id' => $review->id])]);

                        return $proposal;
                    });
                }
            } else {
                $proposal = Proposal::where('data->intake_review_id', $review->id)->first();
                if (! $proposal && ! empty($context['proposal_id'])) {
                    $draft = Proposal::find($context['proposal_id']);
                    if (! $draft || $draft->kind !== 'create' || ! in_array($draft->state, Proposal::DELETABLE_STATES, true)) {
                        $this->problem = __('The source draft is no longer editable. Your findings are saved. Open the source draft or its recorded outcome before continuing.');

                        return;
                    }
                    if (! hash_equals($context['proposal_version'], hash('sha256', json_encode(collect($draft->data)->except(['duplicates_reviewed'])->all())))) {
                        $this->problem = __('The source draft changed after this investigation. Your newer edits and findings were kept. Start a new investigation from the latest draft before replacing its wording.');

                        return;
                    }
                    $data = array_merge($draft->data, ['intake_review_id' => $review->id, 'summary' => $review->result['summary'], 'description' => $this->intakePublicText, 'duplicates_reviewed' => false]);
                    $updated = Proposal::whereKey($draft->id)->whereIn('state', Proposal::DELETABLE_STATES)->where('data', $draft->getRawOriginal('data'))->update(['intake_source_id' => $context['source_id'], 'data' => json_encode($data)]);
                    if (! $updated) {
                        $this->problem = __('The source draft changed while saving. Your findings were kept. Open the latest draft and try again.');

                        return;
                    }
                    $proposal = $draft->fresh();
                }
                $proposal ??= Proposal::create(['intake_source_id' => $context['source_id'], 'mail_message_id' => $context['message'] ?? null, 'kind' => 'create', 'state' => 'draft', 'data' => ['intake_review_id' => $review->id, 'summary' => $review->result['summary'], 'description' => $this->intakePublicText, 'requester' => $context['requester'], 'source' => $context['source'], 'reference' => (string) Str::uuid(), 'duplicates_reviewed' => false, 'customFields' => $this->requestFields($context['priority'] ?? 'Normal', $context['type'] ?? '')]]);
            }
            if (($proposal->data['description'] ?? $proposal->data['text'] ?? '') !== $this->intakePublicText) {
                $this->problem = __('A draft from these findings already has different wording. Continue editing in Drafts. Your case wording has been kept.');

                return;
            }
            Workspace::record('Prepared ticket draft', $context['title'], 'Local only', ['review' => $review->id, 'proposal' => $proposal->id, 'draft_count' => ! empty($context['proposal_id']) && empty($context['target']) ? 0 : 1], 'intake-draft:'.$review->id);
            $this->dispatch('desk-saved', models: ['intakePublicText']);
            $this->redirectRoute('workspace.proposal', ['reference' => $proposal->id], navigate: true);
        } catch (Throwable $exception) {
            $this->problem = __('The draft could not be prepared. Your source and findings are preserved.').' '.$exception->getMessage();
        }
    }

    public function searchDuplicates(): void
    {
        $summary = $this->proposalId ? $this->proposalSummary : $this->requestSummary;
        if (mb_strlen(trim($summary)) < 3) {
            $this->problem = 'Enter a title with at least three characters before searching.';

            return;
        }
        try {
            $this->duplicates = app(Proposals::class)->duplicates($summary);
            $this->duplicateSearchHash = hash('sha256', $summary);
            $this->duplicatesReviewed = false;
            $this->problem = '';
            $this->notice = 'Duplicate search complete. Review matches before acknowledging.';
        } catch (Throwable) {
            $this->problem = 'Duplicate search failed. Reconnect YouTrack; ticket creation stays blocked until the search succeeds.';
        }
    }

    public function suggestRequestParts(): void
    {
        $this->validate(['requestDescription' => 'required|string|max:50000']);
        $this->requestOriginal = $this->requestDescription;
        preg_match_all('/^\s*(?:#{1,4}\s*)?(?:\*\*)?(?:[A-Z]|\d+)[).:]\s*(?:\*\*)?\s*(.+)$/m', $this->requestDescription, $matches, PREG_OFFSET_CAPTURE);
        if (count($matches[0]) < 2) {
            $this->problem = '';
            $this->notice = __('No separate request headings were found. Add another draft manually or keep one ticket.');

            return;
        }
        $parts = [];
        $preamble = trim(substr($this->requestDescription, 0, $matches[0][0][1]));
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $this->requestDescription, $emails);
        $contacts = array_values(array_unique($emails[0]));
        foreach (array_slice($matches[0], 0, 10) as $index => $heading) {
            $end = $matches[0][$index + 1][1] ?? strlen($this->requestDescription);
            $body = trim(substr($this->requestDescription, $heading[1] + strlen($heading[0]), $end - $heading[1] - strlen($heading[0])));
            $title = Str::limit(trim(str_replace(['**', '__'], ['', ''], $matches[1][$index][0])), 255, '');
            $parts[] = ['selected' => true, 'title' => $title, 'description' => ($preamble ? $preamble."\n\n" : '').$body.($contacts ? "\n\n".__('Source contacts').":\n".implode("\n", $contacts) : '')];
        }
        $this->requestParts = $parts;
        $this->problem = '';
        $this->notice = __('Separate draft suggestions prepared from headings. Review each request and its contacts before saving. The original source is preserved.');
    }

    public function addRequestPart(): void
    {
        if (count($this->requestParts) >= 10) {
            $this->problem = __('Save at most ten draft requests at a time.');

            return;
        }
        if (! $this->requestParts) {
            $this->requestOriginal = $this->requestDescription;
            $this->requestParts[] = ['selected' => true, 'title' => $this->requestSummary, 'description' => $this->requestDescription];
        }
        $this->requestParts[] = ['selected' => true, 'title' => '', 'description' => ''];
    }

    public function keepSingleRequest(): void
    {
        $this->requestParts = [];
    }

    private function requestFields(string $priority, string $type): array
    {
        $fields = [];
        $discovered = collect(Integration::find('youtrack')?->settings['fields'] ?? []);
        foreach (['Priority' => $priority, 'Request type' => $type] as $name => $value) {
            $field = $discovered->first(fn ($field) => $field['field']['name'] === $name);
            $option = collect($field['bundle']['values'] ?? [])->firstWhere('name', $value);
            if ($option) {
                $fields[] = ['id' => $field['id'], '$type' => $field['issue_type'] ?? str_replace('ProjectCustomField', 'IssueCustomField', $field['$type']), 'value' => ['id' => $option['id']]];
            }
        }

        return $fields;
    }

    public function saveRequestDraft(): void
    {
        $this->validate(['requestSummary' => ['required', 'string', 'min:3', 'max:255'], 'requestDescription' => ['required', 'string', 'max:50000'], 'requester' => ['required', 'string', 'max:1000'], 'source' => ['nullable', 'string', 'max:2000']]);
        $fields = $this->requestFields($this->requestPriority, $this->requestType);
        $parts = $this->requestParts ? array_values(array_filter($this->requestParts, fn ($part) => $part['selected'] ?? false)) : [['title' => $this->requestSummary, 'description' => $this->requestDescription]];
        validator(['parts' => $parts], ['parts' => 'required|array|min:1|max:10', 'parts.*.title' => 'required|string|min:3|max:255', 'parts.*.description' => 'required|string|max:50000'])->validate();
        DB::transaction(function () use ($parts, $fields) {
            if (! $this->intakeSourceId) {
                $this->intakeSourceId = (string) Str::uuid();
                DB::table('intake_sources')->insert(['id' => $this->intakeSourceId, 'subject' => $this->requestSummary, 'sender' => $this->requester, 'reference' => $this->source, 'text' => $this->requestOriginal ?: $this->requestDescription, 'attachments' => json_encode($this->messageId ? array_map(fn ($item) => array_merge($item, ['mail_message_id' => $this->messageId]), MailMessage::findOrFail($this->messageId)->attachments ?? []) : []), 'created_at' => now()]);
            }
            $rows = [];
            foreach ($parts as $part) {
                $rows[] = ['mail_message_id' => $this->messageId, 'intake_source_id' => $this->intakeSourceId, 'kind' => 'create', 'state' => 'draft', 'data' => json_encode(['summary' => $part['title'], 'description' => $part['description'], 'requester' => $this->requester, 'source' => $this->source, 'reference' => (string) Str::uuid(), 'customFields' => $fields, 'duplicates_reviewed' => false]), 'created_at' => now(), 'updated_at' => now()];
            }
            DB::table('proposals')->insert($rows);
        });
        Workspace::record('Prepared ticket draft', $this->requestSummary, __('Local drafts prepared: :count', ['count' => count($parts)]), ['source_id' => $this->intakeSourceId, 'draft_count' => count($parts)]);
        $this->dispatch('desk-saved', models: ['requestSummary', 'requestDescription', 'requester', 'source', 'requestPriority', 'requestType', 'requestParts']);
        $this->showDraft = false;
        $this->problem = '';
        $this->notice = __(':count editable ticket drafts saved. Review duplicates and publish each separately in Drafts. Nothing was published.', ['count' => count($parts)]);
        if ($this->activeWorkspace === 'request') {
            session()->flash('desk_notice', $this->notice);
            $this->redirect(route('desk', 'reviews'), navigate: true);
        }
    }

    public function linkRequestToTicket(string $identifier): void
    {
        $proposal = Proposal::where('kind', 'create')->whereIn('state', ['draft', 'failed', 'conflict'])->findOrFail($this->proposalId);
        $ticket = Ticket::where('identifier', $identifier)->first();
        if (! $ticket) {
            $this->problem = __('Refresh YouTrack and choose an accessible ticket from Tickets.');

            return;
        }
        $this->saveProposal();
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        $proposal->update(['ticket_id' => $ticket->id, 'state' => 'linked', 'result' => json_encode(['message' => __('Original request linked locally to the existing ticket. No new ticket or comment was published.')])]);
        if ($proposal->mail_message_id) {
            MailMessage::whereKey($proposal->mail_message_id)->update(['ticket_id' => $ticket->id]);
        }
        Workspace::record('Linked request', $ticket->identifier, 'Local only', ['proposal' => $proposal->id], 'request-linked:'.$proposal->id);
        $this->problem = '';
        $this->notice = __('Original request linked locally to the existing ticket. No new ticket or comment was published.');
    }

    public function linkMail(): void
    {
        $this->validate(['linkedIdentifier' => ['required', 'regex:/^REQ-\d+$/']]);
        $ticket = Ticket::where('identifier', $this->linkedIdentifier)->first();
        if (! $ticket) {
            $this->problem = 'Refresh YouTrack and choose an accessible ticket from Tickets.';

            return;
        }
        MailMessage::findOrFail($this->messageId)->update(['ticket_id' => $ticket->id]);
        $this->problem = '';
        $this->notice = __('Email linked locally to :ticket. No YouTrack change made.', ['ticket' => $ticket->identifier]);
    }

    public function propose(): void
    {
        $this->problem = $this->notice = '';
        $this->validate(['proposedField' => ['required', Rule::in(['Tags', 'Status', 'Priority', 'Assignee'])], 'proposedValue' => ['required', 'string'], 'proposedTagOperation' => ['required', Rule::in(['add', 'remove'])]]);
        $ticket = Ticket::findOrFail($this->ticketId);
        try {
            $count = app(AiReviews::class)->manual([$ticket->id], $this->proposedField === 'Tags' ? [] : [$this->proposedField => $this->proposedValue], __('Prepared from Manage ticket.'), $this->proposedField === 'Tags' ? ['id' => $this->proposedValue, 'operation' => $this->proposedTagOperation] : null);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['proposedValue' => $exception->validator->errors()->all()]);
        }
        $this->dispatch('desk-saved', models: ['proposedField', 'proposedValue', 'proposedTagOperation']);
        $this->notice = $count ? 'Change saved to Drafts. Review it before publishing. Nothing changed in YouTrack.' : 'This change is already prepared or the ticket already has this value.';
    }

    public function proposeComment(): void
    {
        $this->validate(['proposedComment' => ['required', 'string', 'max:30000']]);
        $ticket = Ticket::findOrFail($this->ticketId);
        Proposal::create(['ticket_id' => $ticket->id, 'kind' => 'comment', 'baseline' => $ticket->payload, 'data' => ['text' => $this->proposedComment]]);
        Workspace::record('Prepared change proposals', $ticket->identifier, 'Local only', ['draft_count' => 1]);
        $this->dispatch('desk-saved', models: ['proposedComment']);
        $this->problem = '';
        $this->notice = 'Comment prepared in Drafts. Nothing sent.';
    }

    public function openProposal(int $id): void
    {
        $proposal = Proposal::find($id);
        if (! $proposal) {
            $this->proposalId = null;
            $this->problem = __('This draft is no longer available. Refresh the list.');

            return;
        }
        $this->problem = '';
        $this->proposalId = $id;
        $this->reset('intakeInvestigationType', 'intakeTicketId');
        $this->proposalText = $proposal->kind === 'create' ? $proposal->data['description'] : ($proposal->kind === 'comment' ? $proposal->data['text'] : json_encode($proposal->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->proposalSummary = $proposal->data['summary'] ?? '';
        $this->proposalRequester = $proposal->data['requester'] ?? '';
        $this->proposalSource = $proposal->data['source'] ?? '';
        $this->duplicatesReviewed = false;
        $this->duplicateSearchHash = null;
        $this->duplicates = [];
        $this->dispatch('desk-loaded', models: ['proposalText', 'proposalSummary', 'proposalRequester', 'proposalSource', 'duplicatesReviewed']);
    }

    public function deleteProposal(int $id): void
    {
        $proposal = Proposal::find($id, ['id', 'data', 'ticket_id']);
        if (! $proposal) {
            $this->problem = __('This draft is no longer available. Refresh the list.');

            return;
        }
        $deleted = DB::transaction(function () use ($proposal) {
            if (! Proposal::whereKey($proposal->id)->whereIn('state', Proposal::DELETABLE_STATES)->delete()) {
                return false;
            }
            $subject = $proposal->ticket_id ? Ticket::whereKey($proposal->ticket_id)->value('identifier') : null;
            Workspace::record('Deleted local draft', $subject ?? $proposal->data['summary'] ?? $proposal->data['display'] ?? __('Draft #:id', ['id' => $proposal->id]), 'Local only', ['proposal' => $proposal->id], 'proposal-deleted:'.$proposal->id);

            return true;
        });
        if (! $deleted) {
            $this->problem = __('Only unpublished drafts can be deleted. Published, linked and uncertain outcomes must remain in history.');

            return;
        }
        $models = [];
        if ($this->proposalId === $id) {
            $this->reset('proposalId', 'proposalText', 'proposalSummary', 'proposalRequester', 'proposalSource', 'duplicatesReviewed', 'duplicateSearchHash', 'duplicates');
            $this->resetValidation();
            $models = ['proposalText', 'proposalSummary', 'proposalRequester', 'proposalSource', 'duplicatesReviewed'];
        }
        $this->dispatch('desk-saved', models: $models, discardedId: 'proposal:'.$id);
        $this->resetPage();
        $this->problem = '';
        $this->notice = __('Draft deleted. Original sources and YouTrack tickets are unchanged.');
        if ($this->activeWorkspace === 'proposal' && $models) {
            session()->flash('desk_notice', $this->notice);
            $this->redirect(route('desk', 'reviews'), navigate: true);
        }
    }

    public function saveProposal(): void
    {
        $this->validate(['proposalText' => ['required', 'string', 'max:50000'], 'proposalSummary' => ['nullable', 'string', 'max:255'], 'proposalRequester' => ['nullable', 'string', 'max:1000'], 'proposalSource' => ['nullable', 'string', 'max:2000']]);
        $proposal = Proposal::findOrFail($this->proposalId);
        if (! in_array($proposal->state, ['draft', 'conflict', 'failed'], true)) {
            $this->problem = 'This action is already dispatched or uncertain. Reconcile its remote result first.';

            return;
        }
        $data = $proposal->data;
        if ($proposal->kind === 'create') {
            $this->validate(['proposalSummary' => ['required', 'min:3'], 'proposalRequester' => ['required']]);
            $data = array_merge($data, ['summary' => $this->proposalSummary, 'description' => $this->proposalText, 'requester' => $this->proposalRequester, 'source' => $this->proposalSource, 'duplicates_reviewed' => $this->duplicatesReviewed && hash_equals($this->duplicateSearchHash ?? '', hash('sha256', $this->proposalSummary))]);
        } elseif ($proposal->kind === 'comment') {
            $data['text'] = $this->proposalText;
        }
        $proposal->update(['data' => $data]);
        $this->dispatch('desk-saved', models: ['proposalText', 'proposalSummary', 'proposalRequester', 'proposalSource', 'duplicatesReviewed']);
        $this->problem = '';
        $this->notice = 'Draft saved. Use Publish only after reviewing the exact action.';
    }

    public function rebaseProposal(?int $feedbackId = null): void
    {
        $proposal = $feedbackId
            ? Proposal::where('ticket_id', $this->ticketId)->where('data->investigation_id', $this->investigationId)->findOrFail($feedbackId)
            : Proposal::findOrFail($this->proposalId);
        $pending = $proposal->commentChangesPending();
        if ($proposal->state !== 'conflict' && ! $pending) {
            return;
        }
        try {
            $fresh = app(YouTrack::class)->fresh(Ticket::findOrFail($proposal->ticket_id)->identifier);
            app(YouTrack::class)->importSnapshots([$fresh]);
            $proposal->update($pending ? ['baseline' => $fresh] : ['baseline' => $fresh, 'state' => 'draft', 'result' => 'Current source snapshot accepted for a new review.']);
            $this->problem = '';
            $this->notice = $pending ? __('Current ticket loaded. Check the remaining changes, then finish them. The reply will not be posted again.') : 'New source snapshot loaded. Review the proposed change again before publishing.';
        } catch (Throwable) {
            $this->problem = 'The current ticket could not be retrieved. Publishing remains blocked.';
        }
    }

    public function applyProposal(): void
    {
        $this->saveProposal();
        if ($this->problem !== '') {
            return;
        }
        try {
            $proposal = Proposal::findOrFail($this->proposalId);
            app(Proposals::class)->apply($proposal);
            $proposal->refresh();
            $this->notice = '';
            if ($proposal->state === 'applied') {
                if ($proposal->sourceRefreshPending()) {
                    $this->problem = __('The action is already applied in YouTrack. Local refresh failed; retry Refresh local ticket. This does not publish again.');
                } elseif (json_decode($proposal->result ?? '', true)['images_pending'] ?? false) {
                    $this->problem = 'The ticket was created, but some images need finishing. Use Finish images on this ticket; do not create another ticket.';
                } else {
                    $this->problem = '';
                    $this->notice = 'Published successfully in YouTrack.';
                }
                $this->refreshSources(true);
            } else {
                $this->problem = match ($proposal->state) {
                    'conflict' => 'The source ticket changed. Review the latest snapshot before publishing.',
                    'failed' => 'The proposal was not published. Review its recorded result and correct it before retrying.',
                    default => 'The sending outcome is uncertain. Inspect YouTrack for this exact action before another attempt.',
                };
            }
        } catch (Throwable) {
            $this->problem = 'Action blocked. Check the draft state, duplicate review and current YouTrack access.';
        }
    }

    public function retryProposalImages(): void
    {
        try {
            $proposal = Proposal::findOrFail($this->proposalId);
            app(Proposals::class)->retryImages($proposal);
            $this->problem = $proposal->sourceRefreshPending() ? __('The action is already applied in YouTrack. Local refresh failed; retry Refresh local ticket. This does not publish again.') : '';
            $this->notice = $this->problem === '' ? 'Images finished on the existing ticket. No new ticket created.' : '';
            $this->refreshSources(true);
        } catch (Throwable $exception) {
            $this->problem = $exception instanceof \RuntimeException ? $exception->getMessage() : 'Images could not be finished. Keep the existing ticket and review before retrying.';
        }
    }

    public function ticketFollowupUrl(?string $role = null): string
    {
        abort_unless($role === null || in_array($role, ['reporter', 'assignee'], true), 422);
        $ticket = Ticket::findOrFail($this->ticketId);
        $reminder = PersonalReminder::where('origin_key', ($role ? 'ticket-contact:'.$role.':' : 'ticket-notes:').$ticket->id)->first();
        $url = $this->workspaceUrl('personal', $reminder?->id ?? 'new');

        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query(['followupTicket' => $ticket->identifier, 'followupRole' => $role]);
    }

    public function openPersonalReminder(?int $id = null): void
    {
        $this->resetValidation();
        $this->reminderKind = 'personal';
        $this->personalReminderId = $id;
        $rule = $id ? PersonalReminder::findOrFail($id) : null;
        $this->personalTitle = $rule?->title ?? '';
        $this->personalName = $rule?->contact_name ?? '';
        $this->personalEmail = $rule?->contact_email ?? '';
        $this->personalNotes = $rule?->notes ?? '';
        $this->personalOriginKey = $rule?->origin_key;
        if (! $rule && request()->query('followupTicket')) {
            $ticket = Ticket::where('identifier', request()->query('followupTicket'))->firstOrFail();
            $this->personalTitle = mb_substr($ticket->identifier.' · '.$ticket->summary, 0, 255);
            $this->personalNotes = $ticket->notes ?? '';
            $this->personalOriginKey = 'ticket-notes:'.$ticket->id;
            if ($role = request()->query('followupRole')) {
                abort_unless(in_array($role, ['reporter', 'assignee'], true), 422);
                $person = $role === 'reporter' ? $ticket->reporter : $ticket->assignee;
                $this->personalTitle = mb_substr(__($role === 'reporter' ? 'Contact reporter' : 'Contact developer').' · '.$ticket->identifier.' · '.$ticket->summary, 0, 255);
                $this->personalName = $person['fullName'] ?? $person['login'] ?? '';
                $this->personalEmail = $person['email'] ?? '';
                $this->personalOriginKey = 'ticket-contact:'.$role.':'.$ticket->id;
            }
        }
        $this->personalMessage = $rule?->message ?? '';
        $this->personalSource = $rule?->source_url ?? (isset($ticket) ? route('workspace.ticket', ['reference' => $ticket->identifier]) : '');
        $this->personalDueAt = ($rule?->due_at ?? Reminders::workingDate(now()->timezone('Africa/Kigali')->addDay()->setTime(9, 0)))->timezone('Africa/Kigali')->format('Y-m-d\TH:i');
        $this->personalInterval = $rule?->interval_days ?? 3;
        if ($rule) {
            $seen = Workspace::preference('personal_reminder_seen', []);
            $seen[$rule->id] = $rule->attentionVersion();
            Workspace::put('personal_reminder_seen', $seen);
        }
        $this->showPersonalReminder = true;
        $this->dispatch('desk-loaded', models: ['personalTitle', 'personalName', 'personalEmail', 'personalNotes', 'personalMessage', 'personalSource', 'personalDueAt', 'personalInterval']);
    }

    public function savePersonalReminder(?string $action = null): void
    {
        abort_unless($action === null || in_array($action, ['emailed', 'contacted', 'reply', 'tomorrow', 'later', 'done', 'reopen', 'draft'], true), 422);
        abort_if($action !== null && ! $this->personalReminderId, 422);
        abort_if($action === 'draft' && str_starts_with($this->personalOriginKey ?? '', 'ticket-contact:'), 422, __('This reminder is linked to a ticket. Continue in that ticket instead.'));
        $this->validate(['personalTitle' => 'required|string|max:255', 'personalName' => 'nullable|string|max:255', 'personalEmail' => 'nullable|email|max:255', 'personalNotes' => 'nullable|string|max:30000', 'personalMessage' => 'nullable|string|max:10000', 'personalSource' => 'nullable|url:http,https|max:2000', 'personalDueAt' => 'required|date_format:Y-m-d\TH:i', 'personalInterval' => 'required|integer|min:1|max:365']);
        if ($action === 'emailed') {
            $this->validate(['personalEmail' => 'required|email|max:255']);
        }
        $created = ! $this->personalReminderId;
        $rule = DB::transaction(function () use ($action) {
            $rule = $this->personalReminderId ? PersonalReminder::findOrFail($this->personalReminderId) : ($this->personalOriginKey ? PersonalReminder::firstOrNew(['origin_key' => $this->personalOriginKey]) : new PersonalReminder);
            if (($rule->status === 'completed' && ! in_array($action, [null, 'reopen', 'draft'], true)) || ($action === 'reply' && $rule->status === 'replied') || (in_array($action, ['emailed', 'contacted'], true) && $rule->status === 'waiting' && $rule->due_at->isFuture())) {
                return $rule;
            }
            $rule->fill(['title' => trim($this->personalTitle), 'contact_name' => trim($this->personalName), 'contact_email' => trim($this->personalEmail), 'notes' => $this->personalNotes, 'message' => $this->personalMessage, 'source_url' => $this->personalSource, 'due_at' => Carbon::createFromFormat('Y-m-d\TH:i', $this->personalDueAt, 'Africa/Kigali')->startOfMinute()->utc(), 'interval_days' => $this->personalInterval]);
            $rule->status ??= 'open';
            if (in_array($action, ['emailed', 'contacted'], true)) {
                $rule->status = 'waiting';
                $rule->last_contacted_at = now();
                $rule->due_at = now()->timezone('Africa/Kigali')->addDays($this->personalInterval)->setTime(9, 0)->utc();
            } elseif ($action === 'reply') {
                $rule->status = 'replied';
                $rule->due_at = now()->startOfMinute();
            } elseif (in_array($action, ['tomorrow', 'later', 'reopen'], true)) {
                if ($action === 'reopen') {
                    $rule->status = 'open';
                }
                $rule->due_at = now()->timezone('Africa/Kigali')->addDays($action === 'later' ? $this->personalInterval : 1)->setTime(9, 0)->utc();
            } elseif ($action === 'done') {
                $rule->status = 'completed';
            }
            if (! $rule->exists || $rule->isDirty()) {
                $rule->save();
                Workspace::record(match ($action) {
                    'emailed' => 'Recorded manual email', 'contacted' => 'Recorded personal contact', 'reply' => 'Recorded personal reply', 'done' => 'Completed personal reminder', 'tomorrow', 'later' => 'Snoozed personal reminder', 'reopen' => 'Reopened personal reminder', default => 'Saved personal reminder'
                }, $rule->title, match ($action) {
                    'emailed', 'contacted' => 'Contact recorded manually; next check scheduled.', 'reply' => 'Reply recorded; review before creating a ticket.', 'done' => 'Follow-up completed.', default => 'Saved locally; nothing sent.'
                }, ['personal_reminder' => $rule->id, 'next_check' => $rule->due_at->toIso8601String(), ...(in_array($action, ['emailed', 'contacted'], true) ? ['contact' => $rule->contact_name, 'email' => $rule->contact_email, 'message' => $rule->message] : [])]);
            }

            return $rule;
        });
        $this->personalReminderId = $rule->id;
        $this->personalDueAt = $rule->due_at->timezone('Africa/Kigali')->format('Y-m-d\TH:i');
        $this->dispatch('desk-saved', models: ['personalTitle', 'personalName', 'personalEmail', 'personalNotes', 'personalMessage', 'personalSource', 'personalDueAt', 'personalInterval']);
        $this->problem = '';
        $this->notice = match ($action) {
            'emailed', 'contacted' => __('Contact recorded. Your next check is :date Kigali.', ['date' => $rule->due_at->timezone('Africa/Kigali')->translatedFormat('d M, H:i')]),
            'reply' => __('Reply recorded. Review it and prepare a ticket draft when ready.'),
            'done' => __('Personal follow-up completed.'),
            default => __('Personal follow-up saved. Nothing was sent.'),
        };
        if ($action === 'draft') {
            $this->redirect(route('workspace.request', ['reference' => 'new', 'followup' => $rule->id]), navigate: true);
        } elseif ($created) {
            $this->dispatch('desk-workspace-saved', url: $this->workspaceUrl('personal', $rule->id));
        }
    }

    public function markReminderRead(int $id): void
    {
        $rule = ReminderRule::whereJsonContains('channels', 'manual_email')->findOrFail($id);
        $seen = Workspace::preference('reminder_seen', []);
        $signature = $rule->attentionVersion(Ticket::whereKey($rule->ticket_id)->value('version') ?? '');
        if (($seen[$rule->id] ?? '') !== $signature) {
            $seen[$rule->id] = $signature;
            Workspace::put('reminder_seen', $seen);
        }
    }

    public function readReminderReply(int $id): void
    {
        $rule = ReminderRule::whereJsonContains('channels', 'manual_email')->findOrFail($id);
        abort_unless($rule->replyReceived(), 422);
        $this->markReminderRead($id);
        $this->showEmailReminder = false;
        $this->openTicket($rule->ticket_id, 'conversation');
    }

    public function openEmailReminder(?int $ticketId = null, ?int $reminderId = null): void
    {
        $this->showBulkReminders = false;
        $this->notice = $this->problem = '';
        $this->manualRecipientRole = $ticketId && (Ticket::STATUS_ACTORS[Ticket::find($ticketId)?->status ?? ''] ?? '') === 'Developer' ? 'assignee' : 'reporter';
        if ($ticketId && ! $reminderId) {
            $reminderId = ReminderRule::where('ticket_id', $ticketId)->whereIn('id', DB::table('deliveries')->whereIn('status', ['sending', 'uncertain'])->select('reminder_rule_id'))->latest('id')->value('id')
                ?? ReminderRule::where('ticket_id', $ticketId)->where('recipient_role', $this->manualRecipientRole)->whereJsonContains('channels', 'manual_email')->whereIn('status', ['scheduled', 'waiting', 'review'])->latest('id')->value('id');
        }
        $this->resetValidation();
        $this->emailReminderId = $reminderId;
        $this->manualVerified = false;
        $this->manualAnchorId = '';
        $this->manualTicketId = $ticketId ? (string) $ticketId : '';
        $this->manualToName = $this->manualToEmail = $this->manualSubject = $this->manualBody = '';
        $this->setReminderDate(3, false);
        if ($ticketId) {
            $this->updatedManualTicketId();
        }
        if ($reminderId) {
            $reminder = ReminderRule::whereJsonContains('channels', 'manual_email')->findOrFail($reminderId);
            $this->manualRecipientRole = $reminder->recipient_role ?? 'reporter';
            $this->manualTicketId = (string) $reminder->ticket_id;
            $this->manualToName = $reminder->recipient_name ?? '';
            $this->manualToEmail = $reminder->recipient_email ?? '';
            $this->manualSubject = $reminder->subject ?? '';
            $this->manualBody = $reminder->template;
            $this->manualDueAt = $reminder->due_at->timezone('Africa/Kigali')->format('Y-m-d\TH:i');
            $this->manualAnchorId = str_starts_with($reminder->request_id, 'manual:') ? '' : $reminder->request_id;
            $this->manualVerified = $reminder->identity_verified;
            $this->markReminderRead($reminder->id);
        }
        $this->showEmailReminder = true;
        $this->dispatch('desk-loaded', models: ['manualBody', 'manualSubject', 'manualToName', 'manualToEmail', 'manualDueAt', 'manualVerified']);
    }

    public function updatedManualTicketId(): void
    {
        if ($this->emailReminderId) {
            return;
        }
        $ticket = Ticket::find($this->manualTicketId);
        if (! $ticket) {
            $this->manualToName = $this->manualToEmail = $this->manualSubject = $this->manualBody = $this->manualAnchorId = '';
            $this->manualVerified = false;

            return;
        }
        $person = $ticket->getAttribute($this->manualRecipientRole) ?? [];
        $this->manualToName = $person['fullName'] ?? $person['login'] ?? '';
        $this->manualToEmail = $person['email'] ?? '';
        $this->manualSubject = Str::limit($ticket->identifier.' '.$ticket->summary, 255, '');
        $this->useReminderMessage('review', false);
        $this->notice = '';
        $this->manualVerified = false;
        $this->manualAnchorId = '';
    }

    public function useReminderMessage(string $topic, bool $trackChanges = true): void
    {
        abort_unless(in_array($topic, ['review', 'question'], true), 422);
        if ($this->emailReminderId && ReminderRule::whereKey($this->emailReminderId)->where(fn ($q) => $q->whereNotNull('sent_at')->orWhereIn('id', DB::table('deliveries')->select('reminder_rule_id')))->exists()) {
            $this->problem = 'This email has already been sent or attempted. Its message is preserved.';

            return;
        }
        $ticket = Ticket::find($this->manualTicketId);
        if (! $ticket) {
            $this->addError('manualTicketId', 'Choose a ticket before preparing the message.');

            return;
        }
        $request = $topic === 'question'
            ? 'Could you please reply to the open question on this ticket? Your answer will help us move forward. Please add your response in the ticket, or reply to this email if you need more context.'
            : ($this->manualRecipientRole === 'assignee' ? 'Please share a progress update on this ticket, including any blockers and the next step. Please add your response in the ticket:' : 'Please take a look at this ticket and add a comment confirming whether your request has been fulfilled or if anything remains to be done:');
        $this->manualBody = $this->manualToName.",\n\n".__($request)."\n\n[".$ticket->identifier.']('.$ticket->sourceUrl().') '.$ticket->summary."\n\n".__('Best regards,')."  \nEddy";
        $this->problem = '';
        $this->notice = 'Message wording updated. Review and edit it before sending.';
        if ($trackChanges) {
            $this->dispatch('desk-dirty', model: 'manualBody', dirty: true);
        }
    }

    public function setReminderDate(int $days, bool $trackChanges = true): void
    {
        abort_unless(in_array($days, [1, 2, 3], true), 422);
        $this->manualDueAt = Reminders::workingDate(now()->timezone('Africa/Kigali')->addDays($days)->setTime(9, 0))->format('Y-m-d\TH:i');
        if ($trackChanges) {
            $this->dispatch('desk-dirty', model: 'manualDueAt', dirty: true);
        }
    }

    public function saveEmailReminder(): void
    {
        $this->validate(['manualTicketId' => ['required', 'integer', 'exists:tickets,id'], 'manualToName' => ['required', 'string', 'max:255'], 'manualToEmail' => ['required', 'email', 'max:255'], 'manualSubject' => ['required', 'string', 'max:255'], 'manualBody' => ['required', 'string', 'max:10000'], 'manualDueAt' => ['required', 'date_format:Y-m-d\TH:i'], 'manualVerified' => ['accepted'], 'manualAnchorId' => ['nullable', 'string']], ['manualVerified.accepted' => __('Verify the full name and exact email address using the checkbox before saving or recording sending.')]);
        $ticket = Ticket::findOrFail($this->manualTicketId);
        if ($ticket->resolved && ! $this->emailReminderId) {
            $this->addError('manualTicketId', 'This ticket is resolved. Review its outcome before preparing another confirmation email.');

            return;
        }
        if (! str_contains($this->manualSubject, $ticket->identifier) || ! str_contains($this->manualBody, $ticket->sourceUrl())) {
            $this->addError('manualSubject', 'Keep the ticket ID in the subject and its full YouTrack link in the message.');

            return;
        }
        $comment = $this->manualAnchorId ? collect($ticket->comments)->firstWhere('id', $this->manualAnchorId) : null;
        if ($this->manualAnchorId && (! $comment || ($comment['deleted'] ?? false))) {
            $this->addError('manualAnchorId', 'Select an accessible feedback-request comment.');

            return;
        }
        $values = ['subject' => $this->manualSubject, 'template' => $this->manualBody, 'recipient_name' => $this->manualToName, 'recipient_email' => $this->manualToEmail,
            'identity_verified' => true, 'due_at' => Reminders::workingDate(Carbon::createFromFormat('Y-m-d\TH:i', $this->manualDueAt, 'Africa/Kigali'))->utc()];
        if ($this->emailReminderId) {
            $reminder = ReminderRule::whereJsonContains('channels', 'manual_email')->findOrFail($this->emailReminderId);
            if ($reminder->ticket_id !== $ticket->id) {
                $this->addError('manualTicketId', 'An existing reminder keeps its original ticket.');

                return;
            }
            if ($reminder->sent_at || DB::table('deliveries')->where('reminder_rule_id', $reminder->id)->exists()) {
                $changed = ! $reminder->due_at->eq($values['due_at']);
                $reminder->update(['due_at' => $values['due_at']]);
                if ($changed) {
                    Workspace::record('Updated follow-up', $ticket->identifier, 'Local only', ['rule' => $reminder->id, 'due_at' => $values['due_at']->toIso8601String()], 'follow-up:'.$reminder->id.':'.$values['due_at']->getTimestamp());
                }
                $this->manualDueAt = $reminder->due_at->timezone('Africa/Kigali')->format('Y-m-d\TH:i');
                $this->markReminderRead($reminder->id);
                $this->dispatch('desk-saved', models: ['manualDueAt']);
                $this->problem = '';
                $this->notice = 'Follow-up date updated. Sent or uncertain message content is preserved.';

                return;
            }
            $reminder->update($values);
        } else {
            $reminder = ReminderRule::create($values + ['ticket_id' => $ticket->id, 'request_id' => $comment['id'] ?? 'manual:'.Str::uuid(), 'evidence' => $comment['text'] ?? 'Manual confirmation follow-up prepared by owner.',
                'requested_at' => $comment ? Carbon::createFromTimestampMs($comment['created']) : now(), 'recipient_id' => $ticket->reporter['id'] ?? '', 'channels' => ['manual_email'], 'status' => 'scheduled']);
            $this->emailReminderId = $reminder->id;
        }
        $this->manualDueAt = $reminder->due_at->timezone('Africa/Kigali')->format('Y-m-d\TH:i');
        $this->markReminderRead($reminder->id);
        Workspace::record('Saved email reminder', $ticket->identifier, 'Not sent; owner follow-up date saved.', ['rule' => $reminder->id], 'reminder-prepared:'.$reminder->id);
        if ($this->manualRecipientRole === 'reporter') {
            Workspace::rememberReporterName($ticket->reporter['id'] ?? '', $this->manualToName);
        }
        $this->dispatch('desk-saved', models: ['manualBody', 'manualSubject', 'manualToName', 'manualToEmail', 'manualDueAt', 'manualVerified']);
        $this->problem = '';
        $this->notice = __('Email reminder saved. Nothing has been sent. Copy the subject and message, or use Send when Gmail is connected.');
        if ($this->manualRecipientRole === 'reporter' && ! empty($ticket->reporter['id'])) {
            $this->notice .= ' '.__('This verified reporter name will be reused for this YouTrack account on current and future tickets.');
        }
    }

    public function checkReminderReadConnection(): void
    {
        $this->notice = $this->problem = '';
        try {
            app(Gmail::class)->checkReminderReadConnection();
            $this->notice = __('Read-only mailbox check succeeded. No email was sent or marked as read.');
        } catch (Throwable) {
            $this->problem = (new ReminderBlocked('schedule_mail_unavailable'))->getMessage();
        }
    }

    public function checkSmtpConnection(): void
    {
        $this->notice = '';
        $this->problem = '';
        $settings = app(Gmail::class)->smtpSettings();
        if (! $settings['password'] || ! filter_var($settings['username'], FILTER_VALIDATE_EMAIL)) {
            $this->problem = (new ReminderBlocked('smtp_config_invalid'))->getMessage();

            return;
        }
        try {
            $transport = Mail::build($settings)->getSymfonyTransport();
            try {
                $transport->start();
            } finally {
                $transport->stop();
            }
            $this->notice = __('SMTP login succeeded. No email was sent.');
        } catch (Throwable $exception) {
            $this->problem = (new ReminderBlocked('smtp_connection_failed', ['status' => $exception->getCode() ?: __('No SMTP response')]))->getMessage();
        }
    }

    public function sendEmailReminder(): void
    {
        $this->saveEmailReminder();
        if ($this->getErrorBag()->isNotEmpty() || ! $this->emailReminderId) {
            return;
        }
        try {
            $channel = app(Reminders::class)->sendManual(ReminderRule::findOrFail($this->emailReminderId));
            $this->problem = '';
            $this->notice = $channel === 'smtp' ? 'SMTP accepted this email. The follow-up date remains scheduled for you; recipient receipt is not confirmed.' : 'Gmail accepted this email. The follow-up date remains scheduled for you; recipient receipt is not confirmed.';
        } catch (Throwable $exception) {
            $this->problem = $exception instanceof \RuntimeException ? $exception->getMessage() : 'Email outcome could not be confirmed. Review delivery history before retrying.';
        }
    }

    public function recordManualEmailSent(): void
    {
        $this->saveEmailReminder();
        if ($this->getErrorBag()->isNotEmpty() || ! $this->emailReminderId) {
            return;
        }
        $reminder = ReminderRule::findOrFail($this->emailReminderId);
        if (DB::table('deliveries')->where('reminder_rule_id', $reminder->id)->exists()) {
            $this->problem = 'This email already has a delivery record. Review it before recording another send.';

            return;
        }
        if ($reminder->status !== 'scheduled' || $reminder->sent_at) {
            $this->problem = 'Only an active, unsent reminder can be recorded as sent.';

            return;
        }
        try {
            app(Reminders::class)->recordManualSent($reminder);
        } catch (ReminderBlocked $exception) {
            $this->problem = $exception->getMessage();

            return;
        }
        $this->problem = '';
        $this->notice = 'Recorded as sent manually. The application did not send it or verify delivery.';
    }

    public function closeEmailReminder(int $id, string $action): void
    {
        $reminder = ReminderRule::whereJsonContains('channels', 'manual_email')->findOrFail($id);
        abort_unless(in_array($action, ['reply', 'stop', 'done'], true), 422);
        if ($action === 'done' && ! $reminder->sent_at) {
            $this->problem = __('This email has not been recorded as sent. Cancel the unsent reminder instead; completing a follow-up does not record sending.');

            return;
        }
        if (DB::table('deliveries')->where('reminder_rule_id', $id)->whereIn('status', ['sending', 'uncertain'])->exists()) {
            $reminder->update(['status' => 'review', 'reason' => 'Follow-up paused. The earlier email sending outcome still needs review; cancelling cannot recall an email.']);
            $this->problem = '';
            $this->notice = 'Follow-up paused. Check the uncertain sending outcome before preparing another email.';

            return;
        }
        if (! in_array($reminder->status, ['scheduled', 'waiting', 'review'], true)) {
            return;
        }
        $reminder->update(['status' => match ($action) {
            'reply' => 'replied', 'done' => 'completed', default => 'stopped'
        }, 'reason' => match ($action) {
            'reply' => $reminder->recipient_role === 'assignee' ? 'Owner recorded a developer reply. Follow-up cancelled; review the response.' : 'Owner recorded a reporter reply. Follow-up cancelled; acceptance is a separate decision.', 'done' => 'Follow-up completed by owner. No reply or ticket acceptance was inferred.', default => 'Cancelled by owner.'
        }]);
        Workspace::record($action === 'done' ? 'Completed follow-up' : 'Closed email reminder', Ticket::findOrFail($reminder->ticket_id)->identifier, $reminder->reason, ['rule' => $id], 'reminder-closed:'.$id.':'.$action);
        $this->problem = '';
        $this->notice = $action === 'done' ? __('Follow-up marked done. It is saved in History and your daily activity. No email or YouTrack change was made.') : 'Follow-up cancelled locally. No YouTrack status, external reminder or mailbox item was changed.';
    }

    public function reconcileDelivery(int $id): void
    {
        $delivery = DB::table('deliveries')->where('id', $id)->first();
        if (! $delivery || ! in_array($delivery->status, ['sending', 'uncertain'], true)) {
            return;
        }
        $rule = ReminderRule::findOrFail($delivery->reminder_rule_id);
        if ($delivery->channel === 'smtp' && empty(Integration::find('gmail')?->secrets['token']['access_token'])) {
            $this->problem = __('SMTP cannot search Sent mail. Check Gmail for Message-ID :id before any retry. This outcome remains uncertain.', ['id' => $delivery->message_id]);

            return;
        }
        try {
            if ($delivery->channel === 'youtrack') {
                $ticket = Ticket::findOrFail($rule->ticket_id);
                $issue = app(YouTrack::class)->fresh($ticket->identifier);
                app(YouTrack::class)->importSnapshots([$issue]);
                $marker = '[Product Desk follow-up '.$rule->id.'.'.$delivery->cycle.']';
                $matches = collect($issue['comments'])->filter(fn ($comment) => ! ($comment['deleted'] ?? false) && str_contains($comment['text'] ?? '', $marker));
                $remoteId = $matches->count() === 1 ? $matches->first()['id'] : null;
            } else {
                $remoteId = app(Gmail::class)->reconcile($delivery->message_id, $rule->ticket_id);
            }
            if ($remoteId) {
                DB::table('deliveries')->where('id', $id)->update(['status' => 'accepted', 'remote_id' => $remoteId, 'delivered_at' => now(), 'detail' => 'Reconciled in source. Recipient receipt is not confirmed.', 'updated_at' => now()]);
                if (in_array('manual_email', $rule->channels, true)) {
                    $rule->update(['sent_at' => now(), 'status' => in_array($rule->status, ['stopped', 'replied', 'review'], true) ? $rule->status : 'waiting']);
                }
                Workspace::record('Delivery reconciled', 'Delivery '.$id, $delivery->channel.' accepted', ['rule' => $rule->id, 'reminder_activity_ms' => Carbon::parse($delivery->created_at, 'UTC')->getTimestampMs() + 999], 'reconciled-email:'.$rule->id);
                $this->problem = '';
                $this->notice = 'The exact dispatch was found in the source. This channel will not be resent.';
            } else {
                $this->problem = 'No unique matching dispatch was found. Its outcome remains uncertain; automatic retry is still blocked.';
            }
        } catch (Throwable) {
            $this->problem = 'Source reconciliation failed. The uncertain dispatch remains blocked from retrying.';
        }
    }

    public function savePastedReport(?string $purpose = null): void
    {
        abort_if($purpose !== null && ! in_array($purpose, ['reassess', 'reproduce', 'verify', 'custom'], true), 422);
        if ($this->investigationId && QaReport::whereKey($this->investigationId)->where(fn ($q) => $q->where('mode', '!=', 'notes')->orWhereNotNull('report->callback_hash'))->exists()) {
            $this->problem = 'Saved QA results are read-only. Start a new investigation to add working notes.';

            return;
        }
        $this->validate(['ticketId' => ['required', 'exists:tickets,id'], 'investigationTitle' => ['required', 'string', 'max:200'], 'pastedReport' => ['nullable', 'string', 'max:100000'], 'question' => ['required', 'string', 'max:10000']]);
        $content = ['title' => $this->investigationTitle, 'text' => $this->pastedReport, 'question' => $this->question, 'source_version' => Ticket::findOrFail($this->ticketId)->version, 'provenance' => 'Local investigation notes; findings require verification'];
        if ($purpose !== null) {
            $content['purpose'] = $purpose;
        }
        $changed = true;
        if ($this->investigationId) {
            $saved = QaReport::where('ticket_id', $this->ticketId)->where('mode', 'notes')->findOrFail($this->investigationId);
            $content = array_replace($saved->report, $content);
            $changed = $saved->report !== $content;
            $saved->update(['report' => $content]);
        } else {
            $saved = QaReport::create(['ticket_id' => $this->ticketId, 'mode' => 'notes', 'verdict' => 'Not verified', 'report' => $content]);
            $this->investigationId = $saved->id;
        }
        if ($changed) {
            PersonalReminder::firstOrCreate(['origin_key' => 'investigation:'.$saved->id], ['title' => mb_substr($this->investigationTitle, 0, 255), 'notes' => $this->question, 'due_at' => now()->timezone('Africa/Kigali')->addDays(3)->setTime(9, 0)->utc(), 'source_url' => route('workspace.investigation', ['reference' => $saved->id]), 'status' => 'open']);
            Workspace::record('Saved investigation', Ticket::findOrFail($this->ticketId)->identifier, 'Local notes; not an acceptance verdict', ['report' => $saved->id]);
        }
        $this->dispatch('desk-saved', models: ['question', 'pastedReport', 'investigationTitle']);
        $this->problem = '';
        $this->notice = 'Investigation saved locally. You can close this ticket and resume it from Investigations.';
    }

    public function openInvestigation(int $id): void
    {
        $this->showBulkInvestigations = false;
        $report = QaReport::findOrFail($id);
        $this->openTicket($report->ticket_id, 'qa');
        $this->investigationId = $id;
        $this->feedbackText = $report->report['suggested_reply'] ?? '';
        $this->feedbackIncludeEvidence = true;
        $this->feedbackAction = 'comment';
        $this->feedbackStatus = '';
        $this->feedbackProposalId = null;
        $this->dispatch('desk-loaded', models: ['feedbackText', 'feedbackAction', 'feedbackStatus', 'feedbackIncludeEvidence']);
        if (isset($report->report['callback_hash'])) {
            $seen = Workspace::preference('investigation_seen:'.auth()->id(), []);
            if (! in_array($report->id, $seen, true)) {
                $seen[] = $report->id;
                Workspace::put('investigation_seen:'.auth()->id(), $seen);
            }
        }
        if ($report->mode === 'notes') {
            $this->investigationTitle = $report->report['title'] ?? Ticket::findOrFail($report->ticket_id)->identifier.' investigation';
            $this->pastedReport = $report->report['text'] ?? $report->report['narrative'] ?? '';
            $this->question = $report->report['question'] ?? $this->question;
        }
    }

    public function newInvestigation(): void
    {
        $this->investigationId = null;
        $this->feedbackProposalId = null;
        $this->feedbackText = '';
        $this->feedbackAction = 'comment';
        $this->feedbackStatus = '';
        $this->investigationTitle = __(':ticket investigation', ['ticket' => Ticket::findOrFail($this->ticketId)->identifier]);
        $this->pastedReport = '';
        $this->question = __('Check the reported problem and suggest the next step. Use the ticket and current behavior first. Ask the reporter only if an important answer is still missing.');
        $this->ticketTab = 'qa';
        $this->resetValidation();
    }

    public function runInvestigation(): void
    {
        $this->savePastedReport();
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        $report = QaReport::findOrFail($this->investigationId);
        if (AgentRun::where('qa_report_id', $report->id)->whereIn('state', ['queued', 'starting', 'running', 'waiting', 'cancelling'])->exists()) {
            $this->problem = __('This investigation already has an active run. Review or stop it first.');

            return;
        }
        try {
            $ticket = Ticket::findOrFail($report->ticket_id);
            app(Handoffs::class)->queue('investigation', app(Handoffs::class)->prepare($ticket, $ticket->suggestedAction()['mode'], $this->question, $report), $report->id, model: $this->investigationModel ?: null);
            $this->dispatch('agent-run-started', reportId: $report->id);
            $this->dispatch('desk-saved', models: ['investigationModel']);
            $this->problem = '';
            $this->notice = __('Investigation queued with the selected Codex model. Progress and questions appear below.');
        } catch (Throwable $exception) {
            $this->problem = $exception->getMessage();
        }
    }

    public function prepareInvestigationStatus(): void
    {
        $report = QaReport::where('ticket_id', $this->ticketId)->findOrFail($this->investigationId);
        if (($report->report['recommended_action'] ?? '') !== 'pending' || ($report->report['classification'] ?? '') !== 'Reproduced' || collect($report->report['checks'] ?? [])->where('required', true)->isEmpty() || collect($report->report['checks'] ?? [])->where('required', true)->contains('status', 'Not verified')) {
            $this->problem = __('A Pending draft needs a clear issue and completed required checks. Check the saved evidence and developer notes first.');

            return;
        }
        $ticket = Ticket::findOrFail($report->ticket_id);
        if (($report->report['source_version'] ?? '') !== $ticket->version) {
            $this->problem = __('The ticket changed since this investigation was prepared. Review the latest evidence in a new investigation before preparing its status change.');

            return;
        }
        $field = collect($ticket->payload['customFields'] ?? [])->firstWhere('name', 'Status');
        $discovered = collect(Integration::find('youtrack')?->settings['fields'] ?? [])->first(fn ($item) => $item['field']['name'] === 'Status');
        $pending = collect($discovered['bundle']['values'] ?? [])->firstWhere('name', 'Pending');
        if (! $field || ! $pending) {
            $this->problem = __('Refresh YouTrack field discovery before preparing the Pending draft.');

            return;
        }
        $proposal = Proposal::where('ticket_id', $ticket->id)->where('kind', 'update')->where('data->investigation_id', $report->id)->first();
        $proposal ??= Proposal::create(['ticket_id' => $ticket->id, 'kind' => 'update', 'baseline' => $ticket->payload, 'data' => ['investigation_id' => $report->id, 'reason' => $report->report['recommendation_reason'] ?? '', 'display' => 'Status → Pending', 'customFields' => [['id' => $field['id'], 'name' => 'Status', '$type' => $field['$type'], 'value' => ['id' => $pending['id']]]]]]);
        $this->redirectRoute('workspace.proposal', ['reference' => $proposal->id], navigate: true);
    }

    public function useInvestigationMessage(string $template): void
    {
        abort_unless(array_key_exists($template, self::INVESTIGATION_MESSAGE_TEMPLATES), 422);
        QaReport::where('ticket_id', $this->ticketId)->findOrFail($this->investigationId);
        $ticket = Ticket::findOrFail($this->ticketId);
        $context = '';
        if ($template === 'relevance' && preg_match('/^On Hold(?:_\d+)?$/i', $ticket->status ?? '')) {
            $transition = collect($ticket->activities ?? [])
                ->filter(fn ($event) => ($event['field']['name'] ?? '') === 'Status' && is_numeric($event['timestamp'] ?? null) && $event['timestamp'] > 0 && $event['timestamp'] <= now()->getTimestampMs())
                ->sortByDesc('timestamp')->first();
            $heldSince = collect($transition['added'] ?? [])->contains('name', $ticket->status)
                ? Carbon::createFromTimestampMs($transition['timestamp'])->timezone('Africa/Kigali')->locale(app()->getLocale())->translatedFormat('d F Y') : null;
            $context = $heldSince ? __('This ticket has been on hold since :date.', ['date' => $heldSince]) : __('This ticket is currently on hold.');
        }
        $this->feedbackText = match ($template) {
            'confirmed' => __('The next step is clear. Please complete the work described in this ticket and add an update when it is ready to check.'),
            'complete' => __('The reported issue is fixed. I found no remaining work for this ticket.'),
            'relevance' => ($context ? $context."\n\n" : '').__('We could not find the answer in this ticket or the current system. Is this work still needed? If yes, what important part is still missing?'),
            'clarify' => __('One important point is still unclear after checking the ticket. What should happen, and what happens now?'),
            'example' => __('We could not check the issue with the examples in this ticket. Please share one recent order or quote number, the page link, and a screenshot if useful.'),
            'developer' => __('What work is left on this ticket? Is anything blocking it? Who will take the next step, and when?'),
            'closure' => __('We still need one business decision before closing this ticket. Does this change work for your team, or is an important part missing?'),
        };
        $this->feedbackAction = 'comment';
        $this->feedbackStatus = '';
        if (in_array($template, ['complete', 'confirmed'], true)) {
            $field = collect(Integration::find('youtrack')?->settings['fields'] ?? [])->firstWhere('field.name', 'Status');
            $closed = collect($field['bundle']['values'] ?? [])->where('isResolved', true);
            $target = $closed->firstWhere('name', 'Done') ?? ($closed->count() === 1 ? $closed->first() : null);
            $this->feedbackStatus = $template === 'confirmed' ? (collect($field['bundle']['values'] ?? [])->firstWhere('name', 'Confirmed')['id'] ?? '') : ($target['id'] ?? '');
        }
        $this->feedbackIncludeEvidence = false;
        $this->feedbackProposalId = null;
        $this->resetValidation(['feedbackText', 'feedbackAction', 'feedbackStatus']);
        $this->problem = '';
        $this->notice = __('Reply ready. Check the text and next action, then prepare the preview. Nothing has been posted.');
        foreach (['feedbackText', 'feedbackAction', 'feedbackStatus', 'feedbackIncludeEvidence'] as $model) {
            $this->dispatch('desk-dirty', model: $model, dirty: true);
        }
    }

    public function useInvestigationRecommendation(): void
    {
        $report = QaReport::where('ticket_id', $this->ticketId)->findOrFail($this->investigationId);
        $action = $report->report['recommended_action'] ?? 'none';
        abort_unless(in_array($action, ['confirmed', 'close', 'clarify', 'update_evidence', 'pending'], true), 422);
        $reply = trim($report->report['suggested_reply'] ?? '');
        if ($reply === '') {
            $this->problem = __('This finding has no suggested reply. Write a short message before preparing the action.');

            return;
        }
        $this->useInvestigationMessage($action === 'close' ? 'complete' : ($action === 'confirmed' ? 'confirmed' : 'developer'));
        $this->feedbackText = $reply;
        if ($action === 'pending') {
            $field = collect(Integration::find('youtrack')?->settings['fields'] ?? [])->firstWhere('field.name', 'Status');
            $this->feedbackStatus = collect($field['bundle']['values'] ?? [])->firstWhere('name', 'Pending')['id'] ?? '';
        }
        $this->notice = __('Suggested reply and next step loaded. Edit them and review the preview before publishing.');
    }

    public function prepareInvestigationFeedback(): void
    {
        $report = QaReport::where('ticket_id', $this->ticketId)->findOrFail($this->investigationId);
        $this->validate(['feedbackText' => 'required|string|max:3000']);
        $text = $this->feedbackText;
        foreach ($this->feedbackIncludeEvidence ? ($report->report['screenshots'] ?? []) : [] as $image) {
            $text .= "\n\n".$image['markdown'];
        }
        $proposal = app(Handoffs::class)->prepareFeedback($report, $text, $this->feedbackAction, $this->feedbackStatus);
        $this->feedbackProposalId = $proposal->id;
        $this->problem = '';
        $this->notice = __($proposal->state === 'draft' ? 'Feedback draft saved. Check the reply, pictures, status and label before posting.' : 'Saved feedback loaded. Review its recorded outcome before taking another action.');
    }

    public function publishInvestigationFeedback(): void
    {
        $proposal = Proposal::where('ticket_id', $this->ticketId)->findOrFail($this->feedbackProposalId);
        $report = QaReport::where('ticket_id', $this->ticketId)->findOrFail($proposal->data['investigation_id']);
        $text = $this->feedbackText;
        foreach ($this->feedbackIncludeEvidence ? ($report->report['screenshots'] ?? []) : [] as $image) {
            $text .= "\n\n".$image['markdown'];
        }
        if ($proposal->data['text'] !== $text || $proposal->data['review_action'] !== $this->feedbackAction || ($proposal->data['status_change']['value']['id'] ?? '') !== $this->feedbackStatus) {
            $this->problem = __('Your feedback changed. Prepare the preview again before publishing.');

            return;
        }
        app(Proposals::class)->apply($proposal);
        $proposal->refresh();
        $this->notice = '';
        $this->problem = '';
        if ($proposal->state === 'applied') {
            if ($proposal->sourceRefreshPending()) {
                $this->problem = __('The action is already applied in YouTrack. Local refresh failed; retry Refresh local ticket. This does not publish again.');
            } else {
                $outcome = json_decode($proposal->result ?? '', true);
                if ($proposal->commentChangesPending()) {
                    $this->problem = $outcome['message'] ?? __('Reply posted. Finish the remaining ticket changes without posting it again.');
                } else {
                    $this->notice = __('Reply and selected ticket changes saved in YouTrack.');
                }
            }
            $this->refreshSources(true);
        } else {
            $outcome = json_decode($proposal->result ?? '', true);
            $this->problem = $proposal->state === 'conflict'
                ? __('Nothing was posted. Review the source changes below, then refresh the preview before publishing.')
                : __(is_array($outcome) ? ($outcome['message'] ?? 'Feedback was not confirmed. Review the saved draft result before trying again.') : ($proposal->result ?: 'Feedback was not confirmed. Review the saved draft result before trying again.'));
        }
    }

    public function finishInvestigationAction(?int $proposalId = null): void
    {
        $proposal = $proposalId ? Proposal::findOrFail($proposalId) : Proposal::where('ticket_id', $this->ticketId)->findOrFail($this->feedbackProposalId);
        $this->notice = '';
        try {
            app(Proposals::class)->finishCommentAction($proposal);
            $this->problem = $proposal->sourceRefreshPending() ? __('The action is already applied in YouTrack. Local refresh failed; retry Refresh local ticket. This does not publish again.') : '';
            $this->notice = $this->problem === '' ? __('Ticket changes finished. The reply was not posted again.') : '';
        } catch (Throwable $exception) {
            $this->problem = $exception->getMessage();
            app(Proposals::class)->refreshSource($proposal);
        }
        $this->refreshSources(true);
    }

    public function investigateWithCodex(): void
    {
        $this->savePastedReport();
        $ticket = Ticket::findOrFail($this->ticketId);
        $this->dispatch('open-codex', url: app(Handoffs::class)->codexLink($ticket, $ticket->suggestedAction()['mode'], $this->question, $this->investigationId ? QaReport::find($this->investigationId) : null));
    }

    public function exportSummary()
    {
        $query = $this->ticketQuery()->select(['identifier', 'summary', 'status', 'priority', 'next_actor', 'source_updated_at', 'synced_at']);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Ticket', 'Title', 'Status', 'Priority', 'Next action owner', 'Source updated (UTC)', 'Refreshed (UTC)']);
            foreach ($query->cursor() as $row) {
                fputcsv($out, array_map(fn ($value) => preg_match('/^[=+\-@\t\r]/', (string) $value) ? "'".$value : $value, array_values($row->getAttributes())));
            }
            fclose($out);
        }, 'bildau-selected-summary.csv', ['Content-Type' => 'text/csv']);
    }

    public function exportReport()
    {
        $days = in_array($this->period, [7, 30, 90], true) ? $this->period : 30;
        $report = [
            'generated_at' => now()->toIso8601String(), 'display_timezone' => 'Africa/Kigali', 'period_days' => $days,
            'source_refreshed_at' => Integration::find('youtrack')?->synced_at?->toIso8601String(),
            'metrics' => app(Reports::class)->summarize($days),
            'priority_distribution' => Ticket::where('resolved', false)->selectRaw('priority, COUNT(*) as total')->groupBy('priority')->pluck('total', 'priority')->all(),
            'definitions' => [
                'coverage' => 'Accessible synchronized REQ tickets; initial unresolved plus recently changed resolved.',
                'confirmed' => 'Observed source Status transitions into Confirmed in the period.',
                'completed' => 'Observed source Status transitions into Done in the period.',
                'reopened' => 'Observed source Status transitions leaving Done in the period.',
                'reporter_wait_hours' => 'Tracked explicit request until first source reporter reply, owner stop or now, intersected with period; concurrent requests can overlap.',
                'development_hours' => 'Elapsed calendar time in Confirmed or Being handled according to accessible source history, intersected with period. Not labor time.',
            ],
        ];

        return response()->streamDownload(fn () => print (json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)), 'bildau-review-summary.json', ['Content-Type' => 'application/json']);
    }

    public function filterStatus(string $status): void
    {
        $this->queue = 'all';
        $this->status = $status;
        $this->updated('status');
    }

    public function resetFilters(): void
    {
        $this->queue = $this->queue === 'followup' ? 'followup' : 'all';
        $this->search = $this->status = $this->priority = $this->actorFilter = $this->assigneeFilter = $this->reporterFilter = $this->typeFilter = $this->areaFilter = $this->tagFilter = '';
        $this->filters = [];
        $this->searchSource = 'local';
        $this->liveQuery = '';
        $this->liveSearchKey = null;
        $this->followupDays = 3;
        $this->reset('filterField', 'filterValues', 'filterBoundary', 'filterOperator', 'showFilter');
        $this->aiActionIds = $this->aiTicketIds = [];
        $this->reviewLabelPreview = [];
        $this->showAiBulk = $this->aiBulkConfirmed = false;
        $this->resetPage('actionsPage');
        $this->resetValidation(['followupDays', 'filterField', 'filterOperator', 'filterValues', 'filterValues.*', 'filterBoundary']);
        $this->includeClosed = $this->includeReminded = false;
        $this->sort = 'attention';
        $this->resetPage();
    }

    public function saveAutomaticAnalysis(): void
    {
        $this->validate(['automaticAi' => 'boolean', 'automaticProvider' => 'required|in:codex,openai', 'automaticLimit' => 'required|integer|min:1|max:100']);
        if ($this->automaticAi && ! ($this->automaticProvider === 'codex' ? Workspace::preference('codex_model', '') : (Integration::find('openai')?->settings['model'] ?? null))) {
            $this->addError('automaticProvider', __('Choose and verify a provider model first.'));

            return;
        }
        if ($this->automaticAi && $this->automaticProvider === 'openai' && ! in_array(Integration::find('openai')?->settings['model'] ?? '', Integration::find('openai')?->settings['compatible_models'] ?? [], true)) {
            $this->addError('automaticProvider', __('Verify the selected API model before enabling automatic analysis.'));

            return;
        }
        Workspace::put('smart_assistance', ['enabled' => $this->automaticAi, 'provider' => $this->automaticProvider, 'daily_limit' => $this->automaticLimit]);
        $this->problem = '';
        $this->dispatch('desk-saved', models: ['automaticAi', 'automaticProvider', 'automaticLimit']);
        $this->notice = __('Automatic analysis preference saved. Changed ticket versions are analyzed within the daily allowance; nothing is published automatically.');
    }

    public function refreshModels(): void
    {
        try {
            app(AiReviews::class)->discoverModels();
            $this->problem = '';
            $this->notice = __('Available API models refreshed. Your saved choice is unchanged.');
        } catch (Throwable $exception) {
            $this->problem = $exception->getMessage();
        }
    }

    public function selectModel(string $provider): void
    {
        abort_unless(in_array($provider, ['openai', 'codex'], true), 422);
        $model = $provider === 'codex' ? $this->codexModel : $this->openaiModel;
        try {
            if ($provider === 'openai') {
                app(AiReviews::class)->verifyModel($model);
            } else {
                abort_unless(collect(app(AiReviews::class)->models('codex'))->contains('id', $model), 422);
                Workspace::put('codex_model', $model);
            }
            $this->problem = '';
            $this->dispatch('desk-saved', models: [$provider === 'openai' ? 'openaiModel' : 'codexModel']);
            $this->notice = __('Model selected. Future runs use this choice; existing runs retain their recorded model.');
        } catch (Throwable $exception) {
            $this->problem = $exception->getMessage();
        }
    }

    public function addFilter(): void
    {
        $options = $this->filterOptions();
        $this->validate(['filterField' => ['required', Rule::in(array_keys($options))]], ['filterField.in' => __('Choose a supported filter.')]);
        if (in_array($this->filterField, ['created', 'updated', 'replyAge', 'reminderAge'], true)) {
            $this->validate(['filterOperator' => 'required|in:after,before', 'filterBoundary' => in_array($this->filterField, ['replyAge', 'reminderAge']) ? 'required|integer|min:0|max:36500' : 'required|date_format:Y-m-d']);
            $this->filters[$this->filterField][$this->filterOperator] = $this->filterBoundary;
        } else {
            $allowed = array_column($options[$this->filterField]['values'], 'id');
            $this->validate(['filterOperator' => 'required|in:include,exclude', 'filterValues' => 'required|array|min:1', 'filterValues.*' => ['required', 'string', Rule::in($allowed)]]);
            $this->filters[$this->filterField][$this->filterOperator] = array_values(array_unique($this->filterValues));
        }
        $this->showFilter = false;
        $this->filterValues = [];
        $this->filterBoundary = '';
        $this->resetPage();
        $this->resetPage('actionsPage');
        $this->aiActionIds = $this->aiTicketIds = [];
        $this->reviewLabelPreview = [];
        $this->showAiBulk = $this->aiBulkConfirmed = false;
    }

    public function removeFilter(string $field): void
    {
        unset($this->filters[$field]);
        if ($this->filterField === $field) {
            $this->filterValues = [];
            $this->filterBoundary = '';
        }
        $this->resetPage();
        $this->resetPage('actionsPage');
        $this->aiActionIds = $this->aiTicketIds = [];
        $this->reviewLabelPreview = [];
        $this->showAiBulk = $this->aiBulkConfirmed = false;
    }

    public function deleteView(string $name): void
    {
        $views = Workspace::preference('saved_views', []);
        unset($views[$name]);
        Workspace::put('saved_views', $views);
        $this->unpinShortcut('view:'.$name);
        $this->problem = '';
        $this->notice = __('Saved view removed. Tickets were not changed.');
    }

    public function renameView(string $old): void
    {
        $this->validate(['viewName' => 'required|string|max:80']);
        $views = Workspace::preference('saved_views', []);
        abort_unless(isset($views[$old]), 404);
        if (isset($views[$this->viewName]) && $old !== $this->viewName) {
            $this->addError('viewName', __('That view name already exists.'));

            return;
        }
        $views[$this->viewName] = $views[$old];
        if ($old !== $this->viewName) {
            unset($views[$old]);
        }
        Workspace::put('saved_views', $views);
        $pins = Workspace::preference('pinned_shortcuts', ['queue:review', 'queue:followup', 'go:day']);
        Workspace::put('pinned_shortcuts', array_map(fn ($key) => $key === 'view:'.$old ? 'view:'.$this->viewName : $key, $pins));
        $this->problem = '';
        $this->notice = __('Saved view renamed.');
        $this->dispatch('desk-saved', models: ['viewName']);
    }

    public function runLiveSearch(bool $refreshSnapshots = true): void
    {
        $this->validate(['liveQuery' => 'required|string|max:4000']);
        $this->searchSource = 'live';
        $this->resetPage();
        $this->resetPage('actionsPage');
        $this->aiActionIds = $this->aiTicketIds = [];
        $this->showAiBulk = $this->aiBulkConfirmed = false;
        $this->reviewLabelPreview = [];
        try {
            $matches = app(YouTrack::class)->pages('issues', ['query' => 'project: REQ ('.$this->liveQuery.')', 'fields' => 'id,idReadable']);
            $ids = array_column($matches, 'id');
            $refreshIds = $refreshSnapshots ? $ids : array_values(array_diff($ids, Ticket::whereIn('remote_id', $ids)->pluck('remote_id')->all()));
            if ($refreshIds) {
                app(YouTrack::class)->importMatches($refreshIds);
            }
            $this->liveSearchKey = 'live-search:'.auth()->id().':'.Str::uuid();
            Cache::put($this->liveSearchKey, ['query' => $this->liveQuery, 'ids' => $ids, 'at' => now()->toIso8601String()], now()->addMinutes(5));
            $this->problem = '';
            $this->notice = __('Live results and ticket snapshots refreshed. Local conditions apply before counts and pagination.');
        } catch (Throwable $exception) {
            $this->liveSearchKey = null;
            $this->problem = '[SEARCH_FAILED] '.$exception->getMessage();
        }
    }

    public function loadYouTrackFavorites(): void
    {
        try {
            $favorites = [];
            do {
                $page = app(YouTrack::class)->mcp('get_saved_issue_searches', ['offset' => count($favorites), 'limit' => 100]);
                $favorites = array_merge($favorites, $page);
            } while (count($page) === 100);
            Workspace::put('youtrack_favorites', $favorites);
            $this->problem = '';
            $this->notice = __('YouTrack favorite searches loaded without changing them.');
        } catch (Throwable $exception) {
            $this->problem = $exception->getMessage();
        }
    }

    public function useYouTrackFavorite(string $name): void
    {
        $favorite = collect(Workspace::preference('youtrack_favorites', []))->firstWhere('name', $name);
        abort_unless($favorite, 404);
        $this->liveQuery = $favorite['query'];
        $this->runLiveSearch();
    }

    private function filterOptions(): array
    {
        $settings = Integration::find('youtrack')?->settings ?? [];
        $schema = $settings['schema']['properties'] ?? [];
        $values = fn ($items) => collect($items)->map(fn ($name) => ['id' => $name, 'name' => $name])->values()->all();
        $options = [
            'reviewLabel' => ['name' => 'Review labels', 'values' => [['id' => 'missing', 'name' => 'Without blue and green'], ['id' => 'blue', 'name' => 'Blue only'], ['id' => 'green', 'name' => 'Green only'], ['id' => 'both', 'name' => 'Both labels'], ['id' => 'peer', 'name' => 'Peer review tag']]],
            'status' => ['name' => 'Status', 'values' => []],
            'priority' => ['name' => 'Priority', 'values' => []],
            'type' => ['name' => 'Request type', 'values' => []],
            'area' => ['name' => 'Area', 'values' => []],
            'environment' => ['name' => 'Environment', 'values' => []],
            'actor' => ['name' => 'Next action owner', 'values' => $values(['Product manager', 'Developer', 'Reporter', 'Nobody', 'Unclear'])],
            'resolved' => ['name' => 'Resolution', 'values' => [['id' => 'open', 'name' => 'Unresolved'], ['id' => 'resolved', 'name' => 'Resolved']]],
            'activity' => ['name' => 'Review activity', 'values' => [['id' => 'unreviewed', 'name' => 'Unreviewed activity'], ['id' => 'reviewed', 'name' => 'Reviewed']]],
            'reminderActivity' => ['name' => 'Activity after reminder', 'values' => [['id' => 'waiting', 'name' => 'Waiting for new activity'], ['id' => 'new', 'name' => 'New activity after reminder'], ['id' => 'never', 'name' => 'Never reminded']]],
            'reminder' => ['name' => 'Reminder state', 'values' => collect(['scheduled' => 'Not sent', 'waiting' => 'Waiting for reply', 'review' => 'Replies & changes', 'replied' => 'Reply recorded', 'stopped' => 'Cancelled', 'completed' => 'Follow-up done'])->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values()->all()],
            'lastReplyRole' => ['name' => 'Last reply from', 'values' => [['id' => 'reporter', 'name' => 'Reporter'], ['id' => 'assignee', 'name' => 'Developer / assignee'], ['id' => 'other', 'name' => 'Another participant'], ['id' => 'none', 'name' => 'No replies yet']]],
            'reminderAge' => ['name' => 'Days since last reminder', 'values' => []],
            'created' => ['name' => 'Created date', 'values' => []], 'updated' => ['name' => 'Updated date', 'values' => []], 'replyAge' => ['name' => 'Days without reply', 'values' => []],
        ];
        if ($this->queue === 'standup') {
            $options['meeting'] = ['name' => 'Dev meeting', 'values' => collect(['urgent' => 'Urgent without recent progress', 'blocker' => 'Blocker or review problem', 'stalled' => 'No reply in the quiet interval', 'ownership' => 'Owner needed', 'verification' => 'IT verification longer than two weeks', 'pending' => 'Unfinished decision from an earlier meeting', 'overdue' => 'Overdue next check', 'discussed' => 'Discussed before', 'repeated' => 'Discussed in 2 or more meetings'])->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values()->all()];
        }
        $observed = DB::table('tickets')->select('status', 'priority')->distinct()->get();
        $customValues = DB::table('tickets')->crossJoin(DB::raw("json_each(tickets.payload,'$.customFields') AS field"))
            ->crossJoin(DB::raw("json_each(CASE json_type(field.value,'$.value') WHEN 'array' THEN json_extract(field.value,'$.value') WHEN 'object' THEN json_array(json_extract(field.value,'$.value')) ELSE '[]' END) AS choice"))
            ->whereIn(DB::raw("json_extract(field.value,'$.name')"), ['Request type', 'Area(s)', 'Environment'])
            ->selectRaw("json_extract(field.value,'$.name') AS field, json_extract(choice.value,'$.name') AS name")->whereNotNull(DB::raw("json_extract(choice.value,'$.name')"))->distinct()->get()->groupBy('field');
        foreach (['status' => 'Status', 'priority' => 'Priority', 'type' => 'Request type', 'area' => 'Area(s)', 'environment' => 'Environment'] as $key => $name) {
            $names = collect($schema[$name]['enum'] ?? $schema[$name]['items']['enum'] ?? [])
                ->merge(in_array($key, ['status', 'priority'], true) ? $observed->pluck($key) : ($customValues[$name] ?? collect())->pluck('name'))->filter(fn ($value) => is_string($value) && $value !== '')->unique();
            $options[$key]['values'] = $values($names);
        }
        foreach (['assignee', 'reporter'] as $field) {
            $options[$field] = ['name' => ucfirst($field), 'values' => DB::table('tickets')->selectRaw("json_extract($field, '$.id') AS id, COALESCE(NULLIF(json_extract($field, '$.fullName'),''),NULLIF(json_extract($field, '$.login'),''),NULLIF(json_extract($field, '$.email'),''),json_extract($field, '$.id')) AS name")->whereNotNull($field.'->id')->distinct()->orderBy('name')->get()->map(fn ($person) => ['id' => $person->id, 'name' => $field === 'reporter' ? (app('product-desk.reporter-names')[$person->id] ?? $person->name) : $person->name])->unique('id')->sortBy('name')->values()->all()];
        }
        $options['assignee']['values'][] = ['id' => 'unassigned', 'name' => 'Unassigned'];
        $options['lastReplyAuthor'] = ['name' => 'Last reply by person', 'values' => DB::table('tickets')->crossJoin(DB::raw('json_each(tickets.comments) AS reply'))
            ->whereRaw("COALESCE(json_extract(reply.value,'$.deleted'),0)=0 AND json_extract(reply.value,'$.author.id') IS NOT NULL")
            ->selectRaw("json_extract(reply.value,'$.author.id') AS id, COALESCE(NULLIF(json_extract(reply.value,'$.author.fullName'),''),NULLIF(json_extract(reply.value,'$.author.login'),''),NULLIF(json_extract(reply.value,'$.author.email'),''),json_extract(reply.value,'$.author.id')) AS name")->distinct()->orderBy('name')->get()->map(fn ($person) => ['id' => $person->id, 'name' => app('product-desk.reporter-names')[$person->id] ?? $person->name])->unique('id')->sortBy('name')->values()->all()];
        $observedTags = DB::table('tickets')->crossJoin(DB::raw('json_each(tickets.tags) AS tag'))->selectRaw("json_extract(tag.value,'$.id') AS id,json_extract(tag.value,'$.name') AS name")->distinct()->get()->map(fn ($tag) => (array) $tag);
        $options['tag'] = ['name' => 'Tag', 'values' => collect($settings['tags'] ?? [])->map(fn ($tag) => ['id' => $tag['id'], 'name' => $tag['name']])->merge($observedTags)->unique('id')->sortBy('name')->values()->all()];

        return $options;
    }

    private function applyTicketFilters(Builder $query): Builder
    {
        if ($this->searchSource === 'live') {
            $match = $this->liveSearchKey ? Cache::get($this->liveSearchKey) : null;
            $query->whereIn('remote_id', $match && $match['query'] === $this->liveQuery ? $match['ids'] : []);
        }
        $allowed = ['reviewLabel', 'status', 'priority', 'type', 'area', 'environment', 'actor', 'resolved', 'activity', 'reminder', 'reminderActivity', 'created', 'updated', 'replyAge', 'reminderAge', 'lastReplyRole', 'lastReplyAuthor', 'assignee', 'reporter', 'tag', 'meeting'];
        foreach ($this->filters as $field => $conditions) {
            if (! in_array($field, $allowed, true) || ! is_array($conditions)) {
                continue;
            }
            foreach ($conditions as $operator => $values) {
                if (in_array($field, ['created', 'updated'], true)) {
                    if (! in_array($operator, ['after', 'before'], true) || ! validator(['date' => $values], ['date' => 'date_format:Y-m-d'])->passes()) {
                        continue;
                    }
                    $boundary = Carbon::parse($values, 'Africa/Kigali')->startOfDay();
                    $query->where($field === 'created' ? 'source_created_at' : 'source_updated_at', $operator === 'after' ? '>=' : '<', ($operator === 'before' ? $boundary->addDay() : $boundary)->utc());

                    continue;
                }
                if ($field === 'reminderAge') {
                    if (! in_array($operator, ['after', 'before'], true) || ! ctype_digit((string) $values)) {
                        continue;
                    }
                    $cutoff = now()->subDays((int) $values);
                    $comparison = $operator === 'before' ? '>=' : '>';
                    $recent = ReminderRule::select('ticket_id')->where(fn ($q) => $q->where('sent_at', $comparison, $cutoff)->orWhereIn('id', DB::table('deliveries')->whereIn('status', ['manual', 'accepted'])->where('delivered_at', $comparison, $cutoff)->select('reminder_rule_id')));
                    $query->whereIn('id', $recent, 'and', $operator === 'after');

                    continue;
                }
                if ($field === 'replyAge') {
                    if (! in_array($operator, ['after', 'before'], true) || ! ctype_digit((string) $values)) {
                        continue;
                    }
                    $query->whereRaw("COALESCE((SELECT MAX(CAST(json_extract(reply.value,'$.created') AS INTEGER)) FROM json_each(tickets.comments) AS reply WHERE COALESCE(json_extract(reply.value,'$.deleted'),0)=0),CAST(strftime('%s',tickets.source_created_at) AS INTEGER)*1000) ".($operator === 'after' ? '<=' : '>=').' ?', [now()->subDays((int) $values)->getTimestampMs()]);

                    continue;
                }
                if (! in_array($operator, ['include', 'exclude'], true) || ! is_array($values) || ! $values) {
                    continue;
                }
                $query->where(function ($clause) use ($field, $values) {
                    if (in_array($field, ['status', 'priority'], true)) {
                        $clause->whereNotNull($field)->whereIn($field, $values);
                    } elseif ($field === 'actor') {
                        $clause->actor($values);
                    } elseif ($field === 'resolved') {
                        $clause->whereIn('resolved', array_map(fn ($value) => (int) ($value === 'resolved'), $values));
                    } elseif ($field === 'activity') {
                        $clause->where(function ($part) use ($values) {
                            foreach ($values as $value) {
                                $part->orWhere(fn ($p) => $value === 'unreviewed' ? $p->whereNull('reviewed_version')->orWhereColumn('version', '!=', 'reviewed_version') : $p->whereNotNull('reviewed_version')->whereColumn('version', 'reviewed_version'));
                            }
                        });
                    } elseif ($field === 'reviewLabel') {
                        $clause->reviewLabel($values);
                    } elseif (in_array($field, ['assignee', 'reporter'], true)) {
                        $clause->where(function ($part) use ($field, $values) {
                            $part->where(fn ($known) => $known->whereNotNull($field.'->id')->whereIn($field.'->id', array_values(array_diff($values, ['unassigned']))));
                            if (in_array('unassigned', $values, true)) {
                                $part->orWhereNull($field.'->id');
                            }
                        });
                    } elseif (in_array($field, ['lastReplyRole', 'lastReplyAuthor'], true)) {
                        $author = "(SELECT json_extract(reply.value,'$.author.id') FROM json_each(tickets.comments) AS reply WHERE COALESCE(json_extract(reply.value,'$.deleted'),0)=0 ORDER BY CAST(json_extract(reply.value,'$.created') AS INTEGER) DESC,json_extract(reply.value,'$.id') DESC LIMIT 1)";
                        if ($field === 'lastReplyAuthor') {
                            $clause->whereNotNull(DB::raw($author))->whereIn(DB::raw($author), $values);
                        } else {
                            foreach ($values as $role) {
                                $clause->orWhere(function ($part) use ($role, $author) {
                                    if (in_array($role, ['reporter', 'assignee'], true)) {
                                        $part->whereRaw('COALESCE('.$author.' = json_extract(tickets.'.$role.",'$.id'),0)=1");
                                    } elseif ($role === 'none') {
                                        $part->whereRaw("NOT EXISTS (SELECT 1 FROM json_each(tickets.comments) AS reply WHERE COALESCE(json_extract(reply.value,'$.deleted'),0)=0)");
                                    } else {
                                        $part->whereNotNull(DB::raw($author))->whereRaw($author." != COALESCE(json_extract(tickets.reporter,'$.id'),'') AND ".$author." != COALESCE(json_extract(tickets.assignee,'$.id'),'')");
                                    }
                                });
                            }
                        }
                    } elseif ($field === 'reminderActivity') {
                        $clause->where(function ($part) use ($values) {
                            foreach (array_intersect($values, ['waiting', 'new', 'never']) as $value) {
                                $part->orWhere(fn ($p) => $p->reminderActivity($value));
                            }
                        });
                    } elseif ($field === 'reminder') {
                        $clause->whereIn('id', ReminderRule::whereIn('status', $values)->select('ticket_id'));
                    } elseif ($field === 'meeting') {
                        $clause->meetingState($values, $this->standupDay ?: now()->timezone('Africa/Kigali')->toDateString());
                    } else {
                        $placeholders = implode(',', array_fill(0, count($values), '?'));
                        if ($field === 'tag') {
                            $clause->whereRaw("EXISTS (SELECT 1 FROM json_each(tickets.tags) AS tag WHERE json_extract(tag.value,'$.id') IN ($placeholders))", $values);
                        } else {
                            $name = ['type' => 'Request type', 'area' => 'Area(s)', 'environment' => 'Environment'][$field];
                            $clause->whereRaw("EXISTS (SELECT 1 FROM json_each(tickets.payload,'$.customFields') AS field, json_each(CASE json_type(field.value,'$.value') WHEN 'array' THEN json_extract(field.value,'$.value') WHEN 'object' THEN json_array(json_extract(field.value,'$.value')) ELSE '[]' END) AS choice WHERE json_extract(field.value,'$.name') = ? AND json_extract(choice.value,'$.name') IN ($placeholders))", [$name, ...$values]);
                        }
                    }
                }, null, null, $operator === 'exclude' ? 'and not' : 'and');
            }
        }

        return $query;
    }

    private function shortcutCatalog(): array
    {
        $context = $this->ticketId ? 'ticket' : ($this->section === 'dashboard' && $this->view === 'day' ? 'day' : $this->section);
        $catalog = [];
        foreach (['closure' => ['Ready to close', 'Review explicit reporter completion replies before preparing closure.'], 'standup' => ['Daily dev stand-up', 'Use status to find developer work, internal review and Examination decisions.'], 'review' => ['Ready for review', 'Waiting for reporter feedback. QA and deployment evidence are separate.'], 'qa' => ['Internal verification', 'Internal testing and peer review; no required tag.'], 'development' => ['Developer action', 'Confirmed is ready for development; Being handled is active work.'], 'followup' => ['Needs follow-up', 'Find open tickets quiet for three days.'], 'mine' => ['My next actions', 'Decisions and clarification you recorded for yourself.'], 'pending' => ['Pending requests', 'Triage requests before development.'], 'priority' => ['Priority review', 'Assess impact without automatically increasing priority.'], 'stale' => ['Stale or on hold', 'Review relevance and dependencies.'], 'unclear' => ['Unclear next action', 'Read the evidence and decide who owes the next step.'], 'reporter' => ['Waiting for reporter', 'Review explicit feedback requests.'], 'unreviewed' => ['Unreviewed activity', 'Review new source activity independently of status.']] as $key => [$label,$reason]) {
            $catalog['queue:'.$key] = ['label' => $label, 'reason' => $reason, 'effect' => 'Opens a filtered local view. No ticket changes.', 'kind' => 'queue', 'target' => $key, 'signature' => $key];
        }
        foreach (['day' => ['My day', 'Review recorded work and prepare your daily summary.'], 'actions' => ['Review suggested actions', 'Review proposed corrections before publishing.'], 'qa' => ['Saved investigations', 'Continue a saved question and working notes.'], 'reminders' => ['Reminders', 'Review unsent messages and due checks.'], 'reviews' => ['Drafts', 'Review editable proposals and recorded outcomes.'], 'email' => ['Email intake', 'Select requests without changing your mailbox.']] as $key => [$label,$reason]) {
            $catalog['go:'.$key] = ['label' => $label, 'reason' => $reason, 'effect' => 'Navigates locally. Nothing is sent or published.', 'kind' => 'go', 'target' => $key, 'signature' => $key];
        }
        $catalog['new:request'] = ['label' => 'Create a ticket draft', 'reason' => 'Paste a request or import an email.', 'effect' => 'Opens a local draft. Publication is a separate reviewed action.', 'kind' => 'new', 'target' => 'request', 'signature' => 'new'];
        foreach (Workspace::preference('saved_views', []) as $name => $saved) {
            $catalog['view:'.$name] = ['label' => $name, 'reason' => 'Your saved search and filter combination.', 'effect' => 'Loads a saved local view. No ticket changes.', 'kind' => 'view', 'target' => $name, 'signature' => hash('sha256', json_encode($saved))];
        }
        $rules = in_array($context, ['dashboard', 'reminders', 'ticket'], true) ? ReminderRule::whereIn('status', ['scheduled', 'waiting', 'review'])->when($this->ticketId, fn ($query) => $query->where('ticket_id', $this->ticketId))->orderBy('due_at')->limit(12)->get() : collect();
        $uncertain = DB::table('deliveries')->whereIn('reminder_rule_id', $rules->pluck('id'))->whereIn('status', ['sending', 'uncertain'])->pluck('reminder_rule_id')->all();
        foreach ($rules as $rule) {
            $label = in_array($rule->id, $uncertain) ? 'Reconcile an uncertain email' : ($rule->replyReceived() ? ($rule->recipient_role === 'assignee' ? 'Read the developer reply' : 'Read the reporter reply') : ($rule->status === 'review' ? 'Review changed reminder context' : (! $rule->sent_at ? 'Continue an unsent reminder' : 'Check for a reply')));
            if (now()->timezone('Africa/Kigali')->isWeekend() || $rule->sent_at && $rule->status === 'waiting' && $rule->due_at->isFuture()) {
                continue;
            }
            $catalog['reminder:'.$rule->id] = ['label' => $label, 'reason' => ($rule->reason ?: $rule->subject), 'effect' => 'Opens the saved reminder. It does not send another email.', 'kind' => 'reminder', 'target' => $rule->id, 'signature' => $rule->status.'|'.$rule->updated_at->toIso8601String(), 'suggested' => true, 'rank' => in_array($rule->id, $uncertain) ? 0 : ($rule->status === 'review' ? 1 : 3)];
        }
        foreach (in_array($context, ['dashboard', 'reviews'], true) ? Proposal::whereIn('state', ['conflict', 'uncertain', 'applying'])->orderByDesc('updated_at')->limit(4)->get(['id', 'state', 'updated_at']) : [] as $proposal) {
            $catalog['proposal:'.$proposal->id] = ['label' => $proposal->state === 'conflict' ? 'Review a changed ticket' : 'Check an uncertain publication', 'reason' => 'Proposal #'.$proposal->id.' · '.$proposal->state, 'effect' => 'Opens the recorded proposal. It does not retry publication.', 'kind' => 'proposal', 'target' => $proposal->id, 'signature' => $proposal->state.'|'.$proposal->updated_at, 'suggested' => true, 'rank' => 0];
        }
        $supported = in_array($context, ['dashboard', 'actions'], true) ? Proposal::where('state', 'draft')->where('data->origin', 'ai-review')->latest()->limit(5)->get(['id', 'ticket_id', 'data', 'baseline', 'updated_at']) : collect();
        $versions = Ticket::reminderActivity()->whereIn('id', $supported->pluck('ticket_id'))->get(['id', 'identifier', 'version'])->keyBy('id');
        foreach ($supported as $proposal) {
            $source = $versions->get($proposal->ticket_id);
            if (! $source || $source->version !== YouTrack::version($proposal->baseline ?? [])) {
                continue;
            }
            $catalog['ai-action:'.$proposal->id] = ['label' => 'Review a proposed correction', 'reason' => $source->identifier.' · '.$proposal->data['reason'], 'effect' => 'Opens the evidence and before/after values in Actions. Publication requires explicit review.', 'kind' => 'ai-action', 'target' => $source->identifier, 'signature' => $source->version.'|'.$proposal->updated_at, 'suggested' => true, 'rank' => 3];
        }
        $tickets = in_array($context, ['dashboard', 'tickets', 'ticket'], true) ? Ticket::reminderActivity()->when($this->ticketId, fn ($query) => $query->whereKey($this->ticketId))->where('resolved', false)->where(fn ($q) => $q->whereIn('status', ['Waiting for review', 'IT verification', 'Confirmed', 'Being handled'])->orWhere(fn ($owner) => $owner->actor(['Reporter', 'Product manager'])))->orderByDesc('source_updated_at')->orderByDesc('id')->limit(15)->get(['id', 'identifier', 'summary', 'status', 'comments', 'reporter', 'next_actor', 'action_evidence', 'version', 'reviewed_version']) : collect();
        foreach ($tickets as $ticket) {
            $last = collect($ticket->comments)->reject(fn ($comment) => $comment['deleted'] ?? false)->sortByDesc('created')->first();
            $reporterLast = $last && isset($last['author']['id'], $ticket->reporter['id']) && $last['author']['id'] === $ticket->reporter['id'];
            $reply = $reporterLast && $ticket->version !== $ticket->reviewed_version;
            $waiting = ($ticket->status === 'Waiting for review' || (! isset(Ticket::STATUS_ACTORS[$ticket->status]) && $ticket->next_actor === 'Reporter' && $ticket->action_evidence)) && $last && ! $reporterLast && ($last['created'] ?? 0) <= now()->subDays(3)->getTimestampMs();
            $label = $reply ? 'Read the reporter reply' : ($waiting ? 'Prepare a contextual follow-up' : $ticket->suggestedAction()['label']);
            $catalog['ticket:'.$ticket->id] = ['label' => $label, 'reason' => $ticket->identifier.' · '.($reply ? ($last['text'] ?? '') : (isset(Ticket::STATUS_ACTORS[$ticket->status]) ? $ticket->suggestedAction()['reason'] : ($ticket->action_evidence ?: $ticket->summary))), 'effect' => $waiting ? 'Opens an editable reminder. Read the conversation and verify the recipient; nothing is sent.' : 'Opens the ticket and its evidence. It does not accept a fix or change status.', 'kind' => $waiting ? 'followup' : 'ticket', 'target' => $ticket->id, 'tab' => $reply ? 'conversation' : ($waiting ? 'reminders' : 'overview'), 'signature' => $ticket->version.'|'.$ticket->next_actor.'|'.$ticket->reviewed_version.'|'.($waiting ? 'followup' : ($reply ? 'reply' : 'review')), 'suggested' => true, 'rank' => $reply ? 1 : ($waiting ? 4 : 2)];
        }
        foreach (in_array($context, ['dashboard', 'qa', 'ticket'], true) ? QaReport::where('mode', 'notes')->when($this->ticketId, fn ($query) => $query->where('ticket_id', $this->ticketId))->orderByDesc('updated_at')->limit(3)->get(['id', 'ticket_id', 'report', 'updated_at']) : [] as $report) {
            $catalog['investigation:'.$report->id] = ['label' => 'Continue an investigation', 'reason' => $report->report['title'] ?? ('Investigation #'.$report->id), 'effect' => 'Reopens your saved question and notes. No agent starts automatically.', 'kind' => 'investigation', 'target' => $report->id, 'signature' => $report->updated_at->toIso8601String(), 'suggested' => true, 'rank' => 5];
        }
        if (in_array($context, ['dashboard', 'day'], true) && DB::table('action_events')->where('actor', auth()->user()->email)->where('created_at', '>=', now()->timezone('Africa/Kigali')->startOfDay()->utc())->exists() && ! DailyReview::where('day', now()->timezone('Africa/Kigali')->toDateString())->whereNotNull('summary')->exists()) {
            $catalog['go:day'] = array_merge($catalog['go:day'], ['suggested' => true, 'rank' => 6, 'signature' => now()->timezone('Africa/Kigali')->toDateString()]);
        }
        $reviews = in_array($context, ['dashboard', 'tickets', 'ticket'], true) ? AiReview::where('state', 'ready')->orderByDesc('updated_at')->limit(5)->get(['id', 'input', 'result']) : collect();
        $names = $reviews->flatMap(fn ($review) => array_column($review->result['recommendations'] ?? [], 'ticket'))->unique();
        $current = Ticket::reminderActivity()->when($this->ticketId, fn ($query) => $query->whereKey($this->ticketId))->whereIn('identifier', $names)->get(['id', 'identifier', 'version', 'resolved'])->keyBy('identifier');
        foreach ($reviews as $review) {
            foreach ($review->result['recommendations'] ?? [] as $hint) {
                $ticket = $current->get($hint['ticket']);
                $source = collect($review->input['tickets'])->firstWhere('identifier', $hint['ticket']);
                if (! $ticket || ! $source || ($source['version'] ?? null) !== $ticket->version) {
                    continue;
                }
                $key = 'ticket:'.$ticket->id;
                if ($hint['action'] === 'prepare_followup' && (($catalog[$key]['kind'] ?? '') !== 'followup')) {
                    continue;
                }
                if (! isset($catalog[$key])) {
                    $catalog[$key] = ['label' => 'Review contextual evidence', 'kind' => 'ticket', 'target' => $ticket->id, 'tab' => 'conversation', 'effect' => 'Opens the quoted evidence. AI advice is not a verified outcome.', 'signature' => $ticket->version, 'suggested' => true, 'rank' => 3];
                }
                $catalog[$key]['reason'] = $ticket->identifier.' · '.$hint['reason'].' · “'.$hint['quote'].'”';
                $catalog[$key]['ai_confidence'] = $hint['confidence'];
                if ($hint['action'] === 'read_conversation') {
                    $catalog[$key]['tab'] = 'conversation';
                }
            }
        }

        foreach (['reporter' => 'Reporter follow-ups', 'assignee' => 'Developer follow-ups', 'tags' => 'Optional review tags'] as $key => $label) {
            $catalog['preset:'.$key] = ['label' => $label, 'reason' => 'Apply the agreed filters to this ticket selection.', 'effect' => 'Replaces the current filters. No reminder is sent and no tag is changed.', 'kind' => 'preset', 'target' => $key, 'signature' => $key];
        }
        foreach (Integration::find('youtrack')?->settings['tags'] ?? [] as $tag) {
            if (in_array($tag['name'], ['Review by peers required', 'Processing can continue - review done'], true)) {
                $catalog['tag-view:'.$tag['id']] = ['label' => $tag['name'], 'reason' => 'Show tickets with this optional tag. Status still guides ownership.', 'effect' => 'Changes the tag filter in this section; other filters stay in place.', 'kind' => 'tag-view', 'target' => $tag['id'], 'signature' => $tag['id']];
            }
        }
        if (in_array($context, ['actions', 'qa'], true) && $this->aiTicketIds) {
            $catalog['batch:investigate'] = ['label' => 'Investigate selected tickets', 'reason' => count($this->aiTicketIds).' '.__('tickets selected'), 'effect' => 'Review separate investigations for this filtered selection before saving or running.', 'kind' => 'batch', 'target' => 'investigate', 'signature' => implode(',', $this->aiTicketIds), 'suggested' => true, 'rank' => 0];
        }
        foreach (['unsent' => 'Not sent', 'due' => 'Check due', 'replies' => 'Replies received', 'changes' => 'Other changes', 'sent_today' => 'Sent today', 'history' => 'History'] as $key => $label) {
            $catalog['reminder-view:'.$key] = ['label' => $label, 'reason' => 'Filter the reminders in this section.', 'effect' => 'Changes this reminder list only. Nothing is sent.', 'kind' => 'reminder-view', 'target' => $key, 'signature' => $key];
        }
        if ($context === 'ticket') {
            foreach (['conversation' => 'Read conversation', 'qa' => 'Investigate ticket', 'reminders' => 'Reminder history', 'manage' => 'Manage ticket'] as $tab => $label) {
                $catalog['current:'.$tab] = ['label' => $label, 'reason' => 'Continue with the open ticket.', 'effect' => 'Switches the current ticket view without publishing or starting a run.', 'kind' => 'current', 'target' => $tab, 'signature' => $tab];
            }
        }
        if ($context === 'day') {
            foreach (['add' => 'Add activity', 'summary' => 'Generate factual summary'] as $action => $label) {
                $catalog['day:'.$action] = ['label' => $label, 'reason' => 'Work with the selected day.', 'effect' => 'Uses recorded daily work only. Nothing is emailed or published.', 'kind' => 'day-action', 'target' => $action, 'signature' => $action];
            }
        }
        if ($context === 'settings') {
            foreach (['verify' => 'Verify connection', 'models' => 'Refresh API models'] as $action => $label) {
                $catalog['settings:'.$action] = ['label' => $label, 'reason' => 'Check the configured integration without publishing.', 'effect' => 'Reads connection or model access. It does not send ticket content or run paid inference.', 'kind' => 'settings-action', 'target' => $action, 'signature' => $action];
            }
        }
        if ($context === 'qa') {
            $catalog['investigations:held'] = ['label' => 'Reassess On Hold + Examination', 'reason' => 'Review whether held or examined tickets still need work.', 'effect' => 'Opens a filtered selection. Nothing runs or changes in YouTrack.', 'kind' => 'investigation-start', 'target' => 'held', 'signature' => 'held'];
            $catalog['investigations:all'] = ['label' => 'Start an investigation', 'reason' => 'Choose tickets and define a new question.', 'effect' => 'Opens the shared ticket filters. You review the run first.', 'kind' => 'investigation-start', 'target' => 'all', 'signature' => 'all'];
        }
        $allowed = match ($context) {
            'ticket' => ['current', 'ticket', 'followup', 'reminder', 'investigation'],
            'tickets' => ['queue', 'view', 'preset', 'tag-view', 'ticket', 'followup', 'new'],
            'actions' => ['queue', 'view', 'preset', 'tag-view', 'ai-action', 'batch'],
            'reminders' => ['reminder', 'reminder-view'],
            'qa' => ['investigation', 'queue', 'investigation-start', 'batch'],
            'reviews' => ['proposal', 'new'],
            'email' => ['new'],
            'day' => ['day-action'],
            'settings' => ['settings-action'],
            'dashboard' => ['queue', 'view', 'ticket', 'followup', 'reminder', 'investigation', 'proposal', 'ai-action', 'go', 'new'],
            default => [],
        };
        $catalog = array_filter($catalog, fn ($item, $key) => in_array($item['kind'], $allowed, true)
            && ($item['kind'] !== 'go' || $key === 'go:day')
            && ($context !== 'qa' || $item['kind'] !== 'queue' || $key === 'queue:review')
            && ($item['kind'] !== 'current' || $item['target'] !== $this->ticketTab), ARRAY_FILTER_USE_BOTH);

        return $catalog;
    }

    public function runShortcut(string $key): void
    {
        $item = $this->shortcutCatalog()[$key] ?? null;
        if (! $item) {
            $this->problem = __('This shortcut is no longer available. Current conditions have changed.');

            return;
        }
        $this->showShortcuts = false;
        if (in_array($item['kind'], ['ticket', 'followup', 'reminder', 'investigation', 'new'], true)) {
            $this->showEmailReminder = $this->showDraft = $this->showAiBulk = false;
            if (in_array($item['kind'], ['followup', 'reminder', 'new'], true)) {
                $this->ticketId = null;
            }
        }
        if ($this->section === 'actions' && in_array($item['kind'], ['queue', 'tag-view', 'view'], true)) {
            $this->showActionTickets();
        }
        match ($item['kind']) {
            'ticket' => $this->visitWorkspace('ticket', $item['target'], $item['tab'] ?? 'overview'),
            'followup' => $this->visitWorkspace('new-reminder', $item['target']),
            'reminder' => $this->visitWorkspace('reminder', $item['target']),
            'investigation' => $this->visitWorkspace('investigation', $item['target']),
            'investigation-start' => $this->beginInvestigations($item['target']),
            'ai-action' => $this->redirect(route('desk', ['section' => 'actions', 'aiTab' => 'suggestions', 'search' => $item['target']]), navigate: true),
            'proposal' => $this->visitWorkspace('proposal', $item['target']),
            'new' => $this->visitWorkspace('request'),
            'view' => $this->loadView($item['target']),
            'queue' => $this->section === 'qa' ? $this->redirect(route('desk', ['section' => 'tickets', 'queue' => $item['target']]), navigate: true) : $this->queue = $item['target'],
            'preset' => $this->useActionPreset($item['target']),
            'tag-view' => $this->filters = array_merge($this->filters, ['tag' => ['include' => [$item['target']]]]),
            'reminder-view' => $this->reminderFilter = $item['target'],
            'current' => $this->visitWorkspace('ticket', $this->ticketId, $item['target']),
            'batch' => $this->openBulkInvestigations(),
            'day-action' => $this->dispatch('day-shortcut', action: $item['target']),
            'settings-action' => $item['target'] === 'verify' ? $this->verifyYouTrack() : $this->refreshModels(),
            'go' => $this->redirect($item['target'] === 'day' ? route('dashboard', ['view' => 'day']) : route('desk', $item['target']), navigate: true),
        };
        if ($this->section === 'actions' && in_array($item['kind'], ['queue', 'tag-view', 'preset', 'view'], true)) {
            $this->aiTab = $item['kind'] === 'preset' && $item['target'] === 'tags' ? 'labels' : 'analyze';
        }
        if (in_array($item['kind'], ['queue', 'tag-view', 'reminder-view'], true)) {
            $this->updated($item['kind'] === 'tag-view' ? 'filters' : ($item['kind'] === 'queue' ? 'queue' : 'reminderFilter'));
        }
    }

    public function pinShortcut(string $key): void
    {
        abort_unless(isset($this->shortcutCatalog()[$key]), 422);
        $pins = Workspace::preference('pinned_shortcuts', ['queue:review', 'queue:followup', 'go:day']);
        if (! in_array($key, $pins, true)) {
            $pins[] = $key;
        }
        Workspace::put('pinned_shortcuts', $pins);
        $this->problem = '';
        $this->notice = __('Shortcut pinned. Its action still follows the normal checks.');
    }

    public function unpinShortcut(string $key): void
    {
        Workspace::put('pinned_shortcuts', array_values(array_diff(Workspace::preference('pinned_shortcuts', ['queue:review', 'queue:followup', 'go:day']), [$key])));
    }

    public function moveShortcut(string $key, int $direction): void
    {
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $pins = Workspace::preference('pinned_shortcuts', ['queue:review', 'queue:followup', 'go:day']);
        $visible = array_values(array_intersect($pins, array_keys($this->shortcutCatalog())));
        $index = array_search($key, $visible, true);
        if ($index === false || ! isset($visible[$index + $direction])) {
            return;
        }
        $from = array_search($key, $pins, true);
        $to = array_search($visible[$index + $direction], $pins, true);
        [$pins[$from],$pins[$to]] = [$pins[$to], $pins[$from]];
        Workspace::put('pinned_shortcuts', $pins);
    }

    public function dismissShortcut(string $key): void
    {
        $item = $this->shortcutCatalog()[$key] ?? null;
        if (! $item) {
            return;
        }
        $dismissed = Workspace::preference('dismissed_shortcuts', []);
        $dismissed[$key] = $item['signature'];
        Workspace::put('dismissed_shortcuts', $dismissed);
    }

    private function aiActionsQuery(): Builder
    {
        return Proposal::whereIn('data->origin', ['ai-review', 'manual-action'])->whereIn('ticket_id', $this->ticketQuery()->select('id'))
            ->when($this->aiOrigin, fn ($q) => $q->where('data->origin', $this->aiOrigin))
            ->when($this->aiSuggestedValue, fn ($q) => $q->whereLike('data->suggested', '%'.$this->aiSuggestedValue.'%'))
            ->when($this->aiCreatedAfter && validator(['date' => $this->aiCreatedAfter], ['date' => 'date_format:Y-m-d'])->passes(), fn ($q) => $q->where('created_at', '>=', Carbon::parse($this->aiCreatedAfter, 'Africa/Kigali')->startOfDay()->utc()))
            ->when($this->aiCreatedBefore && validator(['date' => $this->aiCreatedBefore], ['date' => 'date_format:Y-m-d'])->passes(), fn ($q) => $q->where('created_at', '<', Carbon::parse($this->aiCreatedBefore, 'Africa/Kigali')->addDay()->startOfDay()->utc()))
            ->when($this->aiStateFilter, fn ($q) => $q->where('state', $this->aiStateFilter))
            ->when($this->aiFieldFilter, fn ($q) => $q->where('data->field', $this->aiFieldFilter))
            ->when($this->aiConfidence, fn ($q) => $q->where('data->confidence', $this->aiConfidence))
            ->orderByDesc('id');
    }

    protected function ticketQuery(bool $applyQueue = true, bool $applyStatus = true, bool $applyReminded = true)
    {
        $enumMatch = "EXISTS (SELECT 1 FROM json_each(tickets.payload,'$.customFields') AS field, json_each(CASE json_type(field.value,'$.value') WHEN 'array' THEN json_extract(field.value,'$.value') WHEN 'object' THEN json_array(json_extract(field.value,'$.value')) ELSE '[]' END) AS choice WHERE json_extract(field.value,'$.name') = ? AND json_extract(choice.value,'$.name') = ?)";

        return $this->applyTicketFilters(Ticket::query())->when($applyReminded && ! $this->includeReminded && ! isset($this->filters['reminderActivity']), fn ($q) => $q->reminderActivity())->when($applyQueue, fn ($q) => $this->queue === 'standup' ? $q->standup($this->standupDay) : $q->queue($this->queue, $this->followupDays, true))
            ->when(! $this->includeClosed && ! isset($this->filters['resolved']), fn ($q) => $q->where('resolved', false))
            ->when($this->search, function ($query) {
                if (preg_match('/^id:\s*(\S+)\s*$/i', $this->search, $match)) {
                    return $query->where('identifier', strtoupper($match[1]));
                }

                return $query->where(fn ($search) => $search->whereLike('identifier', '%'.$this->search.'%')->orWhereLike('summary', '%'.$this->search.'%')->orWhereLike('description', '%'.$this->search.'%')->orWhereRaw("EXISTS (SELECT 1 FROM json_each(tickets.comments) AS comment WHERE COALESCE(json_extract(comment.value,'$.deleted'),0)=0 AND json_extract(comment.value,'$.text') LIKE ?)", ['%'.$this->search.'%']));
            })
            ->when($applyStatus && $this->status, fn ($q) => $q->where('status', $this->status))
            ->when($this->tagFilter, fn ($q) => $q->whereRaw("EXISTS (SELECT 1 FROM json_each(tickets.tags) AS tag WHERE json_extract(tag.value, '$.id') = ?)", [$this->tagFilter]))
            ->when($this->priority, fn ($q) => $q->where('priority', $this->priority))
            ->when($this->actorFilter, fn ($q) => $q->actor([$this->actorFilter]))
            ->when($this->assigneeFilter !== '', fn ($q) => $this->assigneeFilter === 'unassigned' ? $q->whereNull('assignee->id') : $q->where('assignee->id', $this->assigneeFilter))
            ->when($this->reporterFilter, fn ($q) => $q->where('reporter->id', $this->reporterFilter))
            ->when($this->typeFilter, fn ($q) => $q->whereRaw($enumMatch, ['Request type', $this->typeFilter]))
            ->when($this->areaFilter, fn ($q) => $q->whereRaw($enumMatch, ['Area(s)', $this->areaFilter]))
            ->when($this->queue === 'standup', fn ($q) => $q->with(['latestFinding' => fn ($query) => $query->select('qa_reports.id', 'qa_reports.ticket_id', 'qa_reports.verdict', 'qa_reports.created_at')->selectRaw("json_object('source_version', json_extract(qa_reports.report, '$.source_version')) as report")])->orderByRaw("CASE WHEN NULLIF(json_extract(tickets.assignee,'$.id'),'') IS NULL THEN 1 ELSE 0 END")->orderByRaw("CASE priority WHEN 'Show-stopper' THEN 0 WHEN 'Critical' THEN 1 WHEN 'Major' THEN 2 ELSE 3 END"))
            ->when($this->sort === 'attention' && $this->queue !== 'standup', fn ($q) => $q->orderByRaw('CASE status WHEN ? THEN 0 WHEN ? THEN 1 ELSE 2 END', ['Waiting for review', 'IT verification']))
            ->orderBy(match ($this->sort) {
                'oldest' => 'source_created_at', 'title' => 'summary', default => 'source_updated_at'
            }, $this->queue !== 'standup' && in_array($this->sort, ['attention', 'updated'], true) ? 'desc' : 'asc')->orderByDesc('id');
    }

    public function paginationView(): string
    {
        return 'pagination.desk';
    }

    public function render()
    {
        if (session()->has('desk_notice')) {
            $this->notice = session()->pull('desk_notice');
        }
        $queues = [
            'closure' => ['Ready to close', 'Latest reporter wording confirms completion; review remaining work and acceptance before closing.', 'check'],
            'standup' => ['Daily dev stand-up', 'Use status to find developer work, internal review and Examination decisions.', 'code'],
            'mine' => ['My next actions', 'You recorded Product manager as the next action owner', 'review'],
            'pending' => ['Pending requests', 'Open tickets with source status Pending', 'inbox'],
            'followup' => ['Needs follow-up', 'Open tickets with no visible YouTrack reply within the selected interval; review before reminding', 'clock'],
            'unreviewed' => ['Unreviewed activity', 'Activity you have not marked reviewed in this dashboard; independent of YouTrack status', 'inbox'],
            'review' => ['Ready for review', 'Waiting for reporter feedback. QA and deployment evidence are separate.', 'beaker'],
            'new' => ['New requests', 'Triage new tickets and selected email requests', 'inbox'],
            'replies' => ['New replies', 'Source activity since your last review', 'chat-bubble-left-right'],
            'priority' => ['Priority review', 'Assess impact, workaround and urgency', 'flag'],
            'reporter' => ['Waiting for reporter', 'Waiting for review, plus recorded clarification outside the four agreed phases.', 'clock'],
            'qa' => ['Internal verification', 'Internal testing and peer review; no required tag.', 'beaker'],
            'development' => ['Developer action', 'Confirmed is ready for development; Being handled is active work.', 'code'],
            'stale' => ['Stale or on hold', 'Review relevance and dependencies', 'pause-circle'],
            'unclear' => ['Unclear next action', 'Resolve conflicting or missing evidence', 'question-mark-circle'],
        ];
        $selectedThreads = MailMessage::where(fn ($query) => $query->where('selected', true)->orWhereNotNull('ticket_id'))->select('thread_id');
        $unreadMail = MailMessage::whereIn('thread_id', $selectedThreads)->whereNotIn('remote_id', Workspace::preference('reviewed_mail_ids', []))
            ->where('remote_id', 'not like', 'sent:%');
        $newMail = MailMessage::where('selected', true)->whereNull('ticket_id')->whereNotIn('id', Proposal::where('state', 'applied')->whereNotNull('mail_message_id')->select('mail_message_id'));
        $ticketList = (in_array($this->section, ['dashboard', 'tickets'], true) && ! ($this->section === 'dashboard' && $this->view === 'day')) || ($this->section === 'qa' && in_array($this->investigationView, ['start', 'person'], true)) || ($this->section === 'actions' && in_array($this->aiTab, ['analyze', 'labels'], true));
        $ticketFilters = $ticketList || $this->section === 'actions';
        $counts = [];
        foreach ($ticketFilters || $this->section === 'reports' ? $queues : [] as $key => $value) {
            $counts[$key] = $this->ticketQuery(false)->queue($key, $this->followupDays, true)->count();
        }
        $counts['new'] = ($counts['new'] ?? 0) + ($ticketFilters || $this->section === 'reports' ? (clone $newMail)->count() : 0);
        $counts['replies'] = ($counts['replies'] ?? 0) + ($ticketFilters || $this->section === 'reports' ? (clone $unreadMail)->count() : 0);
        $integrations = Integration::all()->keyBy('name');
        $selectedTicket = $this->ticketId ? Ticket::find($this->ticketId) : null;
        if ($selectedTicket && isset(Ticket::STATUS_ACTORS[$selectedTicket->status])) {
            $this->nextActor = $selectedTicket->next_actor;
        }
        $ticketMeeting = $selectedTicket ? DB::table('standup_items as i')->join('standup_meetings as m', 'm.id', '=', 'i.meeting_id')->where('i.ticket_id', $selectedTicket->id)
            ->orderByDesc('m.day')->orderByDesc('i.id')->get(['i.owner', 'i.decision', 'i.outcome', 'i.due_at', 'i.discussed_at', 'm.day']) : collect();
        $meetingToday = null;
        if ($this->section === 'dashboard' && $this->view !== 'day' && $this->queue !== 'standup') {
            $agenda = DB::table('standup_meetings')->where('day', now()->timezone('Africa/Kigali')->toDateString())->first(['shared_at', 'shared_hash', 'agenda']);
            $meetingToday = match (true) {
                ! $agenda => ['step' => 'Prepare', 'state' => 'Today’s meeting is not prepared yet'],
                ! $agenda->shared_at => ['step' => 'Share', 'state' => 'Agenda ready · not shared yet'],
                $agenda->shared_hash !== hash('sha256', $agenda->agenda) => ['step' => 'Re-share', 'state' => 'Agenda changed since sharing'],
                default => ['step' => 'Discuss', 'state' => 'Agenda shared · ready to discuss'],
            };
        }
        $manualTicket = $this->showEmailReminder ? Ticket::find($this->manualTicketId) : null;
        $message = $this->messageId ? MailMessage::find($this->messageId) : null;
        $selectedProposal = $this->proposalId ? Proposal::find($this->proposalId) : null;
        $sourceFields = $integrations->get('youtrack')?->settings['fields'] ?? [];
        $selectedField = collect($sourceFields)->first(fn ($field) => $field['field']['name'] === $this->proposedField);
        if (! in_array($this->standupGroup, ['developers', 'agents'], true)) {
            $this->standupGroup = 'developers';
        }
        $standupMatches = fn ($ticket) => ((empty($ticket->assignee['id']) || Standups::developerName($ticket->assignee) !== null) ? 'developers' : 'agents') === $this->standupGroup;
        $meetingData = $this->queue === 'standup' ? app(Standups::class)->data($this->standupDay) : null;
        $queueQuery = $ticketList ? $this->ticketQuery()->when($meetingData && $meetingData['meeting'], fn ($q) => $q->whereNotIn('id', $meetingData['items']->pluck('ticket_id')->filter())) : null;
        $queueTickets = $queueQuery && $this->queue === 'standup'
            ? $queueQuery->select(['id', 'identifier', 'summary', 'status', 'priority', 'priority_review', 'assignee', 'reporter', 'source_updated_at', 'synced_at', 'version', 'activities'])->selectRaw(Ticket::standupSignalSql().' as standup_signal')->selectRaw("COALESCE((SELECT json_array(json_object('created', json_extract(reply.value, '$.created'), 'author', json_extract(reply.value, '$.author'), 'text', COALESCE(json_extract(reply.value, '$.text'), ''))) FROM json_each(tickets.comments) AS reply WHERE COALESCE(json_extract(reply.value, '$.deleted'), 0) = 0 ORDER BY CAST(json_extract(reply.value, '$.created') AS INTEGER) DESC, json_extract(reply.value, '$.id') DESC LIMIT 1), '[]') AS comments")->get()
            : $queueQuery?->paginate($this->section === 'dashboard' ? 8 : 20);
        $standupNarrowed = $this->filters || collect(['status', 'priority', 'actorFilter', 'assigneeFilter', 'reporterFilter', 'typeFilter', 'areaFilter', 'tagFilter'])->contains(fn ($property) => $this->$property !== '');
        $visibleItems = $meetingData ? $meetingData['items'] : collect();
        if ($meetingData && ($standupNarrowed || $this->search !== '')) {
            $matching = $this->ticketQuery(false, true, false)->whereIn('id', $visibleItems->pluck('ticket_id')->filter())->pluck('id')->all();
            $needle = mb_strtolower($this->search);
            $visibleItems = $visibleItems->filter(fn ($item) => $item->ticket_id ? in_array($item->ticket_id, $matching) : (! $standupNarrowed && str_contains(mb_strtolower($item->title.' '.$item->question.' '.$item->decision.' '.$item->owner), $needle)))->values();
        }
        $standupItems = $visibleItems->where('audience', $this->standupGroup)->values();
        $standupCounts = ['developers' => 0, 'agents' => 0];
        $standupShortcuts = [];
        if ($meetingData) {
            foreach (array_keys($standupCounts) as $group) {
                $standupCounts[$group] = $visibleItems->where('audience', $group)->count();
            }
            $queueTickets = $queueTickets?->filter($standupMatches)->values();
            $candidateIds = Ticket::query()->standup($this->standupDay)->when(! $this->includeReminded, fn ($q) => $q->reminderActivity())->whereNotIn('id', $meetingData['items']->pluck('ticket_id')->filter())->get(['id', 'assignee'])->filter($standupMatches)->pluck('id')
                ->merge($meetingData['items']->where('audience', $this->standupGroup)->pluck('ticket_id')->filter())->all();
            foreach (self::STANDUP_SHORTCUTS as $key => [$label, $reason, $filters]) {
                $count = Ticket::whereIn('id', $candidateIds)->when(isset($filters['meeting']), fn ($q) => $q->meetingState($filters['meeting']['include'], $this->standupDay), fn ($q) => $q->whereIn('status', $filters['status']['include']))->count();
                if ($count || $this->filters === $filters) {
                    $standupShortcuts[$key] = ['label' => $label, 'reason' => $reason, 'count' => $count, 'active' => $this->filters === $filters && ! $this->search];
                }
            }
        }
        $reminderWeekday = now()->timezone('Africa/Kigali')->isWeekday();
        $personalCounts = PersonalReminder::selectRaw("SUM(CASE WHEN status != 'completed' THEN 1 ELSE 0 END) AS active, SUM(CASE WHEN status != 'completed' AND ? = 1 AND due_at <= ? THEN 1 ELSE 0 END) AS due", [(int) $reminderWeekday, now()])->first();
        $personalSeen = Workspace::preference('personal_reminder_seen', []);
        $personalDue = collect();
        $personalRead = collect();
        $personalUnreadCount = 0;
        $notificationKeys = [];
        foreach (PersonalReminder::where('status', '!=', 'completed')->due()->orderBy('due_at')->select(['id', 'title', 'status', 'due_at', 'last_contacted_at'])->cursor() as $rule) {
            $attentionVersion = $rule->attentionVersion();
            if (($personalSeen[$rule->id] ?? '') !== $attentionVersion) {
                $notificationKeys[] = 'personal:'.$rule->id.':'.$attentionVersion;
                $personalUnreadCount++;
                if ($personalDue->count() < 8) {
                    $personalDue->push($rule);
                }
            } elseif ($personalRead->count() < 8) {
                $personalRead->push($rule);
            }
        }
        $personalDue = $personalDue->concat($personalRead)->take(8);
        $personalRules = $this->section === 'reminders' && $this->reminderKind === 'personal' ? PersonalReminder::query()
            ->when($this->personalFilter === 'completed', fn ($q) => $q->where('status', 'completed'), fn ($q) => $q->where('status', '!=', 'completed'))
            ->when(in_array($this->personalCategory, ['standup-share:', 'standup-topic:', 'ticket-notes:', 'ticket-contact:reporter:', 'ticket-contact:assignee:', 'investigation:', 'daily-plan:', 'daily-note:'], true), fn ($q) => $q->where('origin_key', 'like', $this->personalCategory.'%'))
            ->when($this->personalFilter === 'due', fn ($q) => $q->due())
            ->when(in_array($this->personalFilter, ['waiting', 'replied'], true), fn ($q) => $q->where('status', $this->personalFilter))
            ->when($this->personalSearch !== '', fn ($q) => $q->where(fn ($p) => $p->whereLike('title', '%'.$this->personalSearch.'%')->orWhereLike('contact_name', '%'.$this->personalSearch.'%')->orWhereLike('contact_email', '%'.$this->personalSearch.'%')->orWhereLike('notes', '%'.$this->personalSearch.'%')->orWhereLike('message', '%'.$this->personalSearch.'%')))
            ->orderBy('due_at')->orderBy('id')->paginate(20, pageName: 'personalPage') : collect();
        $personalReminder = $this->personalReminderId ? PersonalReminder::find($this->personalReminderId) : null;
        $dayStart = now()->timezone('Africa/Kigali')->startOfDay()->utc();
        $dayEnd = $dayStart->copy()->addDay();
        $replyReasons = array_values(ReminderRule::REPLY_REASONS);
        $countSql = "SUM(CASE WHEN status = 'scheduled' AND sent_at IS NULL THEN 1 ELSE 0 END) AS unsent, SUM(CASE WHEN status = 'waiting' AND ? = 1 AND due_at <= ? THEN 1 ELSE 0 END) AS due, SUM(CASE WHEN status = 'review' THEN 1 ELSE 0 END) AS needs_review, SUM(CASE WHEN sent_at >= ? AND sent_at < ? THEN 1 ELSE 0 END) AS sent_today, SUM(CASE WHEN status = 'review' AND reason IN (?,?,?,?) THEN 1 ELSE 0 END) AS replies";
        $countBindings = [(int) $reminderWeekday, now(), $dayStart, $dayEnd, ...$replyReasons];
        $emailCounts = ReminderRule::whereJsonContains('channels', 'manual_email')->selectRaw($countSql, $countBindings)->first();
        $pendingReminders = collect();
        $readReminders = collect();
        $unreadReminderIds = [];
        $seenReminders = Workspace::preference('reminder_seen', []);
        $attentionRules = ReminderRule::leftJoin('tickets', 'tickets.id', '=', 'reminder_rules.ticket_id')
            ->whereRaw('? = 1', [(int) $reminderWeekday])->whereJsonContains('channels', 'manual_email')->where(fn ($q) => $q->where(fn ($p) => $p->where('reminder_rules.status', 'scheduled')->whereNull('sent_at'))->orWhere(fn ($p) => $p->where('reminder_rules.status', 'waiting')->where('due_at', '<=', now()))->orWhere('reminder_rules.status', 'review'))
            ->orderByRaw("CASE reminder_rules.status WHEN 'review' THEN 0 WHEN 'waiting' THEN 1 ELSE 2 END")->orderBy('due_at')
            ->select(['reminder_rules.id', 'ticket_id', 'reminder_rules.status', 'due_at', 'sent_at', 'requested_at', 'reason', 'recipient_role', 'recipient_id', 'recipient_name', 'recipient_email', 'subject', 'tickets.version as ticket_version']);
        foreach ($attentionRules->cursor() as $rule) {
            $attentionVersion = $rule->attentionVersion($rule->ticket_version ?? '');
            if (($seenReminders[$rule->id] ?? '') !== $attentionVersion) {
                $notificationKeys[] = 'reminder:'.$rule->id.':'.$attentionVersion;
                $unreadReminderIds[] = $rule->id;
                if ($pendingReminders->count() < 8) {
                    $pendingReminders->push($rule);
                }
            } elseif ($readReminders->count() < 8) {
                $readReminders->push($rule);
            }
        }
        $pendingReminders = $pendingReminders->concat($readReminders)->take(8);
        $standupDeferred = collect(Workspace::preference('standup_deferred', []));
        $hiddenStandupIds = $this->standupDay === now()->timezone('Africa/Kigali')->toDateString() ? $standupDeferred->filter(fn ($row) => ($row['until'] ?? '') > $this->standupDay)->keys() : collect();
        $standupDueIds = $standupDeferred->filter(fn ($row) => $reminderWeekday && ! empty($row['remind_at']) && Carbon::parse($row['remind_at'])->lte(now()))->keys();
        $standupDue = $standupDueIds->isEmpty() ? collect() : Ticket::whereIn('id', $standupDueIds)->standupOwned()->get(['id', 'identifier', 'summary']);
        foreach ($standupDue as $ticket) {
            $notificationKeys[] = 'standup:'.$ticket->id.':'.$standupDeferred[$ticket->id]['remind_at'];
        }
        $hiddenStandup = $this->queue === 'standup' && $hiddenStandupIds->isNotEmpty() ? Ticket::whereIn('id', $hiddenStandupIds)->where('resolved', false)->get(['id', 'identifier', 'summary', 'assignee'])->filter($standupMatches)->values() : collect();
        $reportPeriod = in_array($this->period, [7, 30, 90], true) ? $this->period : 30;
        $reminderBase = ReminderRule::whereJsonContains('channels', 'manual_email')
            ->when(in_array($this->reminderAudience, ['reporter', 'assignee'], true), fn ($q) => $q->where('recipient_role', $this->reminderAudience))
            ->when($this->reminderAudience === 'me', fn ($q) => $q->whereNotNull('sent_at')->whereIn('status', ['waiting', 'review']))
            ->when($this->reminderSearch !== '', fn ($query) => $query->where(fn ($q) => $q->whereLike('subject', '%'.$this->reminderSearch.'%')->orWhereLike('recipient_name', '%'.$this->reminderSearch.'%')->orWhereLike('recipient_email', '%'.$this->reminderSearch.'%')));
        $reminderViewCounts = $this->section === 'reminders' ? (clone $reminderBase)->selectRaw($countSql, $countBindings)->first() : $emailCounts;
        $manualRules = $this->section === 'reminders' ? $reminderBase->when($this->reminderFilter === 'active', fn ($q) => $q->whereIn('status', ['scheduled', 'waiting', 'review']))
            ->when($this->reminderFilter === 'unsent', fn ($q) => $q->where('status', 'scheduled')->whereNull('sent_at'))
            ->when($this->reminderFilter === 'due', fn ($q) => $q->where('status', 'waiting')->due())
            ->when($this->reminderFilter === 'review', fn ($q) => $q->where('status', 'review'))
            ->when($this->reminderFilter === 'replies', fn ($q) => $q->where('status', 'review')->whereIn('reason', $replyReasons))
            ->when($this->reminderFilter === 'changes', fn ($q) => $q->where('status', 'review')->where(fn ($q) => $q->whereNull('reason')->orWhereNotIn('reason', $replyReasons)))
            ->when($this->reminderFilter === 'sent_today', fn ($q) => $q->where('sent_at', '>=', $dayStart)->where('sent_at', '<', $dayEnd))
            ->when($this->reminderFilter === 'history', fn ($q) => $q->whereIn('status', ['replied', 'stopped', 'completed']))
            ->when($this->reminderFilter === 'sent_today', fn ($q) => $q->orderByDesc('sent_at'))
            ->orderBy('due_at')->orderBy('id')->paginate(20, pageName: 'remindersPage') : collect();
        $manualReminder = $this->emailReminderId ? ReminderRule::find($this->emailReminderId) : null;
        $responseRules = $pendingReminders->concat($manualRules)->when($manualReminder, fn ($rows) => $rows->push($manualReminder))->unique('id')->filter(fn ($rule) => $rule->replyReceived());
        $responseTickets = Ticket::whereIn('id', $responseRules->pluck('ticket_id'))->get(['id', 'comments'])->keyBy('id');
        $responseMail = MailMessage::join('mail_messages as linked', 'linked.thread_id', '=', 'mail_messages.thread_id')->whereIn('linked.ticket_id', $responseRules->pluck('ticket_id'))->where('mail_messages.remote_id', 'not like', 'sent:%')->select(['mail_messages.id', 'mail_messages.sender', 'mail_messages.received_at', 'linked.ticket_id as linked_ticket_id'])->distinct()->get()->groupBy('linked_ticket_id');
        $reminderReplies = [];
        foreach ($responseRules as $rule) {
            $after = $rule->sent_at && $rule->sent_at->gt($rule->requested_at) ? $rule->sent_at : $rule->requested_at;
            if (in_array($rule->reason, [ReminderRule::REPLY_REASONS['reporter_comment'], ReminderRule::REPLY_REASONS['assignee_comment']], true)) {
                $comment = collect($responseTickets->get($rule->ticket_id)?->comments ?? [])->filter(fn ($comment) => ! ($comment['deleted'] ?? false) && ($comment['author']['id'] ?? '') === $rule->recipient_id && $comment['created'] > $after->getTimestampMs())->sortByDesc('created')->first();
                if ($comment) {
                    $reminderReplies[$rule->id] = ['at' => Carbon::createFromTimestampMs($comment['created']), 'text' => $comment['text'] ?? '', 'name' => $comment['author']['fullName'] ?? $rule->recipient_name, 'source' => 'YouTrack'];
                }
            } else {
                foreach ($responseMail->get($rule->ticket_id, collect())->sortByDesc('received_at') as $mail) {
                    try {
                        $sender = Address::create($mail->sender)->getAddress();
                    } catch (\InvalidArgumentException) {
                        continue;
                    }
                    if ($mail->received_at->gt($after) && strcasecmp($sender, $rule->recipient_email ?? '') === 0) {
                        $reminderReplies[$rule->id] = ['at' => $mail->received_at, 'text' => '', 'mail_id' => $mail->id, 'name' => $rule->recipient_name, 'source' => 'Email'];
                        break;
                    }
                }
            }
        }
        $replyBodies = MailMessage::whereIn('id', collect($reminderReplies)->pluck('mail_id')->filter())->pluck('body', 'id');
        foreach ($reminderReplies as &$reply) {
            if (isset($reply['mail_id'])) {
                $reply['text'] = $replyBodies->get($reply['mail_id'], '');
            }
        }
        unset($reply);
        $ticketInvestigations = $selectedTicket ? QaReport::where('ticket_id', $selectedTicket->id)->orderByDesc('updated_at')->orderByDesc('id')->limit(50)->get() : collect();
        $unreadInvestigations = QaReport::join('tickets', 'tickets.id', '=', 'qa_reports.ticket_id')
            ->whereNotNull('qa_reports.report->callback_hash')
            ->whereIn('qa_reports.id', QaReport::selectRaw('MAX(id)')->whereNotNull('report->callback_hash')->groupBy('report->parent_investigation_id'))
            ->whereNotIn('qa_reports.id', Workspace::preference('investigation_seen:'.auth()->id(), []));
        $investigationNotificationIds = (clone $unreadInvestigations)->pluck('qa_reports.id');
        $unreadInvestigationCount = $investigationNotificationIds->count();
        $readyInvestigations = $unreadInvestigations->orderByDesc('qa_reports.id')->limit(8)
            ->get(['qa_reports.id', 'qa_reports.ticket_id', 'qa_reports.verdict', 'qa_reports.created_at', 'tickets.identifier', 'tickets.summary']);
        $unreadAiQuery = AiReview::whereIn('state', ['ready', 'failed'])->whereNotIn(DB::raw("id || ':' || state"), Workspace::preference('ai_seen:'.auth()->id(), []));
        $aiNotificationIds = (clone $unreadAiQuery)->pluck(DB::raw("id || ':' || state"));
        $unreadAiCount = $aiNotificationIds->count();
        $readyAiResults = $unreadAiQuery->orderByRaw("CASE WHEN state = 'failed' THEN 0 ELSE 1 END")->orderByDesc('updated_at')->limit(8)->get(['id', 'provider', 'state', 'error', DB::raw("json_object('purpose',json_extract(input,'$.purpose'),'model',json_extract(input,'$.model')) AS input")]);
        $unreadActionQuery = Proposal::whereIn('data->origin', ['ai-review', 'manual-action'])->whereIn('state', ['applied', 'conflict', 'uncertain', 'failed'])->whereNotIn(DB::raw("id || ':' || state"), Workspace::preference('action_seen:'.auth()->id(), []));
        $actionNotificationIds = (clone $unreadActionQuery)->pluck(DB::raw("id || ':' || state"));
        $unreadActionCount = $actionNotificationIds->count();
        $actionNotifications = $unreadActionQuery->orderByRaw("CASE WHEN state = 'applied' THEN 1 ELSE 0 END")->latest('updated_at')->limit(8)->get(['id', 'state', 'data', 'ticket_id']);
        $notificationKeys = [...$notificationKeys, ...$investigationNotificationIds->map(fn ($id) => 'investigation:'.$id), ...$aiNotificationIds->map(fn ($id) => 'ai:'.$id), ...$actionNotificationIds->map(fn ($id) => 'action:'.$id)];
        $assistantReview = $this->assistantReviewId ? AiReview::find($this->assistantReviewId) : null;
        $assistantFilterCount = null;
        if ($assistantReview?->state === 'ready' && ($assistantReview->input['purpose'] ?? '') === 'filters') {
            $preview = new self;
            $preview->section = 'tickets';
            $preview->queue = 'all';
            $preview->filters = [];
            foreach ($assistantReview->result['filters'] as $filter) {
                $preview->filters[$filter['field']][$filter['condition']] = in_array($filter['condition'], ['include', 'exclude'], true) ? $filter['values'] : $filter['values'][0];
            }
            $preview->includeClosed = in_array('resolved', $preview->filters['resolved']['include'] ?? [], true);
            $assistantFilterCount = $preview->ticketQuery()->count();
        }
        $qaQuery = QaReport::query()->when($this->investigationBatch !== '', fn ($q) => $q->where('report->batch_id', $this->investigationBatch))
            ->when($this->investigationSearch !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('report', '%'.$this->investigationSearch.'%')->orWhereIn('ticket_id', Ticket::whereLike('identifier', '%'.$this->investigationSearch.'%')->orWhereLike('summary', '%'.$this->investigationSearch.'%')->select('id'))))->orderByDesc('updated_at')->orderByDesc('id');
        $personQuery = AiReview::where('input->purpose', 'dependencies')->when($this->investigationSearch !== '', fn ($q) => $q->whereLike('input->context->person', '%'.$this->investigationSearch.'%'))->orderByDesc('created_at')->orderByDesc('id');
        $emailQuery = AiReview::where('input->purpose', 'intake')->where('input->context->investigate', true)->when($this->investigationSearch !== '', fn ($q) => $q->whereLike('input', '%'.$this->investigationSearch.'%'))->orderByDesc('updated_at');
        $investigationCounts = $this->section === 'qa' && $this->investigationView === 'saved' ? ['tickets' => (clone $qaQuery)->count(), 'email' => (clone $emailQuery)->count(), 'people' => (clone $personQuery)->count()] : [];
        $qaReports = $this->section === 'qa' && ! in_array($this->investigationSource, ['email', 'people'], true) ? $qaQuery->paginate(20, pageName: 'investigationsPage') : $ticketInvestigations;
        $relatedNames = Ticket::whereIn('id', $qaReports->pluck('ticket_id')->merge($manualRules->pluck('ticket_id'))->merge($pendingReminders->pluck('ticket_id'))->unique())->pluck('identifier', 'id');

        $aiActions = $this->section === 'actions' ? $this->aiActionsQuery()->paginate(20, pageName: 'actionsPage') : collect();
        $aiPreview = $this->showAiBulk ? Proposal::whereIn('id', $this->aiActionIds)->whereIn('data->origin', ['ai-review', 'manual-action'])->where('state', 'draft')->whereIn('data->field', match ($this->aiBulkMode) {
            'status' => ['Status'], 'priority' => ['Priority'], 'assignee' => ['Assignee'], 'tags' => ['Tags'], default => ['Status', 'Priority']
        })->get() : collect();

        $activity = $this->section === 'activity' ? DB::table('action_events')->orderByDesc('id')->paginate(30) : collect();
        $activityTickets = $this->section === 'activity' ? Ticket::whereIn('identifier', $activity->pluck('subject'))->get(['id', 'identifier', 'summary'])->keyBy('identifier') : collect();

        $shortcutCatalog = $this->shortcutCatalog();
        $dismissed = Workspace::preference('dismissed_shortcuts', []);
        $suggestedShortcuts = collect($shortcutCatalog)->filter(fn ($item, $key) => ($item['suggested'] ?? false) && ($dismissed[$key] ?? null) !== $item['signature'])->sortBy('rank');

        if ($meetingData) {
            $this->standupAnalyzeIds = array_values(array_intersect($this->standupAnalyzeIds, $meetingData['items']->where('developer', true)->pluck('id')->all()));
        }
        if ($meetingData && $meetingData['meeting']) {
            $this->standupAgenda = app(Standups::class)->agenda($this->standupDay, $meetingData);
        }

        $dependencyPeople = collect();
        if ($this->section === 'qa' && $this->investigationView === 'person') {
            $people = DB::table('tickets')->selectRaw('reporter AS person')->whereNotNull('reporter')
                ->union(DB::table('tickets')->selectRaw('assignee AS person')->whereNotNull('assignee'))
                ->union(DB::table('tickets')->crossJoin(DB::raw('json_each(tickets.comments) AS reply'))
                    ->whereRaw("COALESCE(json_extract(reply.value,'$.deleted'),0)=0")
                    ->selectRaw("json_extract(reply.value,'$.author') AS person"))
                ->get()->map(fn ($row) => json_decode($row->person ?? '{}', true))
                ->filter(fn ($person) => is_array($person) && collect(['fullName', 'login', 'email'])->contains(fn ($field) => trim($person[$field] ?? '') !== ''));
            $dependencyPeople = $people->groupBy(fn ($person) => $person['id'] ?? mb_strtolower($person['email'] ?? $person['login'] ?? $person['fullName']))
                ->map(function ($identities) {
                    $names = $identities->flatMap(fn ($person) => [app('product-desk.reporter-names')[$person['id'] ?? ''] ?? $person['fullName'] ?? '', $person['login'] ?? '', $person['email'] ?? ''])
                        ->map(fn ($name) => trim($name))->filter()->unique()->values();

                    return $names->implode(' / ');
                })->unique()->sortBy(fn ($name) => mb_strtolower($name))->values();
        }

        return view('livewire.desk', [
            'shortcutTickets' => $this->showShortcuts && mb_strlen(trim($this->shortcutSearch)) >= 2
                ? Ticket::where(fn ($query) => $query->whereLike('identifier', '%'.trim($this->shortcutSearch).'%')->orWhereLike('summary', '%'.trim($this->shortcutSearch).'%'))
                    ->orderByRaw('CASE WHEN UPPER(identifier) = ? THEN 0 ELSE 1 END', [mb_strtoupper(trim($this->shortcutSearch))])->orderByDesc('source_updated_at')->orderBy('id')->limit(6)->get(['id', 'identifier', 'summary', 'status', 'resolved', 'synced_at']) : collect(),
            'statusPipeline' => $this->section === 'dashboard' && $this->view === 'overview' && $this->queue !== 'standup'
                ? $this->ticketQuery(false, false)->reorder()->select('status')->selectRaw("COUNT(*) AS total, SUM(CASE WHEN json_extract(assignee,'$.id') IS NULL THEN 1 ELSE 0 END) AS unassigned")
                    ->groupBy('status')->orderByRaw("CASE status WHEN 'Pending' THEN 0 WHEN 'Confirmed' THEN 1 WHEN 'Being handled' THEN 2 WHEN 'IT verification' THEN 3 WHEN 'Waiting for review' THEN 4 ELSE 5 END")->orderBy('status')->get() : collect(),
            'dependencyPeople' => $dependencyPeople,
            'bulkInvestigationTickets' => $this->showBulkInvestigations ? $this->ticketQuery()->whereIn('id', $this->aiTicketIds)->get(['id', 'identifier', 'summary', 'status', 'synced_at']) : collect(),
            'shortcutCatalog' => $shortcutCatalog, 'suggestedShortcuts' => $suggestedShortcuts, 'pinnedShortcuts' => array_values(array_intersect(Workspace::preference('pinned_shortcuts', ['queue:review', 'queue:followup', 'go:day']), array_keys($shortcutCatalog))),
            'agentHealth' => Workspace::preference('agent_status', []), 'automaticUsed' => $this->section === 'settings' ? DB::table('ai_review_sources')->where('created_at', '>=', now()->timezone('Africa/Kigali')->startOfDay()->utc())->count() : 0,
            'filterOptions' => $ticketFilters ? $this->filterOptions() : [], 'youtrackFavorites' => Workspace::preference('youtrack_favorites', []), 'liveSearch' => $this->liveSearchKey ? Cache::get($this->liveSearchKey) : null,
            'intakeSource' => $selectedProposal?->intake_source_id ? DB::table('intake_sources')->where('id', $selectedProposal->intake_source_id)->first(['id', 'subject', 'sender', 'reference', 'text', 'attachments', DB::raw('raw_email IS NOT NULL AS has_email')]) : null,
            'manualFields' => collect($sourceFields)->keyBy('field.name'),
            'apiModels' => app(AiReviews::class)->models('openai'), 'codexModels' => app(AiReviews::class)->models('codex'),
            'aiActions' => $aiActions, 'aiPreview' => $aiPreview,
            'aiTickets' => Ticket::whereIn('id', $aiActions->pluck('ticket_id')->merge($aiPreview->pluck('ticket_id'))->unique())->get(['id', 'identifier', 'summary'])->keyBy('id'),
            'aiReviews' => $this->section === 'actions' ? AiReview::orderByDesc('created_at')->orderByDesc('id')->paginate(10, ['id', 'provider', 'state', 'created_at', DB::raw("COALESCE(json_extract(input,'$.purpose'),'assessment') AS purpose"), DB::raw("COALESCE(json_extract(input,'$.question'),json_extract(input,'$.owner_feedback'),'') AS question")], 'aiReviewsPage') : collect(),
            'activeAiReview' => $this->aiReviewId ? AiReview::find($this->aiReviewId, ['id', 'provider', 'state', 'created_at', 'error', 'input']) : null,

            'tagOptions' => DB::table('tickets')->crossJoin(DB::raw('json_each(tickets.tags) AS tag'))->selectRaw("json_extract(tag.value, '$.id') AS id, json_extract(tag.value, '$.name') AS name")->whereNotNull(DB::raw("json_extract(tag.value, '$.id')"))->distinct()->orderBy('name')->get(),
            'selectedInvestigation' => $selectedTicket && $this->investigationId ? QaReport::find($this->investigationId) : null,
            'ticketInvestigations' => $ticketInvestigations,
            'latestFindings' => $ticketInvestigations->first(fn ($report) => isset($report->report['callback_hash'])),
            'intakeTargets' => ($this->showDraft || ($selectedProposal?->kind === 'create' && in_array($selectedProposal->state, Proposal::DELETABLE_STATES, true))) ? Ticket::orderByDesc('source_updated_at')->orderByDesc('id')->get(['id', 'identifier', 'summary', 'status']) : collect(),
            'personInvestigations' => $this->section === 'qa' && $this->investigationSource === 'people' ? (clone $personQuery)->paginate(10, ['id', 'state', 'created_at', DB::raw("json_object('context',json_object('person',json_extract(input,'$.context.person'))) AS input")], 'personInvestigationsPage') : collect(),
            'dependencyVersions' => ($assistantReview?->input['purpose'] ?? '') === 'dependencies' ? Ticket::whereIn('identifier', array_column($assistantReview->input['context']['tickets'], 'identifier'))->pluck('version', 'identifier') : collect(),
            'investigationCounts' => $investigationCounts,
            'emailInvestigations' => $this->section === 'qa' && $this->investigationSource === 'email' ? (clone $emailQuery)->paginate(10, ['id', 'state', DB::raw("json_object('context',json_object('title',json_extract(input,'$.context.title'),'investigation_type',json_extract(input,'$.context.investigation_type'),'requester',json_extract(input,'$.context.requester'))) AS input")], 'emailInvestigationsPage') : collect(),
            'draftInvestigation' => $selectedProposal?->kind === 'create' ? AiReview::where('input->context->proposal_id', $selectedProposal->id)->latest('updated_at')->first(['id', 'state']) : null,
            'intakeProposal' => ($assistantReview?->input['context']['investigate'] ?? false) ? Proposal::where('data->intake_review_id', $assistantReview->id)->first(['id', 'state']) : null,
            'assistantSource' => ($assistantReview?->input['context']['investigate'] ?? false) ? DB::table('intake_sources')->where('id', $assistantReview->input['context']['source_id'])->first(['id', 'subject', 'sender', 'reference', 'text', 'attachments', DB::raw('raw_email IS NOT NULL AS has_email')]) : null,
            'assistantReview' => $assistantReview, 'assistantFilterCount' => $assistantFilterCount, 'unreadAiCount' => $unreadAiCount, 'readyAiResults' => $readyAiResults, 'unreadActionCount' => $unreadActionCount, 'actionNotifications' => $actionNotifications,
            'unreadInvestigationCount' => $unreadInvestigationCount, 'readyInvestigations' => $readyInvestigations,
            'feedbackProposal' => $this->feedbackProposalId ? Proposal::where('ticket_id', $this->ticketId)->find($this->feedbackProposalId) : null,
            'ticketReminderRules' => $selectedTicket ? ReminderRule::where('ticket_id', $selectedTicket->id)->whereJsonContains('channels', 'manual_email')->orderByDesc('id')->limit(20)->get() : collect(),
            'reminderWeekday' => $reminderWeekday, 'personalSeen' => $personalSeen, 'personalCounts' => $personalCounts, 'personalDue' => $personalDue, 'personalUnreadCount' => $personalUnreadCount, 'personalRules' => $personalRules, 'personalReminder' => $personalReminder, 'personalHistory' => $personalReminder ? DB::table('action_events')->where('evidence->personal_reminder', $personalReminder->id)->orderByDesc('id')->limit(8)->get() : collect(),
            'emailCounts' => $emailCounts, 'reminderViewCounts' => $reminderViewCounts,
            'pendingReminders' => $pendingReminders, 'unreadReminderIds' => $unreadReminderIds, 'notificationKeys' => $notificationKeys,
            'standupItems' => $standupItems, 'standupCounts' => $standupCounts, 'standupShortcuts' => $standupShortcuts, 'standupNarrowed' => $standupNarrowed || $this->search !== '', 'standupHiddenTopics' => $meetingData ? $meetingData['items']->where('audience', $this->standupGroup)->count() - $standupItems->count() : 0,
            'standupExtraOptions' => $this->queue === 'standup' ? Ticket::standupOwned()->whereNotIn('id', $hiddenStandupIds)->orderBy('identifier')->get(['id', 'identifier', 'summary', 'assignee'])->filter($standupMatches)->values() : collect(),
            'meetingData' => $meetingData,
            'standupOwners' => $this->queue === 'standup' ? ($this->standupGroup === 'developers' ? collect(array_column(Standups::DEVELOPERS, 0)) : Ticket::whereNotNull('assignee')->whereNotIn('assignee->id', array_keys(Standups::DEVELOPERS))->selectRaw("DISTINCT COALESCE(NULLIF(TRIM(json_extract(assignee,'$.fullName')),''),NULLIF(TRIM(json_extract(assignee,'$.login')),'')) AS name")->pluck('name')->merge($standupItems->pluck('owner')))->push($this->standupOwner)->filter()->unique()->sort()->values() : collect(),
            'standupDue' => $standupDue, 'hiddenStandup' => $hiddenStandup,
            'queues' => $queues, 'counts' => $counts, 'integrations' => $integrations, 'queueTickets' => $queueTickets,
            'selectedTicket' => $selectedTicket, 'ticketMeeting' => $ticketMeeting, 'meetingToday' => $meetingToday, 'message' => $message, 'selectedProposal' => $selectedProposal,
            'sourceFields' => $sourceFields, 'selectedField' => $selectedField,
            'ticketChangeDrafts' => $selectedTicket && $this->ticketTab === 'manage' ? Proposal::where('ticket_id', $selectedTicket->id)->whereIn('kind', ['update', 'tag'])->where('state', 'draft')->orderByDesc('id')->get(['id', 'data', 'kind']) : collect(),
            'ticketNames' => $relatedNames,
            'manualRules' => $manualRules,
            'manualTicket' => $manualTicket,
            'manualReminder' => $manualReminder, 'reminderReplies' => $reminderReplies,
            'reminderTickets' => $this->showEmailReminder && ! $manualTicket ? Ticket::orderByDesc('source_updated_at')->orderByDesc('id')->get(['id', 'identifier', 'summary']) : collect(),
            'deliveries' => DB::table('deliveries')->whereIn('reminder_rule_id', $manualRules->pluck('id')->push($this->emailReminderId)->filter())->orderByDesc('id')->limit(100)->get()->groupBy('reminder_rule_id'),
            'reminderSendChannel' => app(Gmail::class)->sendingChannel(),
            'mail' => $this->section === 'email' ? MailMessage::when($this->mailSearch !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('subject', '%'.$this->mailSearch.'%')->orWhereLike('sender', '%'.$this->mailSearch.'%')->orWhereLike('body', '%'.$this->mailSearch.'%')))->orderByDesc('received_at')->paginate(20) : collect(),
            'threadMessages' => $message ? MailMessage::where('thread_id', $message->thread_id)->orderBy('received_at')->get() : collect(),
            'proposals' => $this->section === 'reviews' ? Proposal::when($this->draftStates, fn ($q) => $q->whereIn('state', $this->draftStates))
                ->when($this->draftSearch !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('data->summary', '%'.$this->draftSearch.'%')->orWhereLike('data->display', '%'.$this->draftSearch.'%')->orWhereLike('data->text', '%'.$this->draftSearch.'%')->orWhereIn('ticket_id', Ticket::whereLike('identifier', '%'.$this->draftSearch.'%')->orWhereLike('summary', '%'.$this->draftSearch.'%')->select('id'))))
                ->orderByRaw("CASE WHEN state IN ('conflict','uncertain','failed') THEN 0 WHEN state IN ('draft','applying') THEN 1 ELSE 2 END")->orderByDesc('updated_at')->orderByDesc('id')->paginate(20) : collect(),
            'qaReports' => $qaReports,
            'activity' => $activity, 'activityTickets' => $activityTickets,
            'investigationRuns' => $this->section === 'qa' ? AgentRun::whereIn('qa_report_id', $qaReports->pluck('id'))->whereRaw('id = (SELECT recent.id FROM agent_runs AS recent WHERE recent.qa_report_id = agent_runs.qa_report_id ORDER BY recent.created_at DESC, recent.id DESC LIMIT 1)')->get(['qa_report_id', 'state'])->keyBy('qa_report_id') : collect(),
            'savedViews' => Workspace::preference('saved_views', []), 'mapping' => Workspace::preference('tag_mapping', []),
            'schedulerHeartbeat' => Workspace::preference('scheduler_heartbeat'), 'workerHeartbeat' => Workspace::preference('worker_heartbeat'),
            'newMail' => $this->queue === 'new' ? $newMail->limit(20)->get() : collect(),
            'unreadMail' => $this->queue === 'replies' ? $unreadMail->limit(20)->get() : collect(),
            'metrics' => $this->section === 'reports' ? app(Reports::class)->summarize($reportPeriod) : [],
            'reportPeriod' => $reportPeriod, 'createdCount' => $this->section === 'reports' ? Ticket::where('source_created_at', '>=', now()->subDays($reportPeriod))->count() : 0,
            'priorityDistribution' => $this->section === 'reports' ? Ticket::where('resolved', false)->selectRaw('priority, COUNT(*) as total')->groupBy('priority')->pluck('total', 'priority') : collect(),
        ])->layout('layouts.desk');
    }
}
