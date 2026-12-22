@props(['title' => null, 'note' => null, 'flush' => false])
<section {{ $attributes->class(['adm-panel', 'adm-flush' => $flush]) }}>
    @if($title)
        <div class="adm-panel-head"><h2>{{ $title }}</h2>@if($note)<p>{{ $note }}</p>@endif{{ $action ?? '' }}</div>
    @endif
    {{ $slot }}
</section>
