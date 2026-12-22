@props(['of'])
@if($of->hasPages())
    <nav class="adm-pages" aria-label="Pages">
        @if($of->onFirstPage())<span></span>@else<a class="btn-secondary" href="{{ $of->previousPageUrl() }}">← Précédent</a>@endif
        <span>Page {{ $of->currentPage() }} sur {{ $of->lastPage() }}</span>
        @if($of->hasMorePages())<a class="btn-secondary" href="{{ $of->nextPageUrl() }}">Suivant →</a>@else<span></span>@endif
    </nav>
@endif
