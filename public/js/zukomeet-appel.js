/*
 * ZUKO Meet : confort pendant l'appel. Chargé AVANT zukomeet.js, qui l'appelle par de courtes accroches
 * (window.ZukoAppel.init, mediaError, sendLimit…) ; une erreur ici n'arrête jamais la réunion.
 *
 *  1. Tuiles : bouton « Plein écran » sur chaque tuile ; sortie audio choisie appliquée aux vidéos.
 *  2. Image dans l'image : menu, touche I, et automatiquement quand on change d'onglet si le navigateur
 *     le permet (Document Picture-in-Picture de Chrome, sinon la vidéo de l'intervenant).
 *  3. Arrière-plan : flou ou image (fournie ou importée, gardée sur l'appareil, jamais envoyée).
 *  4. Qualité du réseau par participant (getStats) ; connexion faible durable : image envoyée allégée,
 *     puis proposition de passer en audio seul.
 *  5. Minuteur : durée passée dans la réunion, temps restant si cfg.endsAt (ISO ou null), alerte à 5 minutes.
 *  6. Raccourcis clavier (touche « ? ») ; 7. Haut-parleur : test et choix de la sortie ;
 *  8. Caméra ou micro refusés : aide selon le navigateur, puis « Réessayer ».
 */
(() => {
    'use strict';

    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const M = window.ZukoMateriel || null;
    const FX = window.ZukoEffects || null;
    let api = null;

    function store(key, value) {
        try {
            if (value) localStorage.setItem(key, value); else localStorage.removeItem(key);
            return true;
        } catch (e) {
            return false;
        }
    }
    function read(key) {
        try { return localStorage.getItem(key); } catch (e) { return null; }
    }
    const inCall = () => api && api.state.view === 'call';

    /* ---------- 1. Tuiles : plein écran et sortie audio ---------- */

    const canFullscreen = !!document.fullscreenEnabled || !!document.webkitFullscreenEnabled;
    const canVideoFullscreen = 'webkitEnterFullscreen' in document.createElement('video');
    const fullscreenElement = () => document.fullscreenElement || document.webkitFullscreenElement || null;

    function tileFullscreen(tile) {
        if (!tile) return;
        if (fullscreenElement() === tile) {
            const exit = document.exitFullscreen || document.webkitExitFullscreen;
            Promise.resolve(exit?.call(document)).catch(() => {});
            return;
        }
        if (canFullscreen) {
            const req = tile.requestFullscreen || tile.webkitRequestFullscreen;
            Promise.resolve(req?.call(tile)).catch(() => api.toast('Plein écran indisponible sur cet appareil.'));
            return;
        }
        // iPhone : seule une vidéo passe en plein écran (lecteur du système).
        const video = tile.querySelector('video');
        try { video.webkitEnterFullscreen(); } catch (e) { api.toast('Plein écran indisponible sur cet appareil.'); }
    }

    function refreshTileButtons() {
        const current = fullscreenElement();
        $$('.zm-tile-full', api.grid).forEach((btn) => {
            const on = btn.closest('.zm-tile') === current;
            const label = on ? 'Quitter le plein écran' : 'Plein écran';
            btn.title = label;
            btn.setAttribute('aria-label', label);
            btn.querySelector('i').className = `fa-solid ${on ? 'fa-compress' : 'fa-expand'}`;
        });
    }

    function prepareTile(tile) {
        if (!tile.classList?.contains('zm-tile')) return;
        if (!tile.classList.contains('is-local')) M?.applyOutput(tile.querySelector('video'));
        refreshTileButtons();
    }

    function setupTiles() {
        const grid = api.grid;
        if (!canFullscreen && !canVideoFullscreen) document.documentElement.classList.add('zm-no-tile-fullscreen');
        grid.addEventListener('click', (e) => {
            const btn = e.target.closest('.zm-tile-full');
            if (btn) tileFullscreen(btn.closest('.zm-tile'));
        });
        // Deux appuis rapides sur « Plein écran » ne doivent pas aussi « mettre en grand » la tuile.
        grid.addEventListener('dblclick', (e) => { if (e.target.closest('.zm-tile-full')) e.stopPropagation(); }, true);
        new MutationObserver((records) => {
            records.forEach((r) => r.addedNodes.forEach((node) => { if (node.nodeType === 1) prepareTile(node); }));
        }).observe(grid, { childList: true });
        $$('.zm-tile', grid).forEach(prepareTile);
        document.addEventListener('fullscreenchange', refreshTileButtons);
        document.addEventListener('webkitfullscreenchange', refreshTileButtons);
    }

    /* ---------- 2. Image dans l'image ---------- */

    const docPip = 'documentPictureInPicture' in window;
    const videoPip = !!document.pictureInPictureEnabled && typeof HTMLVideoElement !== 'undefined' && 'requestPictureInPicture' in HTMLVideoElement.prototype;
    const pip = { win: null, auto: false, timer: null };
    const pipActive = () => !!pip.win || !!document.pictureInPictureElement;

    /** Tuile à montrer : en grand, présentation, personne qui parle, autre participant avec image, puis moi. */
    function pipTile() {
        const tiles = $$('.zm-tile', api.grid);
        const others = tiles.filter((t) => !t.classList.contains('is-local'));
        const withVideo = (t) => !t.classList.contains('no-video') && !!t.querySelector('video')?.srcObject;
        return tiles.find((t) => t.classList.contains('is-pinned') && withVideo(t))
            || others.find((t) => t.classList.contains('is-screen') && withVideo(t))
            || others.find((t) => t.classList.contains('is-speaking') && withVideo(t))
            || others.find(withVideo)
            || others[0]
            || tiles.find(withVideo)
            || tiles[0]
            || null;
    }

    function pipButton(win, icon, label, run) {
        const b = win.document.createElement('button');
        b.type = 'button';
        b.className = 'zm-round';
        b.title = label;
        b.setAttribute('aria-label', label);
        b.innerHTML = `<i class="fa-solid ${icon}" aria-hidden="true"></i>`;
        b.addEventListener('click', run);
        return b;
    }

    async function openDocPip() {
        const win = await window.documentPictureInPicture.requestWindow({ width: 420, height: 270 });
        pip.win = win;
        const doc = win.document;
        $$('link[rel="stylesheet"], style').forEach((node) => doc.head.append(node.cloneNode(true)));
        doc.title = 'ZUKO Meet';
        doc.body.className = 'zm-room zm-pip-body';
        const box = doc.createElement('div');
        box.className = 'zm-pip';
        const video = doc.createElement('video');
        video.autoplay = true;
        video.playsInline = true;
        video.muted = true; // le son continue dans la page de la réunion
        const avatar = doc.createElement('div');
        avatar.className = 'zm-pip-avatar';
        avatar.append(doc.createElement('span'));
        const name = doc.createElement('div');
        name.className = 'zm-pip-name';
        const tools = doc.createElement('div');
        tools.className = 'zm-pip-tools';
        const mic = pipButton(win, 'fa-microphone', 'Micro', () => api.toggle('audio').then(updateDocPip));
        const cam = pipButton(win, 'fa-video', 'Caméra', () => api.toggle('video').then(updateDocPip));
        const back = pipButton(win, 'fa-arrow-up-right-from-square', 'Revenir à la réunion', () => { window.focus(); closePip(); });
        tools.append(mic, cam, back);
        box.append(video, avatar, name, tools);
        doc.body.append(box);
        pip.parts = { video, avatar, name, mic, cam };
        updateDocPip();
        pip.timer = setInterval(updateDocPip, 1000);
        win.addEventListener('pagehide', () => {
            clearInterval(pip.timer);
            pip.win = null;
            pip.parts = null;
            pip.auto = false;
            refreshPipMenu();
        });
    }

    function updateDocPip() {
        if (!pip.win || !pip.parts) return;
        const { video, avatar, name, mic, cam } = pip.parts;
        const tile = pipTile();
        const source = tile?.querySelector('video')?.srcObject || null;
        if (video.srcObject !== source) { video.srcObject = source; video.play().catch(() => {}); }
        video.classList.toggle('is-mirrored', !!tile?.classList.contains('is-mirrored'));
        const noVideo = !tile || tile.classList.contains('no-video');
        video.hidden = noVideo;
        avatar.hidden = !noVideo;
        avatar.firstChild.textContent = tile?.querySelector('.zm-tile-avatar span')?.textContent || '';
        avatar.firstChild.style.background = tile?.style.getPropertyValue('--zm-avatar') || '';
        name.textContent = tile?.querySelector('.zm-tile-name span')?.textContent || '';
        const media = api.state.media;
        mic.classList.toggle('is-off', !media.audio);
        mic.querySelector('i').className = `fa-solid ${media.audio ? 'fa-microphone' : 'fa-microphone-slash'}`;
        mic.title = media.audio ? 'Couper le micro' : 'Activer le micro';
        mic.setAttribute('aria-label', mic.title);
        cam.classList.toggle('is-off', !media.video);
        cam.querySelector('i').className = `fa-solid ${media.video ? 'fa-video' : 'fa-video-slash'}`;
        cam.title = media.video ? 'Couper la caméra' : 'Activer la caméra';
        cam.setAttribute('aria-label', cam.title);
    }

    async function openVideoPip(auto) {
        const tile = pipTile();
        const video = tile?.querySelector('video');
        if (!video || !video.srcObject || tile.classList.contains('no-video')) {
            if (!auto) api.toast('Aucune image à afficher pour l\'instant.');
            return;
        }
        try {
            await video.requestPictureInPicture();
            pip.auto = auto;
        } catch (e) {
            if (!auto) api.toast('Image dans l\'image impossible pour le moment.');
        }
    }

    /** auto : ouverte parce qu'on a quitté l'onglet (refermée au retour) ; sans geste, le navigateur peut refuser. */
    async function openPip(auto) {
        if (!inCall() || pipActive()) return;
        if (docPip) {
            try {
                await openDocPip();
                pip.auto = auto;
                refreshPipMenu();
                return;
            } catch (e) { /* refusé : on essaie la vidéo seule */ }
        }
        if (videoPip) await openVideoPip(auto);
        refreshPipMenu();
    }

    function closePip() {
        try { pip.win?.close(); } catch (e) { /* déjà fermée */ }
        if (document.pictureInPictureElement) document.exitPictureInPicture().catch(() => {});
        pip.auto = false;
        refreshPipMenu();
    }

    function togglePip() { if (pipActive()) closePip(); else openPip(false); }

    function refreshPipMenu() {
        $$('[data-pip]').forEach((btn) => {
            const on = pipActive();
            const text = btn.querySelector('[data-pip-label]');
            if (text) text.textContent = on ? 'Quitter l\'image dans l\'image' : 'Image dans l\'image';
        });
    }

    function setupPip() {
        const supported = docPip || videoPip;
        $$('[data-pip]').forEach((btn) => {
            (btn.closest('li') || btn).hidden = !supported;
            btn.addEventListener('click', togglePip);
        });
        if (!supported) return;
        document.addEventListener('enterpictureinpicture', refreshPipMenu);
        document.addEventListener('leavepictureinpicture', () => { pip.auto = false; refreshPipMenu(); });
        // Chrome : ouverture automatique quand on change d'onglet pendant un appel (caméra ou micro en cours).
        const session = navigator.mediaSession;
        const action = (name, run) => { try { session?.setActionHandler(name, run); } catch (e) { /* action inconnue */ } };
        action('enterpictureinpicture', () => openPip(true));
        // Boutons du lecteur « image dans l'image » de Chrome (vidéo seule).
        action('togglemicrophone', () => api.toggle('audio'));
        action('togglecamera', () => api.toggle('video'));
        action('hangup', () => $('.zm-hangup')?.click());
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                if (inCall() && api.state.peers.size > 0 && !pipActive()) openPip(true);
            } else if (pip.auto) {
                closePip();
            }
        });
        setInterval(() => {
            if (!inCall() && pipActive()) closePip();
            try {
                session?.setMicrophoneActive?.(!!api.state.media.audio);
                session?.setCameraActive?.(!!api.state.media.video);
            } catch (e) { /* non pris en charge */ }
            updateVideoPipAttribute();
        }, 1000);
    }

    /* Vidéo proposée au navigateur pour l'image dans l'image automatique (attribut standard). */
    let autoVideo = null;
    function updateVideoPipAttribute() {
        if (!videoPip || !inCall()) return;
        const video = pipTile()?.querySelector('video') || null;
        if (video === autoVideo) return;
        autoVideo?.removeAttribute('autopictureinpicture');
        video?.setAttribute('autopictureinpicture', '');
        autoVideo = video;
    }

    /* ---------- 3. Arrière-plan : flou ou image ---------- */

    const BG_KEY = 'zm-bg';
    const MINE_KEY = 'zm-bg-mine';
    const MINE_MAX = 900000; // caractères : au-delà, l'image importée n'est gardée que pour cette page
    const bg = { choice: read(BG_KEY) || 'blur', mine: read(MINE_KEY), images: new Map(), closeDialog: null };

    const imagesOk = () => !!FX?.imagesSupported?.();
    const isImage = () => FX?.background?.() === 'image';

    function imageSrc(choice) {
        if (choice === 'img:mine') return bg.mine;
        const btn = $(`[data-bg="${CSS.escape(choice)}"]`);
        return btn?.dataset.bgSrc || null;
    }

    function imageFor(choice) {
        const src = imageSrc(choice);
        if (!src) return null;
        const known = bg.images.get(choice);
        if (known && known.src === src) return known.img;
        const img = new Image();
        img.decoding = 'async';
        img.src = src;
        bg.images.set(choice, { src, img });
        return img;
    }

    function loaded(img) {
        if (img.complete && img.naturalWidth) return Promise.resolve(img);
        return new Promise((resolve, reject) => {
            img.addEventListener('load', () => resolve(img), { once: true });
            img.addEventListener('error', reject, { once: true });
        });
    }

    function bgNote(text) { $$('[data-bg-note]').forEach((el) => { el.textContent = text; }); }

    /** Choix fait dans la fenêtre : « none », « blur » ou « img:… ». */
    async function chooseBackground(choice) {
        if (!FX) return;
        const cam = api.cameraTrack();
        if (choice === 'none') {
            api.setEffect(false);
            bgNote('');
            refreshBgDialog();
            return;
        }
        if (choice === 'blur') {
            FX.setBackground({ type: 'blur' });
        } else {
            if (!imagesOk()) return;
            const img = imageFor(choice);
            try {
                await loaded(img);
            } catch (e) {
                bgNote('Cette image ne peut pas être affichée. Choisissez-en une autre.');
                return;
            }
            FX.setBackground({ type: 'image', image: img });
        }
        bg.choice = choice;
        store(BG_KEY, choice);
        const pipe = api.state.blurPipe;
        const support = FX.support(cam);
        if (!support.available) {
            bgNote(support.reason);
            refreshBgDialog();
            return;
        }
        // Flou de la caméra (sans calcul) ↔ découpage sur le canevas : on relance l'effet.
        if (api.state.effects.blur && pipe && (pipe.kind === 'native') !== !!support.native) api.restartEffect();
        else api.setEffect(true);
        bgNote(!cam || !api.state.media.video ? 'L\'arrière-plan s\'appliquera quand votre caméra sera allumée.'
            : choice === 'blur' ? 'Arrière-plan flouté, calculé sur votre appareil.'
                : 'Image appliquée. Elle reste sur votre appareil : rien n\'est envoyé.');
        refreshBgDialog();
    }

    function currentChoice() {
        if (!api.state.effects.blur) return 'none';
        return isImage() ? bg.choice : 'blur';
    }

    function refreshBgDialog() {
        const box = $('[data-bg-dialog]');
        if (!box || !api) return;
        const cam = api.cameraTrack();
        const current = currentChoice();
        const blurOk = isImage() ? imagesOk() : !!FX?.support(cam).available;
        $$('[data-bg]', box).forEach((btn) => {
            const choice = btn.dataset.bg;
            btn.setAttribute('aria-pressed', String(choice === current));
            btn.classList.toggle('is-active', choice === current);
            if (choice === 'blur') btn.disabled = !blurOk;
            else if (choice.startsWith('img:')) btn.disabled = !imagesOk();
        });
        const mine = $('[data-bg="img:mine"]', box);
        if (mine) {
            mine.hidden = !bg.mine;
            const thumb = $('img', mine);
            if (bg.mine && thumb.getAttribute('src') !== bg.mine) thumb.src = bg.mine;
        }
        const importBtn = $('[data-bg-import]', box);
        if (importBtn) importBtn.disabled = !imagesOk();
        const forget = $('[data-bg-forget]', box);
        if (forget) forget.hidden = !bg.mine;
        const missing = $('[data-bg-missing]', box);
        if (missing) {
            missing.hidden = imagesOk();
            missing.textContent = 'Les images d\'arrière-plan ne sont pas disponibles dans ce navigateur. Essayez Chrome, Edge ou Firefox récents sur ordinateur.';
        }
        const preview = $('[data-bg-preview]', box);
        if (preview && !box.hidden) {
            const stream = api.state.media.video ? api.localView() : null;
            if (preview.srcObject !== stream) preview.srcObject = stream;
            $('[data-bg-preview-off]', box).hidden = !!stream;
        }
    }

    function openBackgrounds() {
        const box = $('[data-bg-dialog]');
        if (!box) return;
        bgNote('');
        box.hidden = false; // pour l'aperçu
        refreshBgDialog();
        bg.closeDialog = api.openDialog(box, {
            focus: $('[data-bg][aria-pressed="true"]', box) || $('[data-bg]', box),
            onClose: () => {
                const preview = $('[data-bg-preview]', box);
                if (preview) preview.srcObject = null;
                bg.closeDialog = null;
            },
        });
    }

    /** Image importée : réduite sur l'appareil (1280 px au plus), jamais envoyée au serveur. */
    async function importImage(file) {
        if (!file) return;
        if (!/^image\//.test(file.type)) return bgNote('Choisissez une image (JPG, PNG, WebP…).');
        if (file.size > 30 * 1024 * 1024) return bgNote('Image trop lourde : 30 Mo au plus.');
        const url = URL.createObjectURL(file);
        let data;
        try {
            const img = await loaded(Object.assign(new Image(), { src: url }));
            const scale = Math.min(1, 1280 / Math.max(img.naturalWidth, img.naturalHeight));
            const c = document.createElement('canvas');
            c.width = Math.max(1, Math.round(img.naturalWidth * scale));
            c.height = Math.max(1, Math.round(img.naturalHeight * scale));
            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
            data = c.toDataURL('image/jpeg', 0.85);
        } catch (e) {
            return bgNote('Cette image ne peut pas être lue. Essayez une photo JPG ou PNG.');
        } finally {
            URL.revokeObjectURL(url);
        }
        bg.mine = data;
        bg.images.delete('img:mine');
        const kept = data.length <= MINE_MAX && store(MINE_KEY, data);
        if (!kept) store(MINE_KEY, null);
        await chooseBackground('img:mine');
        if (!kept) bgNote('Image appliquée pour cette réunion seulement : trop lourde pour être gardée sur cet appareil.');
    }

    function forgetImage() {
        store(MINE_KEY, null);
        bg.mine = null;
        bg.images.delete('img:mine');
        if (bg.choice === 'img:mine') {
            const wasOn = api.state.effects.blur && isImage();
            bg.choice = 'blur';
            store(BG_KEY, 'blur');
            FX?.setBackground({ type: 'blur' });
            if (wasOn) api.setEffect(false);
        }
        bgNote('Votre image est effacée de cet appareil.');
        refreshBgDialog();
        $('[data-bg-import]')?.focus();
    }

    function setupBackgrounds() {
        if (!FX) {
            $$('[data-bg-open]').forEach((b) => { (b.closest('li') || b).hidden = true; });
            return;
        }
        // Image choisie la dernière fois : prête avant le démarrage de la caméra (flou en attendant qu'elle charge).
        if (bg.choice.startsWith('img:') && imagesOk() && imageSrc(bg.choice)) {
            FX.setBackground({ type: 'image', image: imageFor(bg.choice) });
        } else {
            bg.choice = 'blur';
        }
        $$('[data-bg-open]').forEach((b) => b.addEventListener('click', openBackgrounds));
        $$('[data-bg]').forEach((b) => b.addEventListener('click', () => chooseBackground(b.dataset.bg)));
        $('[data-bg-import]')?.addEventListener('click', () => $('[data-bg-file]')?.click());
        $('[data-bg-file]')?.addEventListener('change', (e) => { importImage(e.target.files[0]); e.target.value = ''; });
        $('[data-bg-forget]')?.addEventListener('click', forgetImage);
        $('[data-bg-done]')?.addEventListener('click', () => bg.closeDialog?.());
        $('[data-bg-close]')?.addEventListener('click', () => bg.closeDialog?.());
        // « Flouter l'arrière-plan » (boutons existants) : allumer veut dire flou, pas image.
        const wantBlur = () => { if (!api.state.effects.blur && isImage()) { FX.setBackground({ type: 'blur' }); bg.choice = 'blur'; store(BG_KEY, 'blur'); } };
        $$('[data-blur]').forEach((b) => b.addEventListener('click', wantBlur));
        $$('[data-blur-switch]').forEach((input) => input.addEventListener('change', wantBlur));
    }

    /** Après chaque mise à jour des boutons du flou (zukomeet.js) : libellés quand une image est en place. */
    function effectsUi({ on }) {
        const image = on && isImage();
        $$('[data-blur]').forEach((btn) => {
            if (!image) return;
            const label = 'Retirer l\'image d\'arrière-plan';
            btn.title = label;
            const text = btn.querySelector('[data-blur-label]');
            if (text) text.textContent = label;
            const hidden = btn.querySelector('.visually-hidden');
            if (hidden) hidden.textContent = label;
        });
        $$('[data-blur-switch]').forEach((input) => {
            const label = input.id ? $(`label[for="${CSS.escape(input.id)}"]`) : null;
            if (label) label.textContent = image ? 'Image d\'arrière-plan' : 'Flouter l\'arrière-plan';
        });
        refreshBgDialog();
    }

    /* ---------- 4. Qualité du réseau ---------- */

    const net = { step: 0, bad: 0, good: 0, warned: false, offeredAt: 0, prev: new Map(), smooth: new Map(), timer: null };
    const LEVEL_TEXT = { 3: 'Connexion bonne', 2: 'Connexion moyenne', 1: 'Connexion faible' };

    /** Lit les statistiques d'une connexion : aller-retour, pertes dans les deux sens, débit disponible. */
    function readStats(id, report) {
        let pairId = null;
        report.forEach((s) => { if (s.type === 'transport' && s.selectedCandidatePairId) pairId = s.selectedCandidatePairId; });
        let rtt = null;
        let avail = null;
        let outLoss = null;
        let limited = false;
        let lost = 0;
        let received = 0;
        report.forEach((s) => {
            if (s.type === 'candidate-pair' && (pairId ? s.id === pairId : s.state === 'succeeded' && (s.nominated || s.selected))) {
                if (typeof s.currentRoundTripTime === 'number') rtt = s.currentRoundTripTime;
                if (typeof s.availableOutgoingBitrate === 'number') avail = s.availableOutgoingBitrate;
            }
            if (s.type === 'remote-inbound-rtp') {
                if (typeof s.fractionLost === 'number') outLoss = Math.max(outLoss ?? 0, s.fractionLost);
                if (rtt === null && typeof s.roundTripTime === 'number') rtt = s.roundTripTime;
            }
            if (s.type === 'inbound-rtp') {
                lost += Math.max(0, s.packetsLost || 0);
                received += s.packetsReceived || 0;
            }
            if (s.type === 'outbound-rtp' && s.kind === 'video' && s.qualityLimitationReason === 'bandwidth') limited = true;
        });
        const before = net.prev.get(id);
        net.prev.set(id, { lost, received });
        let inLoss = null;
        if (before) {
            const dLost = lost - before.lost;
            const dRecv = received - before.received;
            if (dLost + dRecv > 20 && dLost >= 0) inLoss = dLost / (dLost + dRecv);
        }
        // Moyenne glissante : un pic isolé ne fait pas clignoter l'indicateur.
        const sm = net.smooth.get(id) || {};
        const mix = (old, v) => (v === null ? old ?? null : old == null ? v : old * 0.6 + v * 0.4);
        sm.rtt = mix(sm.rtt, rtt);
        sm.inLoss = mix(sm.inLoss, inLoss);
        sm.outLoss = mix(sm.outLoss, outLoss);
        net.smooth.set(id, sm);

        const grade = (v, good, bad) => (v == null ? 3 : v < good ? 3 : v < bad ? 2 : 1);
        const level = Math.min(grade(sm.rtt, 0.3, 0.6), grade(Math.max(sm.inLoss ?? 0, sm.outLoss ?? 0), 0.03, 0.1));
        // Mon envoi vers cette personne souffre : pertes à l'arrivée chez elle, réseau saturé, délai très long.
        const outLevel = Math.min(grade(sm.rtt, 0.3, 0.6), grade(sm.outLoss, 0.03, 0.1), limited && avail !== null && avail < 200000 ? 1 : 3);
        return { level, outLevel };
    }

    function setTileQuality(tile, level, mine) {
        const el = tile?.querySelector('.zm-tile-quality');
        if (!el) return;
        const connecting = !tile.querySelector('.zm-tile-net')?.hidden;
        el.hidden = !level || connecting;
        if (!level) return;
        el.dataset.level = String(level);
        const text = mine ? `Votre connexion : ${LEVEL_TEXT[level].replace('Connexion ', '')}` : LEVEL_TEXT[level];
        el.title = text;
        el.setAttribute('aria-label', text);
    }

    async function sampleNetwork() {
        if (!inCall()) {
            net.step = 0; net.bad = 0; net.good = 0;
            return;
        }
        const results = [];
        for (const [id, peer] of api.state.peers) {
            const pc = peer.pc;
            if (!pc || pc.connectionState !== 'connected' || typeof pc.getStats !== 'function') {
                setTileQuality(peer.tile, null);
                net.prev.delete(id);
                continue;
            }
            let report;
            try { report = await pc.getStats(); } catch (e) { continue; }
            const r = readStats(id, report);
            results.push(r);
            setTileQuality(peer.tile, r.level);
        }
        for (const id of net.prev.keys()) if (!api.state.peers.has(id)) { net.prev.delete(id); net.smooth.delete(id); }
        const local = $('.zm-tile.is-local', api.grid);
        if (!results.length) { setTileQuality(local, null); return; }

        // Ma connexion : mauvaise vers au moins la moitié des participants.
        const outs = results.map((r) => r.outLevel).sort((a, b) => a - b);
        const badCount = outs.filter((l) => l === 1).length;
        const mineBad = badCount >= Math.ceil(outs.length / 2);
        const mineLevel = mineBad ? 1 : outs[Math.floor((outs.length - 1) / 2)];
        setTileQuality(local, mineLevel, true);
        adapt(mineBad);
    }

    /** Connexion faible durable : image envoyée allégée par paliers, puis proposition d'audio seul. */
    function adapt(mineBad) {
        const state = api.state;
        if (mineBad) { net.bad++; net.good = 0; } else { net.good++; net.bad = Math.max(0, net.bad - 2); }
        if (net.step === 0 && net.bad >= 4) {
            setStep(1);
            if (!net.warned && state.media.video) {
                net.warned = true;
                api.toast('Connexion faible : votre image est allégée pour garder un appel fluide.');
            }
        } else if (net.step === 1 && net.bad >= 6) {
            setStep(2);
        } else if (net.step === 2 && net.bad >= 8) {
            net.bad = 0;
            if (state.media.video && !state.media.screen && Date.now() - net.offeredAt > 180000) {
                net.offeredAt = Date.now();
                api.toast('Votre connexion reste très faible. Couper votre caméra garde le son clair.', {
                    label: 'Passer en audio seul',
                    run: () => { if (api.state.media.video) api.toggle('video').then(() => api.toast('Audio seul : votre caméra est coupée. Rallumez-la quand la connexion ira mieux.')); },
                });
            }
        } else if (net.step > 0 && net.good >= 15) {
            setStep(net.step - 1);
        }
    }

    function setStep(step) {
        net.step = step;
        net.bad = 0;
        net.good = 0;
        api.applyQuality();
    }

    function sendLimit() {
        const screen = !!api?.state.media.screen;
        if (net.step === 1) return { bitrate: 0.5, scale: screen ? 1 : 1.5 };
        if (net.step === 2) return { bitrate: 0.25, scale: screen ? 1 : 2 };
        return { bitrate: 1, scale: 1 };
    }

    /* ---------- 5. Minuteur ---------- */

    const timer = { el: null, warned: false, endsAt: null };

    function two(n) { return String(n).padStart(2, '0'); }
    function elapsedText(ms) {
        const s = Math.max(0, Math.floor(ms / 1000));
        const h = Math.floor(s / 3600);
        return h ? `${h}:${two(Math.floor((s % 3600) / 60))}:${two(s % 60)}` : `${two(Math.floor(s / 60))}:${two(s % 60)}`;
    }
    function minutesText(ms) {
        const m = Math.ceil(ms / 60000);
        if (m < 60) return `${m} min`;
        return `${Math.floor(m / 60)} h ${two(m % 60)}`;
    }

    function setupTimer() {
        const ends = api.cfg.endsAt ? new Date(api.cfg.endsAt) : null;
        timer.endsAt = ends && !Number.isNaN(ends.getTime()) ? ends.getTime() : null;
        const clock = $('[data-clock]');
        if (clock) {
            const el = document.createElement('span');
            el.className = 'zm-timer';
            el.dataset.timer = '';
            el.hidden = true;
            const elapsed = document.createElement('span');
            elapsed.dataset.elapsed = '';
            elapsed.title = 'Temps passé dans la réunion';
            const remaining = document.createElement('span');
            remaining.dataset.remaining = '';
            remaining.hidden = true;
            el.append(elapsed, remaining);
            clock.after(el);
            timer.el = el;
        }
        setInterval(tickTimer, 1000);
    }

    function tickTimer() {
        const state = api.state;
        const el = timer.el;
        if (!inCall() || !state.joinedAt) { if (el) el.hidden = true; return; }
        const now = Date.now();
        if (el) {
            el.hidden = false;
            $('[data-elapsed]', el).textContent = `· ${elapsedText(now - state.joinedAt)}`;
        }
        if (timer.endsAt === null) return;
        const left = timer.endsAt - now;
        if (el) {
            const rem = $('[data-remaining]', el);
            rem.hidden = false;
            rem.classList.toggle('is-soon', left <= 5 * 60000);
            rem.textContent = left > 0 ? ` · reste ${minutesText(left)}` : ' · heure de fin dépassée';
            rem.title = left > 0 ? 'Temps restant avant l\'heure de fin prévue' : 'L\'heure de fin prévue est passée';
        }
        if (!timer.warned && left > 0 && left <= 5 * 60000) {
            timer.warned = true;
            const m = Math.ceil(left / 60000);
            api.toast(m >= 5 ? 'Il reste 5 minutes.' : m <= 1 ? 'Il reste moins d\'une minute.' : `Il reste ${m} minutes.`);
            api.announce(m >= 5 ? 'Il reste 5 minutes.' : `Il reste ${m} minutes.`);
        }
    }

    /* ---------- 6. Raccourcis clavier ---------- */

    const isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent || '');
    let closeShortcuts = null;

    function openShortcuts() {
        const box = $('[data-shortcuts]');
        if (!box || closeShortcuts) return;
        closeShortcuts = api.openDialog(box, { focus: $('[data-shortcuts-close]', box), onClose: () => { closeShortcuts = null; } });
    }

    function typing(el) {
        return !!el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
    }

    function onShortcut(e) {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || e.repeat) return;
        if (!inCall() || typing(e.target)) return;
        if ($$('.zm-push').some((d) => !d.hidden)) return; // une fenêtre est ouverte
        const key = e.key === '?' ? '?' : (e.key || '').toLowerCase();
        const run = {
            '?': openShortcuts,
            l: () => api.toggle('hand'),
            m: () => api.openPanel('chat'),
            p: () => api.openPanel('people'),
            f: () => $('[data-fullscreen]')?.click(),
            i: (docPip || videoPip) ? togglePip : null,
        }[key];
        if (!run) return;
        e.preventDefault();
        run();
    }

    function setupShortcuts() {
        $$('[data-mod]').forEach((el) => { el.textContent = isMac ? '⌘' : 'Ctrl'; });
        if (!docPip && !videoPip) $$('[data-shortcut-pip]').forEach((el) => { el.hidden = true; });
        $$('[data-shortcuts-open]').forEach((b) => b.addEventListener('click', openShortcuts));
        $('[data-shortcuts-close]')?.addEventListener('click', () => closeShortcuts?.());
        document.addEventListener('keydown', onShortcut);
    }

    /* ---------- 7. Haut-parleur ---------- */

    function setupSpeakers() {
        if (!M) {
            $$('[data-speaker-test], [data-speaker-wrap]').forEach((el) => { el.hidden = true; });
            return;
        }
        M.bindSpeakers({
            onChange: () => $$('.zm-tile:not(.is-local) video', api.grid).forEach((v) => M.applyOutput(v)),
            onPlayed: (ok) => api.toast(ok ? 'Son de test joué. Rien entendu ? Montez le volume ou choisissez une autre sortie.' : 'Le son de test n\'a pas pu être joué dans ce navigateur.'),
        });
    }

    /* ---------- 8. Caméra ou micro refusés ---------- */

    function mediaError(box, e) {
        if (!M || !box || !M.isPermissionError(e)) return;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm btn-dark d-block mt-2';
        btn.dataset.permissionOpen = '';
        btn.innerHTML = '<i class="fa-solid fa-circle-question me-2" aria-hidden="true"></i>';
        btn.append(document.createTextNode(!window.isSecureContext ? 'Pourquoi ?' : e?.name === 'NotReadableError' ? 'Que faire ?' : 'Comment autoriser ?'));
        btn.addEventListener('click', () => M.permissionHelp({ error: e, retry: () => api.startPreview() }));
        box.append(btn);
    }

    function helpAction(e) {
        if (!M || !M.isPermissionError(e)) return undefined;
        return {
            label: 'Comment autoriser ?',
            run: () => M.permissionHelp({ error: e, retry: () => { if (!api.state.media.video) api.toggle('video'); } }),
        };
    }

    /* ---------- Accroches appelées par zukomeet.js ---------- */

    window.ZukoAppel = {
        init(a) {
            api = a;
            setupTiles();
            setupPip();
            setupBackgrounds();
            setupTimer();
            setupShortcuts();
            setupSpeakers();
            net.timer = setInterval(sampleNetwork, 2000);
        },
        mediaError,
        helpAction,
        preview: () => M?.fillOutputs(),
        sendLimit,
        effectsUi,
        troubleText: (why) => (isImage() ? (why === 'slow'
            ? 'Votre appareil a du mal à afficher l\'image d\'arrière-plan : elle est retirée pour garder une image fluide.'
            : 'L\'image d\'arrière-plan s\'est arrêtée.') : undefined),
    };
})();
