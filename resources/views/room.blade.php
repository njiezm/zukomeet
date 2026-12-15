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
                    <button type="button" class="zm-round" data-blur aria-pressed="false" title="Flouter l'arrière-plan"><i class="fa-solid fa-user-large" aria-hidden="true"></i><span class="visually-hidden">Flouter l'arrière-plan</span></button>
                    <button type="button" class="zm-round" data-bg-open title="Choisir l'arrière-plan (flou ou image)"><i class="fa-solid fa-image" aria-hidden="true"></i><span class="visually-hidden">Choisir l'arrière-plan (flou ou image)</span></button>
                </div>
                <div class="zm-level" data-level aria-hidden="true"><span></span></div>
            </div>

            <form class="zm-prejoin-form" data-join-form novalidate>
                @include('room.branding')
                <h1 class="h3 mb-1">{{ $room->label() }}</h1>
                <p class="text-white-50 mb-4">
                    @if ($role === 'host') Vous organisez cette réunion.
                    @elseif ($role === 'cohost') Vous co-organisez cette réunion.
                    @elseif ($room->host_name) Organisée par {{ $room->host_name }}.
                    @endif
                    <span data-present-hint></span>
                </p>

                <label for="zm-name" class="form-label">Votre nom</label>
                <input id="zm-name" class="form-control form-control-lg mb-3" data-name maxlength="80" autocomplete="name" value="{{ $user['name'] ?? '' }}" required>

                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" role="switch" id="zm-audio-only" data-audio-only>
                    <label class="form-check-label" for="zm-audio-only">Appel audio seulement <span class="text-white-50">(sans caméra, moins de données)</span></label>
                </div>
                <div class="form-check form-switch mb-4">
                    <input class="form-check-input" type="checkbox" role="switch" id="zm-noise" data-noise checked>
                    <label class="form-check-label" for="zm-noise">Réduire le bruit <span class="text-white-50">(clavier, ventilation, rue)</span></label>
                </div>
                <p class="small text-white-50 mt-n3 mb-4" data-blur-missing hidden></p>

                <div class="zm-devices mb-4">
                    <label class="form-label small text-white-50 mb-1" for="zm-mic">Micro</label>
                    <select id="zm-mic" class="form-select form-select-sm mb-2" data-device="audioinput"></select>
                    <label class="form-label small text-white-50 mb-1" for="zm-cam">Caméra</label>
                    <select id="zm-cam" class="form-select form-select-sm" data-device="videoinput"></select>
                </div>
                {{-- Haut-parleur : son de test et sortie choisie (zukomeet-materiel.js). --}}
                <div class="zm-speaker mb-4">
                    <div data-speaker-wrap hidden>
                        <label class="form-label small text-white-50 mb-1" for="zm-speaker">Haut-parleur</label>
                        <select id="zm-speaker" class="form-select form-select-sm mb-2" data-speaker></select>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-light" data-speaker-test><i class="fa-solid fa-volume-high me-2" aria-hidden="true"></i>Tester le son</button>
                </div>

                <div class="alert alert-warning small" data-media-error hidden></div>
                <div class="alert alert-danger small" data-join-error hidden></div>

                <button class="btn btn-zm btn-lg w-100" data-join-button>
                    <i class="fa-solid fa-right-to-bracket me-2"></i>{{ $room->hasLobby() && ! $isHost ? 'Demander à participer' : 'Participer' }}
                </button>
                <p class="small text-white-50 mt-3 mb-0"><i class="fa-solid fa-lock me-1"></i>L'image et le son passent directement entre les participants, chiffrés.</p>
                <p class="small mt-2 mb-0"><a class="link-light" href="{{ route('test', ['salle' => $room->code]) }}"><i class="fa-solid fa-stethoscope me-1"></i>Tester mon matériel</a></p>
            </form>
        </div>
    </section>

    {{-- 2. Salle d'attente. --}}
    <section class="zm-center" data-view="waiting" hidden>
        @include('room.branding', ['compact' => true])
        <div class="spinner-border text-warning mb-4" role="status"></div>
        <h1 class="h4">On vous fait entrer…</h1>
        <p class="text-white-50">L'organisateur a été prévenu de votre arrivée. Gardez cette page ouverte.</p>
        <button type="button" class="btn btn-outline-light mt-2" data-leave>Annuler</button>
    </section>

    {{-- 3. La réunion. --}}
    <section class="zm-call" data-view="call" hidden>
        {{-- Lien proposé (invités, après « Plus tard ») ou lien envoyé aux invités (organisateur). --}}
        <div class="zm-banner" data-banner role="status" hidden>
            <i class="fa-solid fa-arrow-up-right-from-square" data-banner-icon aria-hidden="true"></i>
            <span class="zm-banner-text"><span data-banner-intro></span> <strong data-banner-label></strong></span>
            <a class="btn btn-sm btn-zm" data-banner-open target="_blank" rel="noopener" hidden>Ouvrir</a>
            <button type="button" class="zm-banner-close" data-banner-close aria-label="Fermer ce bandeau"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </div>
        <div class="zm-stage">
            <div class="zm-lock-badge" data-lock-badge role="status" @unless ($room->locked) hidden @endunless><i class="fa-solid fa-lock me-1" aria-hidden="true"></i>Réunion verrouillée</div>
            <div class="zm-grid" data-grid></div>
            <div class="zm-captions" data-captions role="log" aria-live="polite" aria-label="Sous-titres" hidden></div>
            <aside class="zm-panel" data-panel hidden>
                <header class="zm-panel-head">
                    <h2 class="h6 mb-0" data-panel-title>Messages</h2>
                    <button type="button" class="btn btn-sm btn-link text-white" data-panel-close title="Fermer"><i class="fa-solid fa-xmark"></i></button>
                </header>
                <div class="zm-panel-body" data-panel-body="people">
                    <div data-waiting-list></div>
                    <ul class="zm-people" data-people></ul>
                    @if ($isHost)
                        <div class="zm-orga-tools">
                            <button type="button" class="btn btn-sm btn-outline-light" data-mute-all><i class="fa-solid fa-microphone-slash me-1" aria-hidden="true"></i>Couper tous les micros</button>
                            <button type="button" class="btn btn-sm btn-outline-light" data-lock-toggle><i class="fa-solid fa-lock me-1" aria-hidden="true"></i><span data-lock-label>Verrouiller la réunion</span></button>
                        </div>
                    @endif
                    @if ($isHost && $room->isPersonal())
                        <p class="small text-white-50 mt-3 mb-0"><i class="fa-solid fa-shield-halved me-1"></i>Salle personnelle : la salle d'attente reste toujours active, car son lien peut circuler. Votre équipe entre sans attendre.</p>
                    @elseif ($isHost)
                        <div class="form-check form-switch mt-3 small">
                            <input class="form-check-input" type="checkbox" role="switch" id="zm-lobby" data-lobby-switch @checked($room->lobby)>
                            <label class="form-check-label" for="zm-lobby">Salle d'attente : je fais entrer chaque invité</label>
                        </div>
                    @endif
                </div>
                @if ($isHost)
                    <div class="zm-panel-body zm-notes" data-panel-body="notes">
                        <label for="zm-notes" class="small text-white-50 mb-2">Visibles par vous et votre équipe seulement. Envoyées dans ZUKO à la fin.</label>
                        <textarea id="zm-notes" class="form-control" data-notes maxlength="20000" placeholder="Points abordés, décisions, suites à donner…"></textarea>
                        <p class="small text-white-50 mt-2 mb-0" data-notes-status aria-live="polite"></p>
                    </div>
                @endif
                @if ($context)
                    @include('room.context')
                @endif
                <div class="zm-panel-body zm-poll" data-panel-body="poll">
                    <div data-poll-view></div>
                    <p class="small text-white-50" data-poll-empty>{{ $isHost ? 'Posez une question rapide aux participants : chacun répond une fois, les résultats s\'affichent en direct.' : 'Aucun sondage pour l\'instant.' }}</p>
                    @if ($isHost)
                        <form class="zm-poll-form" data-poll-form novalidate>
                            <label for="zm-poll-question" class="form-label fw-bold">Nouveau sondage</label>
                            <input id="zm-poll-question" class="form-control mb-3" data-poll-question maxlength="200" placeholder="Votre question" required>
                            <fieldset>
                                <legend class="small text-white-50 mb-2">Réponses (2 à 5)</legend>
                                <div data-poll-options></div>
                                <button type="button" class="btn btn-sm btn-link px-0" data-poll-add><i class="fa-solid fa-plus me-1" aria-hidden="true"></i>Ajouter une réponse</button>
                            </fieldset>
                            <div class="alert alert-danger small mt-2 mb-0" data-poll-error role="alert" hidden></div>
                            <button class="btn btn-zm w-100 mt-3">Lancer le sondage</button>
                        </form>
                    @endif
                </div>
                <div class="zm-panel-body zm-files" data-panel-body="files">
                    <p class="small text-white-50">Visibles par les participants de cette réunion seulement, effacés à la fin (24 heures au plus). {{ config('zukomeet.files.max_mb') }} Mo au plus par fichier ; programmes et scripts refusés.</p>
                    <input type="file" class="visually-hidden" id="zm-file-input" data-file-input tabindex="-1" aria-hidden="true">
                    <button type="button" class="btn btn-zm w-100" data-file-pick><i class="fa-solid fa-paperclip me-2" aria-hidden="true"></i>Envoyer un fichier</button>
                    <div class="progress mt-2" data-file-progress role="progressbar" aria-label="Envoi du fichier" aria-valuemin="0" aria-valuemax="100" hidden><div class="progress-bar" style="width: 0%"></div></div>
                    <p class="small mt-2 mb-2" data-file-status aria-live="polite"></p>
                    <ul class="zm-files-list" data-files></ul>
                    <p class="small text-white-50" data-files-empty>Aucun fichier pour l'instant.</p>
                </div>
                <div class="zm-panel-body zm-settings" data-panel-body="settings">
                    <h3 class="zm-settings-title">Micro</h3>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="zm-noise-call" data-noise checked>
                        <label class="form-check-label" for="zm-noise-call">Réduire le bruit</label>
                    </div>
                    <p class="small text-white-50">Atténue le clavier, la ventilation, la rue. L'annulation d'écho reste toujours active.</p>
                    <h3 class="zm-settings-title">Caméra</h3>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="zm-blur-call" data-blur-switch>
                        <label class="form-check-label" for="zm-blur-call">Flouter l'arrière-plan</label>
                    </div>
                    <p class="small text-white-50" data-blur-note aria-live="polite"></p>
                    @include('partials.appel-reglages')
                    <h3 class="zm-settings-title">Sous-titres</h3>
                    @if ($isHost)
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="zm-captions-room" data-captions-switch>
                            <label class="form-check-label" for="zm-captions-room">Sous-titres et compte rendu</label>
                        </div>
                        <p class="small text-white-50">
                            Chaque participant donne d'abord son accord ; sa voix est transcrite par son propre navigateur.
                            @if ($room->sendsEvents())
                                Le texte des personnes qui acceptent arrive dans ZUKO à la fin, pour le compte rendu.
                            @else
                                Sous-titres en direct seulement : cette salle n'est pas liée à ZUKO, rien n'est gardé.
                            @endif
                        </p>
                    @endif
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="zm-captions-show" data-captions-show>
                        <label class="form-check-label" for="zm-captions-show">Afficher les sous-titres</label>
                    </div>
                    <p class="small text-white-50 mb-2" data-captions-status aria-live="polite">Les sous-titres ne sont pas activés par l'organisateur.</p>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-consent-change hidden></button>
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
                <div class="dropup">
                    <button type="button" class="zm-round" data-react-button data-bs-toggle="dropdown" aria-expanded="false" title="Réagir ou lever la main"><i class="fa-solid fa-face-smile" aria-hidden="true"></i><span class="visually-hidden">Réagir ou lever la main</span></button>
                    <div class="dropdown-menu dropdown-menu-dark zm-reactions">
                        <div class="zm-reaction-row" role="group" aria-label="Réactions, visibles par tous quelques secondes">
                            <button type="button" class="zm-emoji" data-react="thumbs" title="J'aime" aria-label="J'aime">👍</button>
                            <button type="button" class="zm-emoji" data-react="clap" title="Applaudir" aria-label="Applaudir">👏</button>
                            <button type="button" class="zm-emoji" data-react="heart" title="J'adore" aria-label="J'adore">❤️</button>
                            <button type="button" class="zm-emoji" data-react="laugh" title="Rire" aria-label="Rire">😂</button>
                            <button type="button" class="zm-emoji" data-react="party" title="Bravo" aria-label="Bravo">🎉</button>
                        </div>
                        <button type="button" class="dropdown-item" data-toggle="hand" aria-pressed="false"><span class="me-2" aria-hidden="true">✋</span><span data-hand-label>Lever la main</span></button>
                    </div>
                </div>
                <div class="dropup">
                    <button type="button" class="zm-round" data-bs-toggle="dropdown" aria-expanded="false" title="Plus d'options"><i class="fa-solid fa-ellipsis-vertical"></i></button>
                    <ul class="dropdown-menu dropdown-menu-dark">
                        <li><button class="dropdown-item" type="button" data-invite-open><i class="fa-solid fa-envelope-open-text me-2" aria-hidden="true"></i>Message d'invitation</button></li>
                        <li><button class="dropdown-item" type="button" data-fullscreen><i class="fa-solid fa-expand me-2"></i>Plein écran</button></li>
                        <li><button class="dropdown-item" type="button" data-toggle-layout><i class="fa-solid fa-table-cells-large me-2"></i>Changer de disposition</button></li>
                        {{-- Tableau blanc (zukomeet-tableau.js) et enregistrement, organisateurs sur ordinateur (zukomeet-enregistrement.js). --}}
                        <li><button class="dropdown-item" type="button" data-board-open aria-pressed="false"><i class="fa-solid fa-chalkboard me-2" aria-hidden="true"></i><span data-board-label>Tableau blanc</span></button></li>
                        @if ($isHost)
                            <li data-record-item hidden><button class="dropdown-item" type="button" data-record-open aria-pressed="false"><i class="fa-solid fa-circle-dot me-2 text-danger" aria-hidden="true"></i><span data-record-label>Enregistrer la réunion</span></button></li>
                        @endif
                        <li><button class="dropdown-item" type="button" data-blur aria-pressed="false"><i class="fa-solid fa-user-large me-2" aria-hidden="true"></i><span data-blur-label>Flouter l'arrière-plan</span></button></li>
                        {{-- Confort de l'appel (zukomeet-appel.js). --}}
                        <li><button class="dropdown-item" type="button" data-bg-open><i class="fa-solid fa-image me-2" aria-hidden="true"></i>Arrière-plan (flou ou image)</button></li>
                        <li hidden><button class="dropdown-item" type="button" data-pip><i class="fa-solid fa-clone me-2" aria-hidden="true"></i><span data-pip-label>Image dans l'image</span></button></li>
                        <li class="zm-menu-keys"><button class="dropdown-item" type="button" data-shortcuts-open><i class="fa-solid fa-keyboard me-2" aria-hidden="true"></i>Raccourcis clavier <kbd class="ms-1">?</kbd></button></li>
                        @if (config('zukomeet.files.enabled'))
                            <li class="zm-menu-extra"><button class="dropdown-item" type="button" data-open-panel="files"><i class="fa-solid fa-paperclip me-2" aria-hidden="true"></i>Fichiers</button></li>
                        @endif
                        @if ($isHost)
                            <li class="zm-menu-extra"><button class="dropdown-item" type="button" data-open-panel="notes"><i class="fa-solid fa-pen-to-square me-2" aria-hidden="true"></i>Notes</button></li>
                        @endif
                        <li class="zm-menu-extra"><button class="dropdown-item" type="button" data-open-panel="poll"><i class="fa-solid fa-square-poll-vertical me-2" aria-hidden="true"></i>Sondage</button></li>
                        <li><button class="dropdown-item" type="button" data-open-settings><i class="fa-solid fa-sliders me-2" aria-hidden="true"></i>Réglages (micro, caméra, sous-titres)</button></li>
                        @if ($isHost)
                            @if ($context)
                                <li class="zm-menu-extra"><button class="dropdown-item" type="button" data-open-panel="context"><i class="fa-solid fa-address-card me-2" aria-hidden="true"></i>Fiche client</button></li>
                            @endif
                            <li><button class="dropdown-item" type="button" data-mute-all><i class="fa-solid fa-microphone-slash me-2" aria-hidden="true"></i>Couper tous les micros</button></li>
                            <li><button class="dropdown-item" type="button" data-lock-toggle><i class="fa-solid fa-lock me-2" aria-hidden="true"></i><span data-lock-label>Verrouiller la réunion</span></button></li>
                        @endif
                        @if ($isHost)
                            <li><button class="dropdown-item text-warning" type="button" data-end-all><i class="fa-solid fa-door-closed me-2"></i>Terminer pour tous</button></li>
                        @endif
                        @if ($isHost)
                            {{-- Liens de ZUKO : aussi ajoutés pendant la réunion (zukomeet.js, renderActions). --}}
                            <li data-zuko-head @if ($actions === []) hidden @endif><hr class="dropdown-divider"></li>
                            <li data-zuko-head @if ($actions === []) hidden @endif><h6 class="dropdown-header">Dans ZUKO</h6></li>
                            @foreach ($actions as $i => $action)
                                <li data-zuko-item><a class="dropdown-item" href="{{ $action['url'] }}" target="_blank" rel="noopener"><i class="fa-solid fa-{{ $action['icon'] }} me-2" aria-hidden="true"></i>{{ $action['label'] }}</a></li>
                                @if ($action['push'])
                                    <li data-zuko-item><button class="dropdown-item ps-5 small" type="button" data-push-action="{{ $i }}"><i class="fa-solid fa-share-from-square me-2" aria-hidden="true"></i>Montrer aux invités</button></li>
                                @endif
                            @endforeach
                        @endif
                    </ul>
                </div>
                <button type="button" class="zm-round zm-hangup" data-leave title="Quitter la réunion"><i class="fa-solid fa-phone-slash"></i></button>
            </div>
            <div class="zm-toolbar-side">
                <button type="button" class="zm-flat" data-open-panel="people" title="Participants"><i class="fa-solid fa-user-group"></i><span class="zm-badge" data-people-count>1</span><span class="zm-badge zm-badge-alert" data-waiting-count hidden></span></button>
                @if (config('zukomeet.files.enabled'))
                    <button type="button" class="zm-flat zm-side-extra" data-open-panel="files" title="Fichiers"><i class="fa-solid fa-paperclip" aria-hidden="true"></i><span class="visually-hidden">Fichiers</span><span class="zm-badge zm-badge-alert" data-files-badge hidden></span></button>
                @endif
                <button type="button" class="zm-flat zm-side-extra" data-open-panel="poll" title="Sondage"><i class="fa-solid fa-square-poll-vertical" aria-hidden="true"></i><span class="visually-hidden">Sondage</span><span class="zm-badge zm-badge-alert" data-poll-badge hidden>1</span></button>
                @if ($context)
                    <button type="button" class="zm-flat zm-side-extra" data-open-panel="context" title="Fiche client"><i class="fa-solid fa-address-card" aria-hidden="true"></i><span class="visually-hidden">Fiche client</span></button>
                @endif
                @if ($isHost)
                    <button type="button" class="zm-flat zm-side-extra" data-open-panel="notes" title="Notes"><i class="fa-solid fa-pen-to-square"></i><span class="visually-hidden">Notes</span></button>
                @endif
                <button type="button" class="zm-flat" data-captions-toggle aria-pressed="false" title="Afficher les sous-titres" hidden><i class="fa-solid fa-closed-captioning" aria-hidden="true"></i><span class="visually-hidden">Afficher les sous-titres</span></button>
                <button type="button" class="zm-flat" data-open-panel="chat" title="Messages"><i class="fa-solid fa-message"></i><span class="zm-badge zm-badge-alert" data-unread hidden></span></button>
            </div>
        </footer>
    </section>

    {{-- 4. Fin : merci pour les invités ; résumé et suites à donner pour l'organisateur. --}}
    <section class="zm-center" data-view="ended" hidden>
        <i class="fa-solid fa-circle-check fa-3x text-warning mb-4" aria-hidden="true"></i>
        <h1 class="h4" data-ended-title tabindex="-1">Vous avez quitté la réunion</h1>
        <p class="text-white-50" data-ended-text></p>
        @if ($isHost)
            <div class="zm-summary" data-summary hidden>
                <p class="zm-summary-duration mb-3"><i class="fa-solid fa-clock me-2" aria-hidden="true"></i><span data-summary-duration></span></p>
                <h2 class="zm-summary-title">Participants</h2>
                <ul class="zm-summary-people" data-summary-people></ul>
            </div>
            <div class="zm-summary zm-summary-next" data-next @if ($actions === []) hidden @endif>
                <h2 class="zm-summary-title">Et maintenant ?</h2>
                <div class="d-flex flex-wrap gap-2 justify-content-center" data-next-list>
                    @foreach ($actions as $action)
                        <a class="btn {{ $loop->first ? 'btn-zm' : 'btn-outline-light' }}" href="{{ $action['url'] }}" target="_blank" rel="noopener"><i class="fa-solid fa-{{ $action['icon'] }} me-2" aria-hidden="true"></i>{{ $action['label'] }}</a>
                    @endforeach
                </div>
            </div>
        @endif
        @unless ($isHost)
            @include('room.guest-end')
        @endunless
        <div class="d-flex gap-2 justify-content-center mt-4">
            <button type="button" class="btn btn-zm" data-rejoin>Revenir dans la réunion</button>
            <a class="btn btn-outline-light" href="{{ route('home') }}">Accueil</a>
        </div>
    </section>

    {{-- Lien montré en grand par l'organisateur (« Signer le devis »…). --}}
    <div class="zm-push" data-push role="dialog" aria-modal="true" aria-labelledby="zm-push-label" hidden>
        <div class="zm-push-card">
            <p class="small text-secondary mb-1" data-push-by></p>
            <h2 class="h4 mb-4" id="zm-push-label"><i class="fa-solid me-2" data-push-icon aria-hidden="true"></i><span data-push-label></span></h2>
            <div class="d-flex gap-2 justify-content-center">
                <a class="btn btn-zm btn-lg" data-push-open target="_blank" rel="noopener">Ouvrir</a>
                <button type="button" class="btn btn-outline-secondary btn-lg" data-push-close>Plus tard</button>
            </div>
            <p class="small text-secondary mt-3 mb-0">S'ouvre dans un nouvel onglet : la réunion continue ici.</p>
        </div>
    </div>

    {{-- Accord pour la transcription de sa voix (sous-titres et compte rendu activés par l'organisateur). --}}
    <div class="zm-push" data-consent role="dialog" aria-modal="true" aria-labelledby="zm-consent-title" aria-describedby="zm-consent-text" hidden>
        <div class="zm-push-card">
            <h2 class="h4 mb-3" id="zm-consent-title"><i class="fa-solid fa-closed-captioning me-2" aria-hidden="true"></i>Sous-titres et compte rendu</h2>
            <p id="zm-consent-text" class="mb-2">
                @if ($room->sendsEvents())
                    Votre voix sera transcrite par votre navigateur (Chrome/Edge utilisent un service de reconnaissance de Google). Le texte sera envoyé à l'organisateur pour un compte rendu.
                @else
                    Votre voix sera transcrite par votre navigateur (Chrome/Edge utilisent un service de reconnaissance de Google). Le texte sera affiché en sous-titres aux participants.
                @endif
            </p>
            <p class="small text-secondary mb-4">Sans votre accord, votre voix n'est jamais transcrite. Vous pourrez changer d'avis dans « Réglages ».</p>
            <div class="d-flex gap-2 justify-content-center">
                <button type="button" class="btn btn-zm btn-lg" data-consent-yes>Accepter</button>
                <button type="button" class="btn btn-outline-secondary btn-lg" data-consent-no>Refuser</button>
            </div>
        </div>
    </div>

    {{-- Confirmation (retirer, terminer…) : remplace les fenêtres du navigateur. --}}
    <div class="zm-push" data-ask role="alertdialog" aria-modal="true" aria-labelledby="zm-ask-title" aria-describedby="zm-ask-text" hidden>
        <div class="zm-push-card">
            <h2 class="h4 mb-3" id="zm-ask-title" data-ask-title></h2>
            <p class="mb-4" id="zm-ask-text" data-ask-text></p>
            <div class="d-flex gap-2 justify-content-center flex-wrap">
                <button type="button" class="btn btn-outline-secondary btn-lg" data-ask-no>Annuler</button>
                <button type="button" class="btn btn-danger btn-lg" data-ask-yes>Confirmer</button>
            </div>
        </div>
    </div>

    {{-- Message d'invitation : texte prêt à envoyer, modifiable. --}}
    <div class="zm-push" data-invite role="dialog" aria-modal="true" aria-labelledby="zm-invite-title" hidden>
        <div class="zm-push-card zm-invite-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                <h2 class="h4 mb-0" id="zm-invite-title"><i class="fa-solid fa-envelope-open-text me-2" aria-hidden="true"></i>Message d'invitation</h2>
                <button type="button" class="zm-banner-close" data-invite-close title="Fermer"><i class="fa-solid fa-xmark" aria-hidden="true"></i><span class="visually-hidden">Fermer</span></button>
            </div>
            <p class="small text-secondary mb-3">Modifiez le texte si besoin, puis envoyez-le aux participants.</p>
            <div class="btn-group btn-group-sm mb-3" role="group" aria-label="Langue du message">
                <input type="radio" class="btn-check" name="zm-invite-lang" id="zm-invite-fr" value="fr" data-invite-lang @checked($room->inviteLocale() === 'fr')>
                <label class="btn btn-outline-primary" for="zm-invite-fr" lang="fr">Français</label>
                <input type="radio" class="btn-check" name="zm-invite-lang" id="zm-invite-en" value="en" data-invite-lang @checked($room->inviteLocale() === 'en')>
                <label class="btn btn-outline-primary" for="zm-invite-en" lang="en">English</label>
            </div>
            <label for="zm-invite-text" class="visually-hidden">Texte de l'invitation</label>
            <textarea id="zm-invite-text" class="form-control mb-3" rows="9" data-invite-text spellcheck="true"></textarea>
            <div class="zm-invite-actions">
                <button type="button" class="btn btn-zm" data-invite-copy><i class="fa-solid fa-copy me-2" aria-hidden="true"></i>Copier le message</button>
                <button type="button" class="btn btn-outline-primary" data-invite-share hidden><i class="fa-solid fa-share-nodes me-2" aria-hidden="true"></i>Partager…</button>
                <a class="btn btn-outline-primary" data-invite-whatsapp target="_blank" rel="noopener"><i class="fa-solid fa-comment-dots me-2" aria-hidden="true"></i>WhatsApp</a>
                <a class="btn btn-outline-primary" data-invite-sms><i class="fa-solid fa-comment-sms me-2" aria-hidden="true"></i>SMS</a>
                <a class="btn btn-outline-primary" data-invite-mail><i class="fa-solid fa-envelope me-2" aria-hidden="true"></i>E-mail</a>
            </div>
            @if ($room->icsUrl())
                <div class="zm-invite-actions mt-2" data-invite-agenda>
                    <a class="btn btn-outline-primary" href="{{ $room->icsUrl() }}" download><i class="fa-solid fa-calendar-plus me-2" aria-hidden="true"></i>Fichier agenda (.ics)</a>
                    <a class="btn btn-outline-primary" data-invite-google target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-calendar-days me-2" aria-hidden="true"></i>Google Agenda</a>
                </div>
            @endif
            <div class="d-flex justify-content-between flex-wrap gap-2 mt-3">
                <button type="button" class="btn btn-link btn-sm px-0" data-invite-link><i class="fa-solid fa-link me-1" aria-hidden="true"></i>Copier seulement le lien</button>
                <button type="button" class="btn btn-link btn-sm px-0 text-secondary" data-invite-reset><i class="fa-solid fa-rotate-left me-1" aria-hidden="true"></i>Texte d'origine</button>
            </div>
        </div>
    </div>

    @include('partials.appel-fenetres')

    <div class="zm-toast" data-toast role="status" aria-live="polite" hidden></div>
    <div class="visually-hidden" data-sr-live aria-live="polite"></div>
</div>

<template data-tile-template>
    <figure class="zm-tile">
        <video autoplay playsinline></video>
        <div class="zm-tile-avatar"><span></span></div>
        <figcaption class="zm-tile-name"><i class="fa-solid fa-microphone-slash zm-muted" hidden></i><i class="fa-solid fa-hand zm-hand" hidden></i><i class="fa-solid fa-closed-captioning zm-cc" title="Voix transcrite (accord donné)" hidden></i><span></span></figcaption>
        <span class="zm-tile-net" hidden title="Connexion en cours"><i class="fa-solid fa-signal"></i></span>
        <button type="button" class="zm-tile-pin" title="Mettre en grand"><i class="fa-solid fa-up-right-and-down-left-from-center"></i></button>
        <button type="button" class="zm-tile-full" title="Plein écran" aria-label="Plein écran"><i class="fa-solid fa-expand" aria-hidden="true"></i></button>
        <span class="zm-tile-quality" role="img" aria-label="Connexion bonne" title="Connexion bonne" data-level="3" hidden><i></i><i></i><i></i></span>
    </figure>
</template>

<script type="application/json" id="zm-config">@json($config)</script>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/zukomeet-orga.css') }}?v={{ @filemtime(public_path('css/zukomeet-orga.css')) }}">
<link rel="stylesheet" href="{{ asset('css/zukomeet-appel.css') }}?v={{ @filemtime(public_path('css/zukomeet-appel.css')) }}">
@endpush

@push('scripts')
<script src="{{ asset('js/zukomeet-effects.js') }}?v={{ @filemtime(public_path('js/zukomeet-effects.js')) }}" data-base="{{ asset('vendor/mediapipe') }}/"></script>
{{-- Chargés avant zukomeet.js, qui les appelle (accroches window.ZukoAppel). --}}
<script src="{{ asset('js/zukomeet-materiel.js') }}?v={{ @filemtime(public_path('js/zukomeet-materiel.js')) }}"></script>
<script src="{{ asset('js/zukomeet-appel.js') }}?v={{ @filemtime(public_path('js/zukomeet-appel.js')) }}"></script>
<script src="{{ asset('js/zukomeet.js') }}?v={{ @filemtime(public_path('js/zukomeet.js')) }}"></script>
<script src="{{ asset('js/zukomeet-orga.js') }}?v={{ @filemtime(public_path('js/zukomeet-orga.js')) }}"></script>
<script src="{{ asset('js/zukomeet-tableau.js') }}?v={{ @filemtime(public_path('js/zukomeet-tableau.js')) }}"></script>
<script src="{{ asset('js/zukomeet-enregistrement.js') }}?v={{ @filemtime(public_path('js/zukomeet-enregistrement.js')) }}"></script>
@endpush
