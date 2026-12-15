@extends('layouts.app')

@section('title', $room->label())
@section('theme', '#0f1b2d')
@section('body-class', 'zm-room')

@section('content')
<div id="zm-app" data-state="prejoin">

    {{-- 1. Avant d'entrer : aperçu, nom, micro et caméra. --}}
    <section class="zm-prejoin" data-view="prejoin">
        <a href="{{ route('home') }}" class="zm-brand zm-brand-light"><img src="{{ asset('favicon.svg') }}" alt="" width="30" height="30"> <span>ZUKO <strong>Meet</strong></span></a>
        <div class="zm-prejoin-grid">
            <div class="zm-preview">
                <video data-preview autoplay playsinline muted></video>
                <div class="zm-preview-off" data-preview-off hidden><i class="fa-solid fa-video-slash"></i><span>Caméra coupée</span></div>
                <div class="zm-preview-tools">
                    <button type="button" class="zm-round" data-toggle="audio" aria-pressed="true" title="Couper le micro"><i class="fa-solid fa-microphone"></i></button>
                    <button type="button" class="zm-round" data-toggle="video" aria-pressed="true" title="Couper la caméra"><i class="fa-solid fa-video"></i></button>
                </div>
                <div class="zm-level" data-level aria-hidden="true"><span></span></div>
            </div>

            <form class="zm-prejoin-form" data-join-form novalidate>
                <h1 class="h3 mb-1">{{ $room->label() }}</h1>
                <p class="text-white-50 mb-4">
                    @if ($isHost) Vous organisez cette réunion.
                    @elseif ($room->host_name) Organisée par {{ $room->host_name }}.
                    @endif
                    <span data-present-hint></span>
                </p>

                <label for="zm-name" class="form-label">Votre nom</label>
                <input id="zm-name" class="form-control form-control-lg mb-3" data-name maxlength="80" autocomplete="name" value="{{ $user['name'] ?? '' }}" required>

                <div class="form-check form-switch mb-4">
                    <input class="form-check-input" type="checkbox" role="switch" id="zm-audio-only" data-audio-only>
                    <label class="form-check-label" for="zm-audio-only">Appel audio seulement <span class="text-white-50">(sans caméra, moins de données)</span></label>
                </div>

                <div class="zm-devices mb-4">
                    <label class="form-label small text-white-50 mb-1" for="zm-mic">Micro</label>
                    <select id="zm-mic" class="form-select form-select-sm mb-2" data-device="audioinput"></select>
                    <label class="form-label small text-white-50 mb-1" for="zm-cam">Caméra</label>
                    <select id="zm-cam" class="form-select form-select-sm" data-device="videoinput"></select>
                </div>

                <div class="alert alert-warning small" data-media-error hidden></div>
                <div class="alert alert-danger small" data-join-error hidden></div>

                <button class="btn btn-zm btn-lg w-100" data-join-button>
                    <i class="fa-solid fa-right-to-bracket me-2"></i>{{ $room->lobby && ! $isHost ? 'Demander à participer' : 'Participer' }}
                </button>
                <p class="small text-white-50 mt-3 mb-0"><i class="fa-solid fa-lock me-1"></i>L'image et le son passent directement entre les participants, chiffrés.</p>
                <p class="small mt-2 mb-0"><a class="link-light" href="{{ route('test', ['salle' => $room->code]) }}"><i class="fa-solid fa-stethoscope me-1"></i>Tester mon matériel</a></p>
            </form>
        </div>
    </section>

    {{-- 2. Salle d'attente. --}}
    <section class="zm-center" data-view="waiting" hidden>
        <div class="spinner-border text-warning mb-4" role="status"></div>
        <h1 class="h4">On vous fait entrer…</h1>
        <p class="text-white-50">L'organisateur a été prévenu de votre arrivée. Gardez cette page ouverte.</p>
        <button type="button" class="btn btn-outline-light mt-2" data-leave>Annuler</button>
    </section>

    {{-- 3. La réunion. --}}
    <section class="zm-call" data-view="call" hidden>
        <div class="zm-stage">
            <div class="zm-grid" data-grid></div>
            <aside class="zm-panel" data-panel hidden>
                <header class="zm-panel-head">
                    <h2 class="h6 mb-0" data-panel-title>Messages</h2>
                    <button type="button" class="btn btn-sm btn-link text-white" data-panel-close title="Fermer"><i class="fa-solid fa-xmark"></i></button>
                </header>
                <div class="zm-panel-body" data-panel-body="people">
                    <div data-waiting-list></div>
                    <ul class="zm-people" data-people></ul>
                    @if ($isHost)
                        <div class="form-check form-switch mt-3 small">
                            <input class="form-check-input" type="checkbox" role="switch" id="zm-lobby" data-lobby-switch @checked($room->lobby)>
                            <label class="form-check-label" for="zm-lobby">Salle d'attente : je fais entrer chaque invité</label>
                        </div>
                    @endif
                </div>
                <div class="zm-panel-body zm-chat" data-panel-body="chat">
                    <ol class="zm-messages" data-messages aria-live="polite"></ol>
                    <form class="zm-chat-form" data-chat-form>
                        <label for="zm-chat-input" class="visually-hidden">Message à tous</label>
                        <input id="zm-chat-input" class="form-control" data-chat-input maxlength="2000" placeholder="Message à tous" autocomplete="off">
                        <button class="btn btn-zm" title="Envoyer"><i class="fa-solid fa-paper-plane"></i><span class="visually-hidden">Envoyer</span></button>
                    </form>
                </div>
            </aside>
        </div>

        <footer class="zm-toolbar">
            <div class="zm-toolbar-info d-none d-md-flex">
                <span data-clock></span><span class="mx-2">|</span><span class="text-truncate">{{ $room->label() }}</span>
            </div>
            <div class="zm-toolbar-main">
                <button type="button" class="zm-round" data-toggle="audio" aria-pressed="true" title="Couper le micro (Ctrl+D)"><i class="fa-solid fa-microphone"></i></button>
                <button type="button" class="zm-round" data-toggle="video" aria-pressed="true" title="Couper la caméra (Ctrl+E)"><i class="fa-solid fa-video"></i></button>
                <button type="button" class="zm-round" data-toggle="screen" aria-pressed="false" title="Présenter mon écran"><i class="fa-solid fa-display"></i></button>
                <button type="button" class="zm-round" data-toggle="hand" aria-pressed="false" title="Lever la main"><i class="fa-solid fa-hand"></i></button>
                <div class="dropup">
                    <button type="button" class="zm-round" data-bs-toggle="dropdown" aria-expanded="false" title="Plus d'options"><i class="fa-solid fa-ellipsis-vertical"></i></button>
                    <ul class="dropdown-menu dropdown-menu-dark">
                        <li><button class="dropdown-item" type="button" data-copy-link><i class="fa-solid fa-link me-2"></i>Copier le lien d'invitation</button></li>
                        <li><button class="dropdown-item" type="button" data-share-link hidden><i class="fa-solid fa-share-nodes me-2"></i>Partager le lien</button></li>
                        <li><button class="dropdown-item" type="button" data-fullscreen><i class="fa-solid fa-expand me-2"></i>Plein écran</button></li>
                        <li><button class="dropdown-item" type="button" data-toggle-layout><i class="fa-solid fa-table-cells-large me-2"></i>Changer de disposition</button></li>
                    </ul>
                </div>
                <button type="button" class="zm-round zm-hangup" data-leave title="Quitter la réunion"><i class="fa-solid fa-phone-slash"></i></button>
            </div>
            <div class="zm-toolbar-side">
                <button type="button" class="zm-flat" data-open-panel="people" title="Participants"><i class="fa-solid fa-user-group"></i><span class="zm-badge" data-people-count>1</span><span class="zm-badge zm-badge-alert" data-waiting-count hidden></span></button>
                <button type="button" class="zm-flat" data-open-panel="chat" title="Messages"><i class="fa-solid fa-message"></i><span class="zm-badge zm-badge-alert" data-unread hidden></span></button>
            </div>
        </footer>
    </section>

    {{-- 4. Fin. --}}
    <section class="zm-center" data-view="ended" hidden>
        <i class="fa-solid fa-circle-check fa-3x text-warning mb-4"></i>
        <h1 class="h4" data-ended-title>Vous avez quitté la réunion</h1>
        <p class="text-white-50" data-ended-text></p>
        <div class="d-flex gap-2 justify-content-center mt-2">
            <button type="button" class="btn btn-zm" data-rejoin>Revenir dans la réunion</button>
            <a class="btn btn-outline-light" href="{{ route('home') }}">Accueil</a>
        </div>
    </section>

    <div class="zm-toast" data-toast role="status" aria-live="polite" hidden></div>
</div>

<template data-tile-template>
    <figure class="zm-tile">
        <video autoplay playsinline></video>
        <div class="zm-tile-avatar"><span></span></div>
        <figcaption class="zm-tile-name"><i class="fa-solid fa-microphone-slash zm-muted" hidden></i><i class="fa-solid fa-hand zm-hand" hidden></i><span></span></figcaption>
        <span class="zm-tile-net" hidden title="Connexion en cours"><i class="fa-solid fa-signal"></i></span>
        <button type="button" class="zm-tile-pin" title="Mettre en grand"><i class="fa-solid fa-up-right-and-down-left-from-center"></i></button>
    </figure>
</template>

<script type="application/json" id="zm-config">@json($config)</script>
@endsection

@push('scripts')
<script src="{{ asset('js/zukomeet.js') }}?v={{ @filemtime(public_path('js/zukomeet.js')) }}"></script>
@endpush
