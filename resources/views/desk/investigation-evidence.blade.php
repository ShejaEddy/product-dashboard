@php($unmatchedImages = collect($evidenceReport['screenshots'] ?? [])->reject(fn($image)=>in_array($image['name'] ?? '',array_column($evidenceReport['checks'] ?? [],'image'),true)))
<section class="investigation-walkthrough" aria-label="{{ __('Investigation steps and evidence') }}">
    <div class="section-heading"><h3>{{ __('Investigation steps and evidence') }}</h3><span class="helper">{{ __('Recorded observations, not inferred from ticket status') }}</span></div>
    @if(!empty($evidenceReport['steps']))<div class="reproduction-overview"><h4>{{ __('Steps to reproduce') }}</h4><ol>@foreach($evidenceReport['steps'] as $step)<li>{{ $step }}</li>@endforeach</ol></div>@endif
    <ol class="evidence-checks">@foreach($evidenceReport['checks'] ?? [] as $check)
        <li class="evidence-check" data-result="{{ $check['status'] }}">
            <div class="section-heading"><h4>{{ $check['criterion'] }}</h4><span class="badge {{ $check['status']==='Fail' ? 'danger' : ($check['status']==='Pass' ? 'mint' : 'amber') }}">{{ __($check['status']) }}</span></div>
            @if(!empty($check['url']))<p class="evidence-screen"><strong>{{ __('Observed screen') }}</strong><a href="{{ $check['url'] }}" target="_blank" rel="noopener noreferrer">{{ $check['url'] }} ↗</a></p>@else<p class="helper">{{ __('No screen was verified for this check.') }}</p>@endif
            @if(!empty($check['public_url']))<p class="evidence-screen"><strong>{{ __('Verified production link') }}</strong><a href="{{ $check['public_url'] }}" target="_blank" rel="noopener noreferrer">{{ $check['public_url'] }} ↗</a></p>@endif
            @if(!empty($check['steps']))<ol>@foreach($check['steps'] as $action)<li>{{ $action }}</li>@endforeach</ol>@endif
            <dl class="evidence-comparison"><div><dt>{{ __('Expected') }}</dt><dd>{{ $check['expected'] }}</dd></div><div><dt>{{ __('Observed') }}</dt><dd>{{ $check['actual'] }}</dd></div></dl>
            <p class="evidence-note"><strong>{{ __('Evidence') }}</strong> {{ $check['evidence'] }}</p>
            @foreach($evidenceReport['screenshots'] ?? [] as $image)@if(($check['image'] ?? '') === ($image['name'] ?? ''))<a class="evidence-image" href="{{ $image['url'] }}" data-view-image><img src="{{ $image['url'] }}" alt="{{ $image['name'] }}" loading="lazy"/><span>{{ $image['name'] }}</span></a>@endif @endforeach
        </li>
    @endforeach</ol>
    @if($unmatchedImages->isNotEmpty())<div class="feedback-thumbnails">@foreach($unmatchedImages as $image)<a href="{{ $image['url'] }}" data-view-image><img src="{{ $image['url'] }}" alt="{{ $image['name'] }}" loading="lazy"/></a>@endforeach</div>@endif
    @if(!empty($evidenceReport['limitations']))<div class="info-box"><strong>{{ __('Limits and unverified work') }}</strong><ul>@foreach($evidenceReport['limitations'] as $limit)<li>{{ $limit }}</li>@endforeach</ul></div>@endif
</section>
