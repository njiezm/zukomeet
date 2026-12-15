@extends('layouts.app')

@section('body-class', 'zm-home')

@section('content')
<header class="zm-topbar">
    <a href="{{ route('home') }}" class="zm-brand"><img src="{{ asset('favicon.svg') }}" alt="" width="34" height="34"> <span>ZUKO <strong>Meet</strong></span></a>
    @if ($user)
        <div class="d-flex align-items-center gap-2">
            <span class="zm-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user['name'], 0, 1)) }}</span>
            <span class="d-none d-sm-inline fw-semibold">{{ $user['name'] }}</span>
            <form method="post" action="{{ route('auth.logout') }}">@csrf
                <button class="btn btn-sm btn-link text-secondary" title="Se déconnecter"><i class="fa-solid fa-right-from-bracket"></i><span class="visually-hidden">Se déconnecter</span></button>
            </form>
        </div>
    @endif
</header>

<main class="zm-hero container">
    @if (session('status'))
        <div class="alert alert-info">{{ session('status') }}</div>
    @endif
    <div class="row align-items-center g-5">
        <div class="col-lg-6">
            <h1 class="zm-hero-title">Visio et appels, simplement.</h1>
            <p class="lead text-secondary">Réunions en vidéo ou en audio jusqu'à {{ config('zukomeet.max_participants') }} personnes, partage d'écran et messages. Rien à installer : un lien suffit.</p>

            <div class="d-flex flex-wrap gap-3 align-items-start mt-4">
                @if ($user)
                    <form method="post" action="{{ route('rooms.store') }}">@csrf
                        <button class="btn btn-zm btn-lg"><i class="fa-solid fa-video me-2"></i>Nouvelle réunion</button>
                    </form>
                @endif
                <form method="post" action="{{ route('home.join') }}" class="zm-join flex-grow-1">@csrf
                    <label for="code" class="visually-hidden">Code ou lien de la réunion</label>
                    <div class="input-group input-group-lg">
                        <span class="input-group-text bg-white"><i class="fa-solid fa-keyboard text-secondary"></i></span>
                        <input id="code" name="code" class="form-control @error('code') is-invalid @enderror" value="{{ old('code') }}" placeholder="abc-defg-hij" autocomplete="off" required>
                        <button class="btn btn-outline-primary">Rejoindre</button>
                    </div>
                    @error('code')<div class="small text-danger mt-1">{{ $message }}</div>@enderror
                </form>
            </div>

            <p class="small mt-4 mb-0"><a href="{{ route('test') }}"><i class="fa-solid fa-stethoscope me-1"></i>Tester ma caméra, mon micro et ma connexion</a></p>

            @unless ($user)
                <p class="text-secondary small mt-4 mb-0"><i class="fa-solid fa-circle-info me-1"></i>Pour organiser une réunion, ouvrez ZUKO Meet depuis votre espace <a href="{{ config('zukomeet.zuko.url') }}">ZUKO</a>. Pour rejoindre, il suffit du lien reçu.</p>
            @endunless
        </div>
        <div class="col-lg-6 d-none d-lg-block">
            <div class="zm-illustration" aria-hidden="true">
                <div class="zm-ill-tile"><i class="fa-solid fa-user"></i></div>
                <div class="zm-ill-tile zm-ill-accent"><i class="fa-solid fa-user"></i></div>
                <div class="zm-ill-tile"><i class="fa-solid fa-user"></i></div>
                <div class="zm-ill-tile"><i class="fa-solid fa-desktop"></i></div>
            </div>
        </div>
    </div>

    @if ($user && $rooms->isNotEmpty())
        <section class="mt-5">
            <h2 class="h6 text-uppercase text-secondary fw-bold">Mes réunions récentes</h2>
            <div class="list-group zm-rooms">
                @foreach ($rooms as $room)
                    <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center" href="{{ route('rooms.show', $room) }}">
                        <span><i class="fa-solid fa-video text-secondary me-2"></i>{{ $room->label() }}</span>
                        <span class="small text-secondary font-monospace">{{ $room->code }}</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif
</main>
@endsection
