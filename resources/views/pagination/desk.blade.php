@if($paginator->hasPages())
<nav class="desk-pagination" aria-label="{{ __('Pagination') }}" wire:key="pagination-{{ $paginator->getPageName() }}">
    <span class="pagination-summary" aria-live="polite">{{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} {{ __('of') }} {{ $paginator->total() }}</span>
    <div class="pagination-controls">
        <button type="button" class="pagination-button" wire:click="previousPage('{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" @disabled($paginator->onFirstPage()) aria-label="{{ __('Previous page') }}">← <span>{{ __('Previous') }}</span></button>
        @foreach($elements as $element)
            @if(is_string($element))
                <span class="pagination-gap" aria-hidden="true">…</span>
            @else
                @foreach($element as $page => $url)
                    <button type="button" class="pagination-button pagination-number" wire:key="{{ $paginator->getPageName() }}-page-{{ $page }}" wire:click="gotoPage({{ $page }}, '{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" @if($page === $paginator->currentPage()) aria-current="page" @endif aria-label="{{ __('Page :page', ['page' => $page]) }}">{{ $page }}</button>
                @endforeach
            @endif
        @endforeach
        <span class="pagination-mobile">{{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>
        <button type="button" class="pagination-button" wire:click="nextPage('{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" @disabled(!$paginator->hasMorePages()) aria-label="{{ __('Next page') }}"><span>{{ __('Next') }}</span> →</button>
    </div>
</nav>
@endif
