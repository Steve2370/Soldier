{{-- Pages d'administration : coquille de l'application, menu dédié (layouts.partials.admin-nav), feuille de style et graphiques à part. --}}
@extends('layouts.app')

@push('head')
    @vite(['resources/css/admin.css', 'resources/js/admin/index.ts'])
@endpush

@section('content')
    <div class="adm">
        @if($errors->any())
            <div role="alert" class="adm-alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif
        @yield('admin')
    </div>
@endsection
