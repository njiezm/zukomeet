@extends('layouts.app')

@section('title', 'Tester mon matériel')
@section('body-class', 'zm-home')

@section('content')
<header class="zm-topbar">
    <a href="{{ route('home') }}" class="zm-brand"><img src="{{ asset('favicon.svg') }}" alt="" width="34" height="34"> <span>ZUKO <strong>Meet</strong></span></a>
    @if ($back)
        <a class="btn btn-zm" href="{{ $back }}"><i class="fa-solid fa-arrow-left me-2"></i>Retour à la réunion</a>
    @endif
</header>

<main class="container zm-check" id="zm-check">
    <h1 class="zm-hero-title h2 mb-1">Tester mon matériel</h1>
    <p class="text-secondary mb-4">Quelques secondes pour vérifier que tout est prêt. Rien n'est enregistré ni envoyé.</p>

    <div class="alert alert-success" data-summary role="status" aria-live="polite" hidden></div>
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" data-permission hidden>
        <span class="flex-grow-1" data-permission-text>La caméra ou le micro sont bloqués.</span>
        <button type="button" class="btn btn-sm btn-zm" data-permission-help><i class="fa-solid fa-circle-question me-2" aria-hidden="true"></i>Comment autoriser ?</button>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <section class="zm-check-card" data-check="camera" aria-labelledby="zm-check-camera">
                <h2 class="h5" id="zm-check-camera"><span class="zm-check-state" data-state-icon></span>Caméra</h2>
                <div class="zm-check-video">
                    <video data-camera autoplay playsinline muted></video>
                    <div class="zm-check-video-off" data-camera-off><i class="fa-solid fa-video-slash"></i></div>
                </div>
                <label for="zm-test-cam" class="form-label small text-secondary mt-3 mb-1">Caméra utilisée</label>
                <select id="zm-test-cam" class="form-select" data-device="videoinput"></select>
                <p class="zm-check-text" data-text>Recherche de la caméra…</p>
            </section>
        </div>

        <div class="col-lg-6 d-flex flex-column gap-4">
            <section class="zm-check-card" data-check="mic" aria-labelledby="zm-check-mic">
                <h2 class="h5" id="zm-check-mic"><span class="zm-check-state" data-state-icon></span>Micro</h2>
                <p class="small text-secondary mb-2">Dites quelques mots : la barre doit bouger.</p>
                <div class="zm-meter" data-meter role="meter" aria-label="Volume du micro" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>
                <label for="zm-test-mic" class="form-label small text-secondary mt-3 mb-1">Micro utilisé</label>
                <select id="zm-test-mic" class="form-select" data-device="audioinput"></select>
                <div class="form-check form-switch mt-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="zm-test-noise" data-noise checked>
                    <label class="form-check-label" for="zm-test-noise">Réduire le bruit <span class="text-secondary">(même réglage que dans vos réunions)</span></label>
                </div>
                <p class="zm-check-text" data-text>Recherche du micro…</p>
            </section>

            <section class="zm-check-card" data-check="speaker" aria-labelledby="zm-check-speaker">
                <h2 class="h5" id="zm-check-speaker"><span class="zm-check-state" data-state-icon></span>Haut-parleur</h2>
                <div data-speaker-wrap hidden>
                    <label for="zm-test-speaker" class="form-label small text-secondary mb-1">Sortie du son</label>
                    <select id="zm-test-speaker" class="form-select mb-3" data-speaker></select>
                </div>
                <button type="button" class="btn btn-outline-primary" data-play><i class="fa-solid fa-volume-high me-2" aria-hidden="true"></i>Tester le son</button>
                <div class="mt-3" data-heard hidden>
                    <p class="mb-2">Avez-vous entendu le son ?</p>
                    <button type="button" class="btn btn-zm btn-sm me-2" data-heard-yes>Oui</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-heard-no>Non</button>
                </div>
                <p class="zm-check-text" data-text>Appuyez sur le bouton, puis dites-nous si vous l'avez entendu.</p>
            </section>
        </div>

        <div class="col-12">
            <section class="zm-check-card" data-check="network" aria-labelledby="zm-check-network">
                <h2 class="h5" id="zm-check-network"><span class="zm-check-state" data-state-icon></span>Connexion</h2>
                <ul class="zm-check-list">
                    <li data-net="server"><span class="zm-check-state" data-state-icon></span><span data-text>Connexion à ZUKO Meet…</span></li>
                    <li data-net="direct"><span class="zm-check-state" data-state-icon></span><span data-text>Recherche d'un chemin vers les autres participants…</span></li>
                    <li data-net="relay"><span class="zm-check-state" data-state-icon></span><span data-text>Recherche du relais…</span></li>
                </ul>
                <button type="button" class="btn btn-outline-primary btn-sm mt-2" data-network-again><i class="fa-solid fa-rotate-right me-2"></i>Refaire le test</button>
            </section>
        </div>
    </div>
</main>

<script type="application/json" id="zm-test-config">@json($config)</script>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/zukomeet-appel.css') }}?v={{ @filemtime(public_path('css/zukomeet-appel.css')) }}">
@endpush

@push('scripts')
<script src="{{ asset('js/zukomeet-materiel.js') }}?v={{ @filemtime(public_path('js/zukomeet-materiel.js')) }}"></script>
<script src="{{ asset('js/zukomeet-test.js') }}?v={{ @filemtime(public_path('js/zukomeet-test.js')) }}"></script>
@endpush
