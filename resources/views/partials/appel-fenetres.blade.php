{{-- Fenêtres de l'appel (zukomeet-appel.js) : arrière-plan et raccourcis clavier. Modèle .zm-push des autres fenêtres. --}}
@php
    // Images fournies (public/img/fonds) : dessins légers créés pour ZUKO Meet, libres de droits.
    $fonds = ['bureau' => 'Bureau', 'salon' => 'Salon', 'nature' => 'Nature', 'degrade' => 'Dégradé ZUKO'];
@endphp
<div class="zm-push" data-bg-dialog role="dialog" aria-modal="true" aria-labelledby="zm-bg-title" hidden>
    <div class="zm-push-card zm-bg-card">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
            <h2 class="h4 mb-0" id="zm-bg-title"><i class="fa-solid fa-image me-2" aria-hidden="true"></i>Arrière-plan</h2>
            <button type="button" class="zm-banner-close" data-bg-close title="Fermer"><i class="fa-solid fa-xmark" aria-hidden="true"></i><span class="visually-hidden">Fermer</span></button>
        </div>
        <p class="small text-secondary mb-3">Calculé sur votre appareil : votre image et vos photos ne sont jamais envoyées.</p>
        <div class="zm-bg-preview">
            <video data-bg-preview autoplay playsinline muted></video>
            <div class="zm-bg-preview-off" data-bg-preview-off hidden><i class="fa-solid fa-video-slash" aria-hidden="true"></i><span>Caméra coupée</span></div>
        </div>
        <div class="zm-bg-grid" role="group" aria-label="Choix de l'arrière-plan">
            <button type="button" class="zm-bg-choice" data-bg="none" aria-pressed="false"><span class="zm-bg-thumb"><i class="fa-solid fa-ban" aria-hidden="true"></i></span><span>Aucun</span></button>
            <button type="button" class="zm-bg-choice" data-bg="blur" aria-pressed="false"><span class="zm-bg-thumb zm-bg-thumb-blur"><i class="fa-solid fa-user-large" aria-hidden="true"></i></span><span>Flou</span></button>
            @foreach ($fonds as $key => $label)
                <button type="button" class="zm-bg-choice" data-bg="img:{{ $key }}" data-bg-src="{{ asset('img/fonds/'.$key.'.svg') }}" aria-pressed="false"><img class="zm-bg-thumb" src="{{ asset('img/fonds/'.$key.'.svg') }}" alt="" loading="lazy" width="128" height="72"><span>{{ $label }}</span></button>
            @endforeach
            <button type="button" class="zm-bg-choice" data-bg="img:mine" aria-pressed="false" hidden><img class="zm-bg-thumb" alt="" width="128" height="72"><span>Mon image</span></button>
            <button type="button" class="zm-bg-choice" data-bg-import><span class="zm-bg-thumb"><i class="fa-solid fa-upload" aria-hidden="true"></i></span><span>Importer mon image</span></button>
        </div>
        <input type="file" accept="image/*" class="visually-hidden" data-bg-file tabindex="-1" aria-hidden="true">
        <p class="small text-danger mb-2" data-bg-missing hidden></p>
        <p class="small mb-3" data-bg-note aria-live="polite"></p>
        <div class="d-flex justify-content-between flex-wrap gap-2">
            <button type="button" class="btn btn-link btn-sm px-0 text-secondary" data-bg-forget hidden><i class="fa-solid fa-trash-can me-1" aria-hidden="true"></i>Effacer mon image de cet appareil</button>
            <button type="button" class="btn btn-zm ms-auto" data-bg-done>Terminé</button>
        </div>
    </div>
</div>

<div class="zm-push" data-shortcuts role="dialog" aria-modal="true" aria-labelledby="zm-shortcuts-title" hidden>
    <div class="zm-push-card zm-shortcuts-card">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
            <h2 class="h4 mb-0" id="zm-shortcuts-title"><i class="fa-solid fa-keyboard me-2" aria-hidden="true"></i>Raccourcis clavier</h2>
            <button type="button" class="zm-banner-close" data-shortcuts-close title="Fermer"><i class="fa-solid fa-xmark" aria-hidden="true"></i><span class="visually-hidden">Fermer</span></button>
        </div>
        <table class="zm-shortcuts">
            <caption class="visually-hidden">Touches utilisables pendant la réunion</caption>
            <tbody>
                <tr><th scope="row"><kbd data-mod>Ctrl</kbd> + <kbd>D</kbd></th><td>Couper ou activer le micro</td></tr>
                <tr><th scope="row"><kbd data-mod>Ctrl</kbd> + <kbd>E</kbd></th><td>Couper ou activer la caméra</td></tr>
                <tr><th scope="row"><kbd>L</kbd></th><td>Lever ou baisser la main</td></tr>
                <tr><th scope="row"><kbd>M</kbd></th><td>Ouvrir ou fermer les messages</td></tr>
                <tr><th scope="row"><kbd>P</kbd></th><td>Ouvrir ou fermer la liste des participants</td></tr>
                <tr><th scope="row"><kbd>F</kbd></th><td>Plein écran (ou le quitter)</td></tr>
                <tr data-shortcut-pip><th scope="row"><kbd>I</kbd></th><td>Image dans l'image</td></tr>
                <tr><th scope="row"><kbd>?</kbd></th><td>Afficher cette liste</td></tr>
                <tr><th scope="row"><kbd>Échap</kbd></th><td>Fermer une fenêtre, quitter le plein écran</td></tr>
                <tr><th scope="row">Double clic</th><td>Mettre une tuile en grand (ou revenir à la mosaïque)</td></tr>
            </tbody>
        </table>
        <p class="small text-secondary mt-3 mb-0">Les touches simples ne marchent pas pendant que vous écrivez (messages, notes).</p>
    </div>
</div>
