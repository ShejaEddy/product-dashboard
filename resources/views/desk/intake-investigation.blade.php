@php
    $caseContext = $assistantReview->input['context'];
    $caseReport = $assistantReview->result['report'] ?? [];
    $caseReady = app(\App\Services\AiReviews::class)->intakeReady($assistantReview);
    $typeMatches = $intakeInvestigationType === $caseContext['investigation_type'];
@endphp
<section class="intake-case" aria-label="{{ __('Email investigation case') }}">
    <div class="section-heading"><div><h3>{{ __(App\Livewire\Desk::INTAKE_INVESTIGATIONS[$caseContext['investigation_type']] ?? 'Custom question') }}</h3></div><span class="badge {{ $intakeProposal?->state === 'applied' ? 'mint' : (in_array($intakeProposal?->state,['uncertain','conflict','failed'],true) ? 'amber' : 'blue') }}">{{ __($intakeProposal?->state ?? 'No publication yet') }}</span></div>
    @if(!empty($caseContext['proposal_id']))<a class="text-button" href="{{ route('workspace.proposal',['reference'=>$caseContext['proposal_id']]) }}" wire:navigate>{{ __('Return to source draft') }} →</a>@endif
    @if(!empty($caseContext['proposal_id']))<details class="compact-details" wire:ignore.self><summary>{{ __('Draft sent for investigation') }}</summary><x-markdown :content="$caseContext['text']"/></details>@endif
    <ol class="intake-stages" aria-label="{{ __('Investigation stages') }}"><li>{{ __('Source saved') }}</li><li>{{ __('Investigate and collect evidence') }}</li><li>{{ __('Review a ticket action') }}</li></ol>
    @if($assistantSource)
        <details class="compact-details intake-source" wire:ignore.self><summary>{{ __('Reporter email and documents') }}</summary>
            <p><strong>{{ $assistantSource->sender }}</strong><br>{{ $assistantSource->reference }}</p>
            @if($assistantSource->has_email)<a class="button secondary" href="{{ route('intake.original',$assistantSource->id) }}">{{ __('Download original email') }}</a>@endif
            <ul class="intake-attachments">@foreach(json_decode($assistantSource->attachments ?? '[]',true) ?? [] as $index=>$file)<li><a href="{{ route('intake.attachment',[$assistantSource->id,$index]) }}">{{ $file['name'] }}</a><span class="helper">{{ $file['mime'] ?? '' }} · {{ number_format(($file['size'] ?? 0)/1024,1) }} KB</span></li>@endforeach</ul>
            <x-markdown :content="$assistantSource->text"/>
        </details>
    @endif
    @if(!empty($caseContext['target']))<p class="info-box">{{ __('Existing ticket') }}: <a href="{{ $this->workspaceUrl('ticket',$caseContext['target']['id']) }}" wire:navigate>{{ $caseContext['target']['identifier'] }} · {{ $caseContext['target']['summary'] }}</a><br>{{ __('A reply is posted before the reviewed Confirmed status change. Nothing is reopened automatically.') }}</p>@endif
    @if($assistantReview->state === 'ready')
        <p class="case-summary">{{ $assistantReview->result['summary'] }}</p>
        @if($caseReport)
            <div class="button-row"><span class="badge">{{ __($caseReport['classification'] ?? ($caseReady ? 'Checks found an issue' : 'Review recorded checks')) }}</span><span class="helper">{{ __($caseReport['environment'] ?? 'Environment unknown') }} · {{ $caseReport['role'] ?? '' }}</span></div>
            @if(!empty($caseReport['recommendation_reason']))<p class="info-box"><strong>{{ __('Suggested next step') }}</strong><br>{{ $caseReport['recommendation_reason'] }}</p>@endif
            @include('desk.investigation-evidence',['evidenceReport'=>$caseReport])
        @else<div class="banner warning" role="status">{{ __('AI prepared wording only. No browser or document-reading checks were performed. Continue with Codex to verify the reported behavior.') }}</div>@endif
        @if(!$caseReady)<p class="helper">{{ in_array($caseReport['recommended_action'] ?? '',['none','close'],true) ? __('No new ticket or reopening is proposed. Review the saved recommendation and limits.') : __('Ticket actions stay unavailable until the required checks support the selected investigation. A missing reproduction is not proof that the reporter was wrong.') }}</p>@endif
        @if($assistantReview->result['content'])<details class="compact-details" wire:ignore.self><summary>{{ __('Proposed ticket wording') }}</summary><x-markdown :content="$assistantReview->result['content']"/></details>@endif
        @if($caseReady)
            @if(!$typeMatches)<p class="field-error" role="alert">{{ __('Run the newly selected type before using its findings.') }}</p>@endif
            @if($intakeProposal)<a class="button primary" href="{{ $this->workspaceUrl('proposal',$intakeProposal->id) }}" wire:navigate>{{ __('Continue in Drafts') }} →</a><p class="helper">{{ __('This result has a saved proposal. Review its text and outcome in Drafts.') }}</p>@endif
            @if($typeMatches && (!$intakeProposal || $intakeEditing))
                @if(!$intakeEditing)<button type="button" class="button primary" wire:click="useAssistantResult">{{ __('Review ticket wording') }} →</button>
                @else
                    <x-markdown-editor :label="__('Ticket wording for review')" wire:model="intakePublicText" rows="7"/>
                    @if(!$intakeProposal)<button type="button" class="button primary" wire:click="prepareIntakeOutcome" wire:loading.attr="disabled">{{ __(!empty($caseContext['target']) ? 'Prepare reply and Confirmed preview' : (!empty($caseContext['proposal_id']) ? 'Update source draft for review' : 'Save investigated ticket draft')) }} →</button><p class="helper">{{ __('This prepares a local proposal. Review its exact text, duplicates and changes in Drafts before publishing.') }}</p>
                    @else<p class="helper">{{ __('Copy any unfinished wording before continuing in Drafts. The existing proposal was not overwritten.') }}</p>@endif
                @endif
            @endif
        @endif
    @else<p class="helper">{{ __('The source case is saved. Choose a method below to start the investigation. Opening or saving this case does not run a model.') }}</p>@endif
</section>
