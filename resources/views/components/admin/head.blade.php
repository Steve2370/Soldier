@props(['title', 'sub' => null, 'period' => null])
<header class="adm-head">
    <div>
        <h1>{{ $title }}</h1>
        @if($sub)<p class="adm-sub">{{ $sub }}</p>@endif
    </div>
    {{ $slot }}
    @if($period)
        <nav class="adm-pills" aria-label="Période">
            @foreach(\App\Services\Insights\Period::CHOICES as $key => $choice)
                <a href="{{ request()->fullUrlWithQuery(['periode' => $key, 'page' => null]) }}" @if($key === $period->key) aria-current="true" @endif>{{ $choice['label'] }}</a>
            @endforeach
        </nav>
    @endif
</header>
