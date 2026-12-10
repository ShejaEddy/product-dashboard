@php
    $snapshots = collect($assistantReview->input['context']['tickets'])->keyBy('identifier');
@endphp
<section class="assistant-result">
    <p>{{ $assistantReview->result['summary'] }}</p>
    <p class="helper">{{ __(':count tickets reviewed. Current dependencies and historical mentions are shown separately. These are conversation findings, not verified application results.', ['count'=>$snapshots->count()]) }}</p>
    @foreach(['current'=>['waiting','paused'], 'mentioned'=>['mentioned']] as $group=>$classifications)
        @php
            $rows = collect($assistantReview->result['dependencies'])->whereIn('classification',$classifications);
        @endphp
        <h4>{{ __($group === 'current' ? 'Current dependencies and holds' : 'Historical involvement or mentions only') }} · {{ $rows->count() }}</h4>
        @forelse($rows as $row)
            @php
                $ticket = $snapshots[$row['ticket']];
                $comment = !empty($row['comment_id']) ? collect($ticket['comments'])->firstWhere('id',$row['comment_id']) : null;
                $sourceUrl = $ticket['url'].($comment ? '#focus=Comments-'.rawurlencode($comment['id']).'.0-0' : '');
            @endphp
            <article class="investigation-list-row">
                <div class="investigation-content">
                    <h3><a href="{{ $ticket['url'] }}" target="_blank" rel="noopener noreferrer">{{ $row['ticket'] }} · {{ $ticket['summary'] }}</a></h3>
                    <div class="investigation-meta"><span class="badge">{{ __($ticket['status']) }}</span><span class="badge">{{ __(['waiting'=>'Input needed','paused'=>'Paused or shared dependency','mentioned'=>'Mention only'][$row['classification']]) }}</span></div>
                    @if(($dependencyVersions[$row['ticket']] ?? null) !== $ticket['version'])<p class="field-error">{{ __('This ticket changed since the investigation. Review its latest conversation before acting.') }}</p>@endif
                    <p>{{ $row['needed'] }}</p>
                    <details><summary>{{ __('Supporting evidence') }}</summary><blockquote>{{ $row['quote'] }}</blockquote><a href="{{ $sourceUrl }}" target="_blank" rel="noopener noreferrer">{{ $comment ? __('Comment from :date', ['date'=>\Illuminate\Support\Carbon::createFromTimestampMs($comment['created'])->timezone('Africa/Kigali')->translatedFormat('d M Y')]) : __('Ticket description') }}</a></details>
                </div>
            </article>
        @empty<p class="helper">{{ __('No tickets in this group.') }}</p>@endforelse
    @endforeach
    <p class="helper">{{ __(':count tickets have no established connection to this person.', ['count'=>collect($assistantReview->result['dependencies'])->where('classification','none')->count()]) }}</p>
</section>
