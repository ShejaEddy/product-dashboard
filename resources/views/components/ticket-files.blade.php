@props(['ticket', 'files' => [], 'embedded' => []])
@php
    $groups = collect($files)->unique('id')->groupBy(fn ($file) => !empty($file['size']) ? json_encode([$file['name'], $file['mimeType'] ?? '', $file['size']]) : $file['id']);
    $groups = $groups->filter(fn ($group) => $group->count() > 1 || !in_array((string) $group->first()['id'], $embedded, true));
@endphp
@if($groups->isNotEmpty())
<div class="attachment-grid message-attachments" aria-label="{{ __('Attachments') }}">
@foreach($groups as $group)
    @php
        $attachment=$group->first();
        $imageFile=in_array($attachment['mimeType'] ?? '', ['image/png','image/jpeg','image/gif','image/webp','image/avif']);
    @endphp
    <div class="attachment-file">
        <a class="attachment-preview" @if($imageFile) data-view-image data-image-name="{{ $attachment['name'] }}" @endif x-data="{ failed: false }" href="{{ route('ticket.attachment',[$ticket->id,$attachment['id']]) }}" target="_blank" rel="noopener noreferrer">
            @if(!$group->contains(fn ($file) => in_array((string) $file['id'], $embedded, true)) && in_array($attachment['mimeType'] ?? '', ['image/png','image/jpeg','image/gif','image/webp','image/avif']))<img x-on:error="failed = true" x-show="!failed" src="{{ route('ticket.attachment',[$ticket->id,$attachment['id']]) }}" alt="{{ $attachment['name'] }}" loading="lazy"/><small class="helper image-error" role="alert" x-show="failed" x-cloak>{{ __('Image could not load. Open the ticket in YouTrack or add the image again.') }}</small>@endif
            <span>{{ $attachment['name'] }} {{ $imageFile ? '⤢' : '↗' }}</span>
        </a>
        @if($group->count() > 1)<details class="attachment-versions"><summary>{{ __(':count files with this name', ['count' => $group->count()]) }}</summary><p class="helper">{{ __('One preview is shown. Each source file remains available below.') }}</p>@foreach($group as $file)<a @if($imageFile) data-view-image data-image-name="{{ $file['name'] }}" @endif href="{{ route('ticket.attachment',[$ticket->id,$file['id']]) }}" target="_blank" rel="noopener noreferrer">{{ __('File :number', ['number' => $loop->iteration]) }} · {{ $file['id'] }} ↗</a>@endforeach</details>@endif
    </div>
@endforeach
</div>
@endif
