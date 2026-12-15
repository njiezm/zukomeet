/*
 * ZUKO Meet : réunion en direct entre navigateurs (WebRTC, maillage).
 * Chaque participant a une connexion avec chacun des autres ; le serveur ne fait que
 * transmettre les messages de mise en relation (requêtes courtes, sans WebSocket).
 *
 * Mise en relation de deux navigateurs A et B : celui dont l'identifiant est le plus petit
 * fait l'offre (« offreur »), l'autre répond. Chaque objet Peer a un identifiant de session
 * (sid) : un nouveau sid signale une connexion repartie de zéro, les messages destinés à
 * une ancienne session sont ignorés. Changer de caméra, couper la caméra ou partager
 * l'écran remplace la piste envoyée sans renégocier.
 */
(() => {
    'use strict';

    const cfg = JSON.parse(document.getElementById('zm-config').textContent);
    const app = document.getElementById('zm-app');
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const rid = () => (crypto.randomUUID ? crypto.randomUUID() : String(Math.random()).slice(2) + Date.now());

    const state = {
        view: 'prejoin',
        me: null,
        token: null,
        role: 'guest',
        after: 0,
        local: null,          // flux caméra + micro
        screen: null,         // flux du partage d'écran
        media: { audio: true, video: true, screen: false, hand: false },
        audioOnly: false,
        devices: { audioinput: localStorage.getItem('zm-mic') || '', videoinput: localStorage.getItem('zm-cam') || '' },
        peers: new Map(),     // id -> Peer
        people: new Map(),    // id -> données publiques
        waiting: new Map(),
        outbox: [],
        syncing: false,
        timer: null,
        busyUntil: 0,
        failures: 0,
        panel: null,
        unread: 0,
        pinned: null,
        autoPinned: false,
        layout: 'grid',
        wakeLock: null,
        // Réglages gardés dans ce navigateur : réduction du bruit (par défaut) et flou d'arrière-plan.
        effects: { noise: localStorage.getItem('zm-noise') !== '0', blur: localStorage.getItem('zm-blur') === '1' },
        blurPipe: null,       // flou en cours : { kind, track, source, stop() }
        poll: null,           // sondage en cours ou dernier sondage : { id, question, options, closed, my_vote… }
        files: new Map(),     // fichiers partagés : id -> { id, name, size, by, at, mine }
        filesLoaded: false,
        lastReaction: 0,
    };

    /* ---------- Vues et petits outils ---------- */

    function show(view) {
        state.view = view;
        app.dataset.state = view;
        $$('[data-view]', app).forEach((el) => { el.hidden = el.dataset.view !== view; });
    }

    let toastTimer = null;
    function toast(text, action) {
        const el = $('[data-toast]');
        el.replaceChildren(document.createTextNode(text));
        if (action) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-sm btn-zm ms-3';
            btn.textContent = action.label;
            btn.addEventListener('click', () => { el.hidden = true; action.run(); });
            el.append(btn);
        }
        el.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { el.hidden = true; }, action ? 9000 : 3500);
    }

    /* ---------- Fenêtres (jamais d'alert, confirm ou prompt du navigateur) ---------- */

    /** Ouvre une fenêtre .zm-push : Échap et le clic à côté la ferment, le focus revient ensuite au bouton d'origine. */
    function openDialog(el, { focus, onClose } = {}) {
        const back = document.activeElement;
        el.hidden = false;
        const close = () => {
            if (el.hidden) return;
            el.hidden = true;
            el.removeEventListener('keydown', onKey);
            el.removeEventListener('click', onBackdrop);
            onClose?.();
            back?.focus?.();
        };
        const onKey = (e) => {
            if (e.key === 'Escape') { e.preventDefault(); close(); return; }
            if (e.key !== 'Tab') return;
            // Le focus reste dans la fenêtre.
            const items = [...el.querySelectorAll('button, a[href], textarea, input, select')].filter((x) => !x.hidden && !x.disabled && x.offsetParent !== null);
            if (!items.length) return;
            const first = items[0], last = items[items.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        };
        const onBackdrop = (e) => { if (e.target === el) close(); };
        el.addEventListener('keydown', onKey);
        el.addEventListener('click', onBackdrop);
        (focus || el.querySelector('button'))?.focus();
        return close;
    }

    /** Confirmation dans une fenêtre ZUKO : renvoie true si l'utilisateur confirme. */
    function ask({ title, text = '', yes = 'Confirmer', danger = true }) {
        const el = $('[data-ask]');
        $('[data-ask-title]', el).textContent = title;
        $('[data-ask-text]', el).textContent = text;
        $('[data-ask-text]', el).hidden = !text;
        const yesBtn = $('[data-ask-yes]', el);
        yesBtn.textContent = yes;
        yesBtn.className = `btn btn-lg ${danger ? 'btn-danger' : 'btn-zm'}`;
        return new Promise((resolve) => {
            let answer = false;
            const close = openDialog(el, { focus: $('[data-ask-no]', el), onClose: () => resolve(answer) });
            yesBtn.onclick = () => { answer = true; close(); };
            $('[data-ask-no]', el).onclick = () => close();
        });
    }

    /** Copie un texte ; sans presse-papiers (ancien navigateur, page non sécurisée) : méthode de secours. */
    async function copyText(text) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch (e) {
            const area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.cssText = 'position:fixed;top:0;left:0;opacity:0;';
            document.body.append(area);
            area.select();
            let ok = false;
            try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
            area.remove();
            return ok;
        }
    }

    function initials(name) {
        return (name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase();
    }

    /* Organisateur ou co-organisateur (équipe ZUKO) : mêmes droits dans la salle. */
    function isOrganizer(role = state.role) { return role === 'host' || role === 'cohost'; }
    function roleLabel(role) { return role === 'host' ? 'Organisateur' : role === 'cohost' ? 'Co-organisateur' : ''; }

    function avatarColor(id) {
        let h = 0;
        for (const c of String(id)) h = (h * 31 + c.charCodeAt(0)) % 360;
        return `hsl(${h} 45% 38%)`;
    }

    async function api(url, body, extra = {}) {
        const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf };
        if (state.me) {
            headers['X-Participant'] = state.me;
            headers['X-Participant-Token'] = state.token;
        }
        return fetch(url, { method: 'POST', headers, body: JSON.stringify(body || {}), credentials: 'same-origin', ...extra });
    }

    /* ---------- Caméra et micro ---------- */

    function audioTrack() { return state.local?.getAudioTracks()[0] || null; }
    function cameraTrack() { return state.local?.getVideoTracks()[0] || null; }
    /* Image de la caméra telle qu'envoyée : floutée si le flou est actif. */
    function cameraOut() {
        const cam = cameraTrack();
        return cam && state.blurPipe?.source === cam ? state.blurPipe.track : cam;
    }
    function outgoingVideo() { return state.screen?.getVideoTracks()[0] || (state.media.video ? cameraOut() : null); }

    let viewStream = null;
    /** Flux montré dans l'aperçu et la tuile « vous » (image floutée comprise). */
    function localView() {
        const track = cameraOut();
        if (!track) return null;
        if (viewStream?.getVideoTracks()[0] !== track) viewStream = new MediaStream([track]);
        return viewStream;
    }

    /* L'annulation d'écho reste toujours active (sans elle, les autres s'entendent en écho) ;
       « Réduire le bruit » règle la suppression du bruit et le réglage automatique du volume. */
    function audioConstraints() {
        const noise = state.effects.noise;
        return { deviceId: state.devices.audioinput ? { exact: state.devices.audioinput } : undefined, echoCancellation: true, noiseSuppression: noise, autoGainControl: noise };
    }
    function videoConstraints() {
        return {
            deviceId: state.devices.videoinput ? { exact: state.devices.videoinput } : undefined,
            width: { ideal: 1280 }, height: { ideal: 720 }, frameRate: { ideal: 24, max: 30 },
        };
    }

    async function getMedia(wantAudio, wantVideo) {
        const tries = [[wantAudio, wantVideo], [wantAudio, false], [false, wantVideo]];
        let lastError = null;
        for (const [a, v] of tries) {
            if (!a && !v) continue;
            try {
                return await navigator.mediaDevices.getUserMedia({ audio: a ? audioConstraints() : false, video: v ? videoConstraints() : false });
            } catch (e) {
                lastError = e;
                // Appareil choisi introuvable : on réessaie avec celui par défaut.
                if (e.name === 'OverconstrainedError' || e.name === 'NotFoundError') {
                    state.devices = { audioinput: '', videoinput: '' };
                }
            }
        }
        throw lastError || new Error('none');
    }

    function mediaErrorText(e) {
        if (!window.isSecureContext) return 'La caméra et le micro demandent une connexion sécurisée (https).';
        if (e && (e.name === 'NotAllowedError' || e.name === 'SecurityError')) return 'Accès à la caméra ou au micro refusé. Autorisez-le dans la barre d\'adresse (icône cadenas), puis rechargez la page.';
        if (e && e.name === 'NotFoundError') return 'Aucune caméra ni aucun micro trouvés. Vous pouvez participer pour voir et écouter.';
        if (e && e.name === 'NotReadableError') return 'La caméra ou le micro sont déjà utilisés par une autre application.';
        return 'Caméra et micro indisponibles. Vous pouvez participer pour voir et écouter.';
    }

    async function startPreview() {
        const err = $('[data-media-error]');
        err.hidden = true;
        stopTracks(state.local);
        state.local = null;
        if (!navigator.mediaDevices?.getUserMedia) {
            err.textContent = mediaErrorText(null);
            err.hidden = false;
            refreshLocalUi();
            return;
        }
        try {
            state.local = await getMedia(true, !state.audioOnly && state.media.video);
            if (!audioTrack()) state.media.audio = false;
            if (!cameraTrack() && !state.audioOnly && state.media.video) {
                err.textContent = 'Caméra indisponible : vous participerez avec le micro seulement.';
                err.hidden = false;
            }
        } catch (e) {
            err.textContent = mediaErrorText(e);
            err.hidden = false;
            hook('mediaError', err, e);
        }
        const a = audioTrack();
        if (a) a.enabled = state.media.audio;
        await fillDevices();
        watchLevel();
        refreshLocalUi();
        applyBlur();
        hook('preview');
    }

    function stopTracks(stream) { stream?.getTracks().forEach((t) => t.stop()); }

    async function fillDevices() {
        if (!navigator.mediaDevices?.enumerateDevices) return;
        const list = await navigator.mediaDevices.enumerateDevices();
        for (const kind of ['audioinput', 'videoinput']) {
            const select = $(`[data-device="${kind}"]`);
            const current = (kind === 'audioinput' ? audioTrack() : cameraTrack())?.getSettings().deviceId || state.devices[kind];
            const devices = list.filter((d) => d.kind === kind && d.deviceId);
            select.replaceChildren(...devices.map((d, i) => {
                const o = new Option(d.label || (kind === 'audioinput' ? `Micro ${i + 1}` : `Caméra ${i + 1}`), d.deviceId);
                o.selected = d.deviceId === current;
                return o;
            }));
            select.closest('.zm-devices').hidden = list.every((d) => !d.label);
            select.disabled = devices.length < 2;
        }
    }

    /* Niveau du micro (aperçu) et détection de la personne qui parle (réunion). */
    let audioCtx = null;
    const meters = new Map(); // clé -> { analyser, data, el }
    function ctx() {
        if (!audioCtx && window.AudioContext) audioCtx = new AudioContext();
        if (audioCtx?.state === 'suspended') audioCtx.resume().catch(() => {});
        return audioCtx;
    }
    function meter(key, stream, el) {
        meters.get(key)?.source.disconnect();
        meters.delete(key);
        const c = ctx();
        if (!c || !stream || !stream.getAudioTracks().length) return;
        try {
            const source = c.createMediaStreamSource(stream);
            const analyser = c.createAnalyser();
            analyser.fftSize = 512;
            source.connect(analyser);
            meters.set(key, { source, analyser, data: new Uint8Array(analyser.fftSize), el, level: 0 });
        } catch (e) { /* flux sans son */ }
    }
    function watchLevel() { meter('preview', state.local, $('[data-level] span')); }
    setInterval(() => {
        for (const [key, m] of meters) {
            m.analyser.getByteTimeDomainData(m.data);
            let sum = 0;
            for (const v of m.data) sum += (v - 128) * (v - 128);
            const level = Math.min(1, Math.sqrt(sum / m.data.length) / 40);
            m.level = level * 0.6 + m.level * 0.4;
            if (key === 'preview') {
                m.el.style.transform = `scaleX(${state.media.audio ? m.level : 0})`;
            } else if (m.el) {
                const muted = key === 'local' ? !state.media.audio : !(state.people.get(key)?.media?.audio ?? true);
                m.el.classList.toggle('is-speaking', !muted && m.level > 0.12);
            }
        }
    }, 150);

    /* ---------- Boutons micro, caméra, écran, main ---------- */

    function refreshLocalUi() {
        const preview = $('[data-preview]');
        const cam = cameraTrack();
        const source = cam ? localView() : null;
        if (preview.srcObject !== source) preview.srcObject = source;
        $('[data-preview-off]').hidden = !!cam && state.media.video;
        $$('[data-toggle]').forEach((btn) => {
            const what = btn.dataset.toggle;
            const on = !!state.media[what];
            btn.setAttribute('aria-pressed', String(on));
            btn.classList.toggle('is-off', (what === 'audio' || what === 'video') && !on);
            btn.classList.toggle('is-active', (what === 'screen' || what === 'hand') && on);
            const icon = btn.querySelector('i');
            if (what === 'audio') {
                icon.className = on ? 'fa-solid fa-microphone' : 'fa-solid fa-microphone-slash';
                btn.title = on ? 'Couper le micro (Ctrl+D)' : 'Activer le micro (Ctrl+D)';
                btn.disabled = !audioTrack();
            }
            if (what === 'video') {
                icon.className = on ? 'fa-solid fa-video' : 'fa-solid fa-video-slash';
                btn.title = on ? 'Couper la caméra (Ctrl+E)' : 'Activer la caméra (Ctrl+E)';
            }
            if (what === 'screen') {
                btn.title = on ? 'Arrêter de présenter' : 'Présenter mon écran';
                btn.hidden = !navigator.mediaDevices?.getDisplayMedia;
            }
            if (what === 'hand') {
                btn.title = on ? 'Baisser la main' : 'Lever la main';
                const label = btn.querySelector('[data-hand-label]');
                if (label) label.textContent = on ? 'Baisser la main' : 'Lever la main';
            }
        });
        // Main levée : le bouton des réactions le montre, pour penser à la baisser.
        $$('[data-react-button]').forEach((btn) => {
            btn.classList.toggle('is-active', state.media.hand);
            btn.querySelector('i').className = state.media.hand ? 'fa-solid fa-hand' : 'fa-solid fa-face-smile';
            const text = state.media.hand ? 'Réagir ou baisser la main (main levée)' : 'Réagir ou lever la main';
            btn.title = text;
            btn.querySelector('.visually-hidden').textContent = text;
        });
        refreshEffectsUi();
        updateLocalTile();
    }

    async function toggle(what) {
        if (what === 'audio') {
            const a = audioTrack();
            if (!a) return;
            state.media.audio = !state.media.audio;
            a.enabled = state.media.audio;
        } else if (what === 'video') {
            await setCamera(!state.media.video);
        } else if (what === 'screen') {
            state.media.screen ? stopScreen() : await startScreen();
        } else if (what === 'hand') {
            state.media.hand = !state.media.hand;
        }
        refreshLocalUi();
        updateRecognition();
        refreshCaptionsUi();
        kick();
    }

    /* Couper la caméra l'éteint vraiment (voyant compris) ; la rallumer la redemande. */
    async function setCamera(on) {
        if (!on) {
            state.media.video = false;
            const cam = cameraTrack();
            if (cam) { cam.stop(); state.local.removeTrack(cam); }
            stopBlur();
            sendVideoToAll();
            return;
        }
        try {
            const s = await navigator.mediaDevices.getUserMedia({ video: videoConstraints() });
            const cam = s.getVideoTracks()[0];
            if (!state.local) state.local = new MediaStream();
            state.local.addTrack(cam);
            state.media.video = true;
            state.audioOnly = false;
            sendVideoToAll();
            applyBlur();
        } catch (e) {
            toast(mediaErrorText(e), hook('helpAction', e));
        }
    }

    async function startScreen() {
        try {
            state.screen = await navigator.mediaDevices.getDisplayMedia({ video: { frameRate: { ideal: 15, max: 30 } }, audio: false });
        } catch (e) {
            return; // choix annulé
        }
        const track = state.screen.getVideoTracks()[0];
        if ('contentHint' in track) track.contentHint = 'detail';
        track.addEventListener('ended', () => { stopScreen(); refreshLocalUi(); kick(); });
        state.media.screen = true;
        sendVideoToAll();
        toast('Vous présentez votre écran à tous les participants.');
    }

    function stopScreen() {
        stopTracks(state.screen);
        state.screen = null;
        state.media.screen = false;
        sendVideoToAll();
    }

    function sendVideoToAll() {
        for (const peer of state.peers.values()) peer.setVideo(outgoingVideo());
        applyQuality();
        updateLocalTile();
    }

    /* Qualité adaptée au nombre de personnes : chacun envoie son image à chacun des autres. */
    function applyQuality() {
        const n = Math.max(1, state.peers.size);
        const screen = state.media.screen;
        const bitrate = screen ? (n <= 2 ? 2500000 : 1200000) : [0, 1500000, 900000, 650000, 450000][Math.min(n, 4)];
        const scale = screen ? 1 : (n <= 2 ? 1 : n === 3 ? 1.5 : 2);
        const limit = hook('sendLimit') || { bitrate: 1, scale: 1 }; // connexion faible (zukomeet-appel.js)
        for (const peer of state.peers.values()) peer.setQuality(Math.round(bitrate * limit.bitrate), scale * limit.scale);
    }

    /* ---------- Flou d'arrière-plan et réduction du bruit ---------- */

    const effects = window.ZukoEffects || { support: () => ({ available: false, reason: 'Le flou d\'arrière-plan n\'a pas pu être chargé.' }), blur: () => Promise.reject(new Error('absent')) };
    let blurRun = 0;
    let blurLoading = false;

    function stopBlur() {
        blurRun++;
        state.blurPipe?.stop();
        state.blurPipe = null;
    }

    /** Met le flou en accord avec le réglage et la caméra actuelle (démarrage, changement de caméra, arrêt). */
    async function applyBlur() {
        const cam = cameraTrack();
        const want = state.effects.blur && !!cam && state.media.video && effects.support(cam).available;
        if (state.blurPipe && (!want || state.blurPipe.source !== cam)) {
            stopBlur();
            sendVideoToAll();
        }
        if (!want || state.blurPipe) { refreshLocalUi(); return; }
        const run = ++blurRun;
        blurLoading = true;
        refreshEffectsUi();
        try {
            const pipe = await effects.blur(cam, { onTrouble: blurTrouble });
            if (run !== blurRun || cameraTrack() !== cam) { pipe.stop(); return; }
            state.blurPipe = pipe;
        } catch (e) {
            if (run !== blurRun) return;
            console.warn('ZUKO Meet : flou impossible', e);
            setBlurPref(false);
            toast('Le flou d\'arrière-plan n\'a pas pu démarrer sur cet appareil.');
        } finally {
            if (run === blurRun) blurLoading = false;
        }
        sendVideoToAll();
        refreshLocalUi();
    }

    function blurTrouble(why) {
        setBlurPref(false);
        stopBlur();
        sendVideoToAll();
        refreshLocalUi();
        toast(hook('troubleText', why) || (why === 'slow' ? 'Votre appareil a du mal à flouter l\'arrière-plan : le flou est coupé pour garder une image fluide.' : 'Le flou d\'arrière-plan s\'est arrêté.'));
    }

    function setBlurPref(on) {
        state.effects.blur = on;
        localStorage.setItem('zm-blur', on ? '1' : '0');
    }

    function toggleBlur() {
        const cam = cameraTrack();
        if (!effects.support(cam).available) return;
        setBlurPref(!state.effects.blur);
        if (state.effects.blur && (!cam || !state.media.video)) toast('Le flou s\'appliquera quand votre caméra sera allumée.');
        else if (state.effects.blur && !effects.support(cam).native) toast('Flou en préparation… L\'image reste sur votre appareil.');
        applyBlur();
    }

    function refreshEffectsUi() {
        const support = effects.support(cameraTrack());
        const on = state.effects.blur && support.available;
        $$('[data-blur]').forEach((btn) => {
            btn.disabled = !support.available || blurLoading;
            btn.setAttribute('aria-pressed', String(on));
            btn.classList.toggle('is-active', on);
            const label = !support.available ? support.reason : on ? 'Ne plus flouter l\'arrière-plan' : 'Flouter l\'arrière-plan';
            btn.title = label;
            const text = btn.querySelector('[data-blur-label]');
            if (text) text.textContent = on ? 'Ne plus flouter l\'arrière-plan' : 'Flouter l\'arrière-plan';
            const hidden = btn.querySelector('.visually-hidden');
            if (hidden) hidden.textContent = label;
        });
        $$('[data-blur-switch]').forEach((input) => {
            input.checked = on;
            input.disabled = !support.available || blurLoading;
        });
        $$('[data-blur-note]').forEach((el) => {
            el.textContent = !support.available ? support.reason
                : blurLoading ? 'Préparation du flou…'
                    : support.native ? 'Flou fait par votre caméra.' : 'Calculé sur votre appareil : l\'image ne le quitte pas.';
        });
        $$('[data-noise]').forEach((input) => { input.checked = state.effects.noise; });
        $$('[data-blur-missing]').forEach((el) => {
            el.hidden = support.available;
            el.textContent = support.reason;
        });
        hook('effectsUi', { support, on, loading: blurLoading });
    }

    /** Réduction du bruit : réglée sur le micro en cours, ou micro rouvert si le navigateur ne sait pas la changer. */
    async function setNoise(on) {
        state.effects.noise = on;
        localStorage.setItem('zm-noise', on ? '1' : '0');
        refreshEffectsUi();
        const a = audioTrack();
        if (!a) return;
        const wanted = audioConstraints();
        delete wanted.deviceId;
        try {
            await a.applyConstraints(wanted);
            const s = a.getSettings();
            if (s.noiseSuppression === undefined || s.noiseSuppression === on) {
                toast(on ? 'Réduction du bruit activée.' : 'Réduction du bruit désactivée.');
                return;
            }
        } catch (e) { /* on rouvre le micro */ }
        try {
            const fresh = (await navigator.mediaDevices.getUserMedia({ audio: audioConstraints() })).getAudioTracks()[0];
            fresh.enabled = state.media.audio;
            state.local.removeTrack(a);
            a.stop();
            state.local.addTrack(fresh);
            for (const peer of state.peers.values()) peer.audioSender?.replaceTrack(fresh).catch(() => {});
            if (state.view === 'call') meter('local', state.local, localTile); else watchLevel();
            toast(on ? 'Réduction du bruit activée.' : 'Réduction du bruit désactivée.');
        } catch (e) {
            toast('Réglage du micro impossible pour le moment.');
        }
    }

    /* ---------- Connexion avec un autre participant ---------- */

    class Peer {
        constructor(id) {
            this.id = id;
            this.offerer = state.me < id;
            this.sid = rid();
            this.remoteSid = null;
            this.tile = createTile(id);
            this.queue = Promise.resolve();
            this.restarts = 0;
            this.open();
            if (!this.offerer) this.send('description', { hello: true });
        }

        open() {
            this.remote = new MediaStream();
            this.pending = [];
            this.audioSender = null;
            this.videoSender = null;
            this.pc = new RTCPeerConnection({ iceServers: cfg.iceServers, bundlePolicy: 'max-bundle' });
            const pc = this.pc;
            pc.addEventListener('icecandidate', (e) => { if (e.candidate && pc === this.pc) this.send('candidate', { cand: e.candidate.toJSON() }); });
            pc.addEventListener('track', (e) => {
                if (pc !== this.pc) return;
                this.remote.getTracks().filter((t) => t.kind === e.track.kind).forEach((t) => this.remote.removeTrack(t));
                this.remote.addTrack(e.track);
                const video = this.tile.querySelector('video');
                video.srcObject = this.remote;
                video.play().catch(() => {});
                if (e.track.kind === 'audio') meter(this.id, this.remote, this.tile);
                e.track.addEventListener('unmute', () => updateTile(this.id));
                e.track.addEventListener('mute', () => updateTile(this.id));
                updateTile(this.id);
            });
            pc.addEventListener('connectionstatechange', () => this.onState(pc));
            if (this.offerer) {
                pc.addEventListener('negotiationneeded', () => this.offer(pc));
                this.audioSender = pc.addTransceiver(audioTrack() || 'audio', { direction: 'sendrecv' }).sender;
                this.videoSender = pc.addTransceiver(outgoingVideo() || 'video', { direction: 'sendrecv' }).sender;
            }
            this.tile.querySelector('.zm-tile-net').hidden = false;
        }

        /** Repartir de zéro avec ce participant (son navigateur a été rechargé, réseau perdu). */
        reset(newSid) {
            try { this.pc.close(); } catch (e) { /* déjà fermée */ }
            if (newSid) this.sid = rid();
            this.restarts = 0;
            this.open();
        }

        send(type, data) {
            state.outbox.push({ to: this.id, type, payload: JSON.stringify({ sid: this.sid, for: this.remoteSid, ...data }) });
            kick(true);
        }

        async offer(pc) {
            if (pc !== this.pc || pc.signalingState !== 'stable') return;
            try {
                await pc.setLocalDescription();
                this.send('description', { desc: pc.localDescription.toJSON() });
            } catch (e) { console.warn('ZUKO Meet : offre impossible', e); }
        }

        handle(msg) {
            this.queue = this.queue.then(() => this.process(msg)).catch((e) => console.warn('ZUKO Meet : message ignoré', e));
        }

        async process(msg) {
            if (msg.for && msg.for !== this.sid) return; // pour une ancienne session de ce navigateur
            if (msg.hello) {
                if (!this.offerer || msg.sid === this.remoteSid) return;
                const known = this.remoteSid !== null;
                this.remoteSid = msg.sid;
                if (known) this.reset(true);
                return;
            }
            if (msg.restart) {
                if (this.offerer && msg.sid === this.remoteSid) this.pc.restartIce();
                return;
            }
            if (msg.desc) {
                const desc = msg.desc;
                if (desc.type === 'offer') {
                    if (this.offerer) return;
                    if (this.remoteSid && msg.sid !== this.remoteSid && this.pc.remoteDescription) this.reset(false);
                    this.remoteSid = msg.sid;
                    await this.pc.setRemoteDescription(desc);
                    for (const t of this.pc.getTransceivers()) {
                        const kind = t.receiver.track?.kind;
                        if (kind === 'audio' && !this.audioSender) { this.audioSender = t.sender; await t.sender.replaceTrack(audioTrack()); t.direction = 'sendrecv'; }
                        if (kind === 'video' && !this.videoSender) { this.videoSender = t.sender; await t.sender.replaceTrack(outgoingVideo()); t.direction = 'sendrecv'; }
                    }
                    await this.pc.setLocalDescription();
                    this.send('description', { desc: this.pc.localDescription.toJSON() });
                } else if (desc.type === 'answer') {
                    if (!this.offerer || this.pc.signalingState !== 'have-local-offer') return;
                    this.remoteSid = msg.sid;
                    await this.pc.setRemoteDescription(desc);
                }
                for (const c of this.pending.splice(0)) await this.pc.addIceCandidate(c).catch(() => {});
                return;
            }
            if (msg.cand) {
                if (msg.sid !== this.remoteSid) return;
                if (!this.pc.remoteDescription) { this.pending.push(msg.cand); return; }
                await this.pc.addIceCandidate(msg.cand).catch(() => {});
            }
        }

        onState(pc) {
            if (pc !== this.pc) return;
            const s = pc.connectionState;
            this.tile.querySelector('.zm-tile-net').hidden = s === 'connected';
            if (s === 'connected') { this.restarts = 0; applyQuality(); }
            if (s === 'failed') {
                if (!this.offerer) { this.send('description', { restart: true }); return; }
                if (this.restarts++ < 2) pc.restartIce();
                else this.reset(true);
            }
        }

        setVideo(track) { this.videoSender?.replaceTrack(track).catch(() => {}); }

        async setQuality(maxBitrate, scale) {
            const sender = this.videoSender;
            if (!sender?.track || this.pc.connectionState !== 'connected') return;
            try {
                const p = sender.getParameters();
                if (!p.encodings || !p.encodings.length) p.encodings = [{}];
                p.encodings[0].maxBitrate = maxBitrate;
                p.encodings[0].scaleResolutionDownBy = scale;
                await sender.setParameters(p);
            } catch (e) { /* navigateur sans réglage d'envoi */ }
        }

        close() {
            try { this.pc.close(); } catch (e) { /* déjà fermée */ }
            meters.get(this.id)?.source.disconnect();
            meters.delete(this.id);
            this.tile.remove();
        }
    }

    /* ---------- Mosaïque ---------- */

    const grid = $('[data-grid]');
    const template = $('[data-tile-template]');

    /* Zoom à deux doigts sur une présentation (téléphone, tablette) : l'image grossit dans sa tuile,
       sans agrandir la page (plus de défilement horizontal). Un doigt déplace l'image zoomée. */
    const zooms = new WeakMap();

    function resetZoom(tile) {
        const z = zooms.get(tile);
        if (z) { z.scale = 1; z.x = 0; z.y = 0; z.dist = 0; }
        const video = tile.querySelector('video');
        if (video) video.style.transform = '';
        tile.classList.remove('is-zoomed');
    }

    function applyZoom(tile, z) {
        const r = tile.getBoundingClientRect();
        const maxX = (r.width * (z.scale - 1)) / 2;
        const maxY = (r.height * (z.scale - 1)) / 2;
        z.x = Math.max(-maxX, Math.min(maxX, z.x));
        z.y = Math.max(-maxY, Math.min(maxY, z.y));
        tile.querySelector('video').style.transform = z.scale > 1 ? `translate(${z.x}px, ${z.y}px) scale(${z.scale})` : '';
        tile.classList.toggle('is-zoomed', z.scale > 1);
    }

    function enableZoom(tile) {
        const z = { scale: 1, x: 0, y: 0, dist: 0, base: 1, pts: new Map() };
        zooms.set(tile, z);
        tile.addEventListener('pointerdown', (e) => {
            if (e.pointerType !== 'touch' || !tile.classList.contains('is-screen')) return;
            z.pts.set(e.pointerId, { x: e.clientX, y: e.clientY });
        });
        tile.addEventListener('pointermove', (e) => {
            const prev = z.pts.get(e.pointerId);
            if (!prev) return;
            z.pts.set(e.pointerId, { x: e.clientX, y: e.clientY });
            if (z.pts.size === 2) {
                const [a, b] = [...z.pts.values()];
                const dist = Math.hypot(a.x - b.x, a.y - b.y);
                if (!z.dist) { z.dist = dist; z.base = z.scale; return; }
                z.scale = Math.max(1, Math.min(4, z.base * dist / z.dist));
                if (z.scale === 1) { z.x = 0; z.y = 0; }
            } else if (z.pts.size === 1 && z.scale > 1) {
                z.x += e.clientX - prev.x;
                z.y += e.clientY - prev.y;
            } else {
                return;
            }
            applyZoom(tile, z);
        });
        const up = (e) => { z.pts.delete(e.pointerId); if (z.pts.size < 2) z.dist = 0; };
        tile.addEventListener('pointerup', up);
        tile.addEventListener('pointercancel', up);
    }

    function createTile(id) {
        const tile = template.content.firstElementChild.cloneNode(true);
        tile.dataset.id = id;
        tile.style.setProperty('--zm-avatar', avatarColor(id));
        tile.querySelector('.zm-tile-pin').addEventListener('click', () => pin(state.pinned === id ? null : id, true));
        tile.addEventListener('dblclick', () => {
            // Double appui sur une présentation zoomée : retour à la taille normale ; en plein écran : on en sort.
            if (tile.classList.contains('is-zoomed')) return resetZoom(tile);
            if (document.fullscreenElement === tile) return document.exitFullscreen().catch(() => {});
            pin(state.pinned === id ? null : id, true);
        });
        enableZoom(tile);
        grid.append(tile);
        layout();
        return tile;
    }

    let localTile = null;
    function updateLocalTile() {
        if (!localTile) return;
        const video = localTile.querySelector('video');
        const track = outgoingVideo();
        const stream = state.screen || (track ? localView() : null);
        if (video.srcObject !== stream) video.srcObject = stream;
        localTile.classList.toggle('is-mirrored', !state.screen);
        localTile.classList.toggle('no-video', !track);
        localTile.querySelector('.zm-tile-avatar span').textContent = initials($('[data-name]').value);
        localTile.querySelector('.zm-tile-name span').textContent = $('[data-name]').value + ' (vous)' + (state.screen ? ' · présente' : '');
        localTile.querySelector('.zm-muted').hidden = state.media.audio;
        localTile.querySelector('.zm-hand').hidden = !state.media.hand;
    }

    function updateTile(id) {
        const peer = state.peers.get(id);
        const p = state.people.get(id);
        if (!peer || !p) return;
        const tile = peer.tile;
        const videoTrack = peer.remote.getVideoTracks()[0];
        const hasVideo = (p.media.video || p.media.screen) && videoTrack && !videoTrack.muted;
        tile.classList.toggle('no-video', !hasVideo);
        tile.classList.toggle('is-screen', !!p.media.screen);
        if (!p.media.screen) resetZoom(tile);
        tile.querySelector('.zm-tile-avatar span').textContent = initials(p.name);
        tile.querySelector('.zm-tile-name span').textContent = p.name + (isOrganizer(p.role) ? ` · ${roleLabel(p.role).toLowerCase()}` : '') + (p.media.screen ? ' · présente' : '');
        tile.querySelector('.zm-muted').hidden = p.media.audio;
        tile.querySelector('.zm-hand').hidden = !p.media.hand;
    }

    function pin(id, manual) {
        state.pinned = id;
        state.autoPinned = !manual && id !== null;
        layout();
    }

    function layout() {
        const tiles = $$('.zm-tile', grid);
        const pinned = state.pinned && tiles.find((t) => t.dataset.id === state.pinned);
        const speaker = !!pinned && tiles.length > 1;
        grid.classList.toggle('is-speaker', speaker);
        tiles.forEach((t) => t.classList.toggle('is-pinned', speaker && t === pinned));
        grid.dataset.count = String(speaker ? tiles.length - 1 : tiles.length);
        $('[data-people-count]').textContent = String(state.people.size + 1);
    }

    /* ---------- Participants, salle d'attente ---------- */

    function syncPeople(list) {
        const ids = new Set(list.map((p) => p.id));
        for (const [id, peer] of state.peers) {
            if (!ids.has(id)) {
                const name = state.people.get(id)?.name;
                peer.close();
                state.peers.delete(id);
                state.people.delete(id);
                if (state.pinned === id) pin(null);
                if (name) toast(`${name} a quitté la réunion.`);
            }
        }
        for (const p of list) {
            const before = state.people.get(p.id);
            state.people.set(p.id, p);
            if (!state.peers.has(p.id)) {
                state.peers.set(p.id, new Peer(p.id));
                if (state.view === 'call' && state.joinedAt && Date.now() - state.joinedAt > 3000) toast(`${p.name} a rejoint la réunion.`);
                applyQuality();
            }
            if (before && !before.media.hand && p.media.hand) toast(`${p.name} lève la main.`);
            updateTile(p.id);
        }
        // Quelqu'un présente son écran : il passe en grand (sauf choix contraire).
        const presenter = list.find((p) => p.media.screen);
        if (presenter && (!state.pinned || state.autoPinned) && state.pinned !== presenter.id) pin(presenter.id, false);
        if (!presenter && state.autoPinned) pin(null);
        layout();
        renderPeople();
    }

    function syncWaiting(list) {
        if (!isOrganizer()) return;
        for (const p of list) {
            if (!state.waiting.has(p.id)) {
                toast(`${p.name} demande à participer.`, { label: 'Faire entrer', run: () => hostAction('admit', p.id) });
                ping();
            }
        }
        state.waiting = new Map(list.map((p) => [p.id, p]));
        const count = $('[data-waiting-count]');
        count.hidden = list.length === 0;
        count.textContent = String(list.length);
        renderPeople();
    }

    function renderPeople() {
        const box = $('[data-waiting-list]');
        box.replaceChildren();
        if (state.waiting.size) {
            const h = document.createElement('p');
            h.className = 'small text-uppercase fw-bold text-warning mb-2';
            h.textContent = 'En attente';
            box.append(h);
            for (const p of state.waiting.values()) {
                const row = personRow(p);
                row.append(button('Faire entrer', 'btn-zm', () => hostAction('admit', p.id)), button('Refuser', 'btn-outline-light', () => hostAction('refuse', p.id)));
                box.append(row);
            }
        }
        const list = $('[data-people]');
        const me = { id: state.me, name: $('[data-name]').value + ' (vous)', role: state.role, media: state.media };
        const raised = [...state.people.values()].filter((p) => p.media.hand);
        const lowerAll = $('[data-lower-all]');
        if (lowerAll) lowerAll.remove();
        if (isOrganizer() && raised.length > 1) {
            const b = button(`Baisser toutes les mains (${raised.length})`, 'btn-outline-light zm-lower-all', () => hostAction('lower', null));
            b.dataset.lowerAll = '';
            list.before(b);
        }
        // Mains levées en premier, dans l'ordre de la liste.
        const people = [me, ...raised, ...[...state.people.values()].filter((p) => !p.media.hand)];
        list.replaceChildren(...people.map((p) => {
            const li = personRow(p, 'li');
            if (isOrganizer() && p.id !== state.me) {
                if (p.media.hand) li.append(iconButton('fa-hand', `Baisser la main de ${p.name}`, () => hostAction('lower', p.id)));
                if (p.media.audio) li.append(iconButton('fa-microphone-slash', `Couper le micro de ${p.name}`, () => hostAction('mute', p.id)));
                li.append(iconButton('fa-user-xmark', `Retirer ${p.name} de la réunion`, async () => {
                    if (await ask({ title: `Retirer ${p.name} de la réunion ?`, text: 'Cette personne quitte l\'appel tout de suite.', yes: 'Retirer' })) hostAction('remove', p.id);
                }));
            }
            return li;
        }));
    }

    function personRow(p, tag = 'div') {
        const row = document.createElement(tag);
        row.className = 'zm-person';
        const av = document.createElement('span');
        av.className = 'zm-person-avatar';
        av.style.background = avatarColor(p.id);
        av.textContent = initials(p.name);
        const name = document.createElement('span');
        name.className = 'zm-person-name';
        name.textContent = p.name;
        if (isOrganizer(p.role)) {
            const s = document.createElement('small');
            s.textContent = roleLabel(p.role);
            name.append(s);
        }
        row.append(av, name);
        if (p.media?.hand) {
            const h = document.createElement('i');
            h.className = 'fa-solid fa-hand zm-person-hand me-1';
            h.title = 'Main levée';
            row.append(h);
        }
        if (p.media && !p.media.audio) {
            const i = document.createElement('i');
            i.className = 'fa-solid fa-microphone-slash text-white-50 me-1';
            row.append(i);
        }
        return row;
    }

    function button(label, cls, run) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = `btn btn-sm ${cls} ms-1`;
        b.textContent = label;
        b.addEventListener('click', run);
        return b;
    }

    function iconButton(icon, label, run) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm btn-link text-white-50';
        b.title = label;
        b.innerHTML = `<i class="fa-solid ${icon}"></i><span class="visually-hidden"></span>`;
        b.querySelector('span').textContent = label;
        b.addEventListener('click', run);
        return b;
    }

    async function hostAction(action, participant, value) {
        const res = await api(cfg.endpoints.action, { action, participant, value }).catch(() => null);
        if (!res) return toast('Action impossible : vérifiez votre connexion.');
        if (!res.ok) {
            const data = await res.json().catch(() => ({}));
            return toast(data.message || 'Action impossible.');
        }
        if (action === 'admit' || action === 'refuse') {
            state.waiting.delete(participant);
            renderPeople();
        }
        if (action === 'mute') toast('Le micro de ce participant a été coupé.');
        if (action === 'lower') {
            for (const p of state.people.values()) if (!participant || p.id === participant) p.media.hand = false;
            renderPeople();
            for (const id of state.people.keys()) updateTile(id);
        }
        kick();
    }

    /* ---------- Liens de ZUKO montrés aux invités ---------- */

    /** L'organisateur montre un lien prévu pour (« push ») : il s'affiche en grand chez les invités. */
    async function pushAction(index) {
        const res = await api(cfg.endpoints.action, { action: 'push', index }).catch(() => null);
        const data = res ? await res.json().catch(() => ({})) : {};
        if (res && res.ok) {
            const action = (cfg.actions || [])[index] || {};
            showBanner({ intro: 'Affiché chez les invités :', label: data.pushed, icon: action.icon, url: action.url });
        } else {
            toast(data.message || 'Action impossible : vérifiez votre connexion.');
        }
    }

    const isHttps = (url) => /^https:\/\/[^\s]+$/.test(url || '');
    const iconName = (icon) => (/^[a-z0-9-]{1,40}$/.test(icon || '') ? icon : 'arrow-up-right-from-square');

    function faIcon(icon, extra = '') {
        const i = document.createElement('i');
        i.className = `fa-solid fa-${iconName(icon)}${extra}`;
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    let pushReturn = null;
    let lastPush = null;
    function showPush(push) {
        if (!push || !isHttps(push.url) || typeof push.label !== 'string') return;
        const box = $('[data-push]');
        lastPush = push;
        pushReturn = document.activeElement;
        $('[data-push-by]').textContent = pushIntro(push);
        $('[data-push-label]').textContent = push.label;
        $('[data-push-icon]').className = `fa-solid fa-${iconName(push.icon)} me-2`;
        $('[data-push-open]').href = push.url;
        box.hidden = false;
        ping();
        $('[data-push-open]').focus();
    }

    const pushIntro = (push) => (push.by ? `${push.by} vous propose :` : 'L\'organisateur vous propose :');

    /** Fenêtre fermée (« Ouvrir » ou « Plus tard ») : le lien reste à portée dans un bandeau. */
    function hidePush() {
        $('[data-push]').hidden = true;
        if (lastPush) showBanner({ intro: pushIntro(lastPush), label: lastPush.label, icon: lastPush.icon, url: lastPush.url });
        lastPush = null;
        pushReturn?.focus?.();
        pushReturn = null;
    }

    /** Bandeau en haut de la réunion : lien proposé (invité) ou lien envoyé aux invités (organisateur). */
    function showBanner({ intro, label, icon, url }) {
        const banner = $('[data-banner]');
        if (!banner) return;
        $('[data-banner-intro]').textContent = intro;
        $('[data-banner-label]').textContent = label || '';
        $('[data-banner-icon]').className = `fa-solid fa-${iconName(icon)}`;
        const open = $('[data-banner-open]');
        open.hidden = !isHttps(url);
        if (isHttps(url)) open.href = url; else open.removeAttribute('href');
        banner.hidden = false;
    }

    function actionLink(a, className) {
        const link = document.createElement('a');
        link.className = className;
        link.href = a.url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.append(faIcon(a.icon, ' me-2'), document.createTextNode(a.label));
        return link;
    }

    /** Liens de ZUKO de l'organisateur (menu « Dans ZUKO » et écran de fin), à jour pendant la réunion. */
    function renderActions(actions) {
        if (!cfg.isHost) return;
        cfg.actions = actions.filter((a) => a && isHttps(a.url) && typeof a.label === 'string');
        const heads = $$('[data-zuko-head]');
        if (heads.length) {
            const menu = heads[0].parentElement;
            $$('[data-zuko-item]', menu).forEach((li) => li.parentNode.removeChild(li));
            heads.forEach((h) => { h.hidden = cfg.actions.length === 0; });
            cfg.actions.forEach((a, index) => {
                const li = document.createElement('li');
                li.dataset.zukoItem = '';
                li.append(actionLink(a, 'dropdown-item'));
                menu.append(li);
                if (a.push) {
                    const li2 = document.createElement('li');
                    li2.dataset.zukoItem = '';
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'dropdown-item ps-5 small';
                    btn.append(faIcon('share-from-square', ' me-2'), document.createTextNode('Montrer aux invités'));
                    btn.addEventListener('click', () => pushAction(index));
                    li2.append(btn);
                    menu.append(li2);
                }
            });
        }
        const next = $('[data-next]');
        if (next) {
            next.hidden = cfg.actions.length === 0;
            $('[data-next-list]').replaceChildren(...cfg.actions.map((a, i) => actionLink(a, `btn ${i === 0 ? 'btn-zm' : 'btn-outline-light'}`)));
        }
    }

    /** ZUKO a ajouté un lien pendant la réunion : il rejoint le menu ; montré aux invités ou non. */
    function receiveZukoAction(notice) {
        if (!cfg.isHost || !notice || !Array.isArray(notice.actions)) return;
        renderActions(notice.actions);
        const added = notice.added || {};
        if (typeof added.label !== 'string') return;
        if (notice.shown) {
            const intro = notice.guests > 1 ? `Envoyé par ZUKO aux ${notice.guests} invités :` : 'Envoyé par ZUKO à l\'invité :';
            showBanner({ intro, label: added.label, icon: added.icon, url: added.url });
            ping();
        } else {
            toast(`Nouveau lien de ZUKO dans le menu : « ${added.label} ».`);
        }
    }

    function ping() {
        const c = ctx();
        if (!c) return;
        const o = c.createOscillator();
        const g = c.createGain();
        o.frequency.value = 880;
        g.gain.setValueAtTime(0.06, c.currentTime);
        g.gain.exponentialRampToValueAtTime(0.0001, c.currentTime + 0.35);
        o.connect(g).connect(c.destination);
        o.start();
        o.stop(c.currentTime + 0.35);
    }

    /* ---------- Réactions ---------- */

    // Clé envoyée → [emoji, nom de la réaction, ce que les autres entendent (lecteur d'écran)].
    const REACTIONS = {
        thumbs: ['👍', 'J\'aime', 'aime'],
        clap: ['👏', 'Applaudir', 'applaudit'],
        heart: ['❤️', 'J\'adore', 'adore'],
        laugh: ['😂', 'Rire', 'rit'],
        party: ['🎉', 'Bravo', 'dit bravo'],
    };

    function react(key) {
        if (!REACTIONS[key] || state.view !== 'call' || Date.now() - state.lastReaction < 700) return;
        state.lastReaction = Date.now();
        state.outbox.push({ to: null, type: 'reaction', payload: key });
        showReaction(state.me, key, 'Vous');
        kick(true);
    }

    /** Réaction affichée quelques secondes sur la tuile de son auteur, et annoncée aux lecteurs d'écran. */
    function showReaction(id, key, name) {
        const [emoji, label, verb] = REACTIONS[key] || [];
        if (!emoji) return;
        const tile = id === state.me ? localTile : state.peers.get(id)?.tile;
        if (tile) {
            const el = document.createElement('div');
            el.className = 'zm-reaction';
            el.setAttribute('aria-hidden', 'true');
            el.textContent = emoji;
            el.style.setProperty('--zm-x', `${35 + Math.random() * 30}%`);
            tile.append(el);
            setTimeout(() => el.remove(), 4000);
        }
        announce(id === state.me ? `Réaction envoyée : ${label}` : `${name} ${verb}`);
    }

    function announce(text) {
        const el = $('[data-sr-live]');
        el.textContent = '';
        setTimeout(() => { el.textContent = text; }, 50);
    }

    /* ---------- Sondage rapide ---------- */

    async function pollRequest(body) {
        const res = await api(cfg.endpoints.poll, body).catch(() => null);
        const data = res ? await res.json().catch(() => ({})) : {};
        if (data.poll !== undefined) { state.poll = data.poll; renderPoll(); }
        if (!res || !res.ok) {
            const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
            return { ok: false, message: first || data.message || 'Action impossible : vérifiez votre connexion.' };
        }
        return { ok: true };
    }

    function loadPoll() { return pollRequest({ action: 'show' }); }

    function receivePoll(payload) {
        const known = state.poll && state.poll.id === payload.id;
        state.poll = { ...payload, my_vote: known ? state.poll.my_vote : null };
        if (payload.change === 'created' && state.panel !== 'poll') {
            $('[data-poll-badge]').hidden = false;
            toast(`${payload.author} pose une question : ${payload.question}`, { label: 'Répondre', run: () => openPanel('poll') });
            ping();
        }
        if (payload.change === 'closed') announce(`Sondage clos : ${payload.question}`);
        renderPoll();
    }

    function renderPoll() {
        const view = $('[data-poll-view]');
        const p = state.poll;
        const form = $('[data-poll-form]');
        $('[data-poll-empty]').hidden = !!p;
        view.replaceChildren();
        if (form) form.hidden = !!p && !p.closed;
        if (!p) return;

        const q = document.createElement('h3');
        q.className = 'zm-poll-question';
        q.textContent = p.question;
        const by = document.createElement('p');
        by.className = 'small text-white-50 mb-3';
        by.textContent = `Sondage de ${p.author}${p.closed ? ' · clos' : ''}`;
        view.append(q, by);

        const canVote = !p.closed && p.my_vote === null;
        if (canVote && !isOrganizer()) {
            // Invités : on répond d'abord, les résultats s'affichent ensuite (pas d'influence).
            p.options.forEach((o, i) => {
                const b = button(o.label, 'btn-outline-primary zm-poll-choice', () => vote(i, b));
                b.classList.remove('ms-1');
                view.append(b);
            });
        } else {
            // Organisateur : résultats en direct ; tant qu'il n'a pas répondu, chaque ligne est un bouton de vote.
            p.options.forEach((o, i) => {
                const row = document.createElement(canVote ? 'button' : 'div');
                if (canVote) {
                    row.type = 'button';
                    row.title = `Répondre « ${o.label} »`;
                    row.classList.add('zm-poll-choice');
                    row.addEventListener('click', () => vote(i, row));
                }
                row.className = 'zm-poll-result' + (canVote ? ' zm-poll-choice is-votable' : '') + (p.my_vote === i ? ' is-mine' : '');
                const head = document.createElement('div');
                head.className = 'zm-poll-result-head';
                const label = document.createElement('span');
                label.textContent = o.label + (p.my_vote === i ? ' (votre réponse)' : '');
                const pct = p.total ? Math.round((o.votes / p.total) * 100) : 0;
                const count = document.createElement('span');
                count.className = 'text-white-50 text-nowrap';
                count.textContent = `${o.votes} · ${pct} %`;
                head.append(label, count);
                const bar = document.createElement('div');
                bar.className = 'zm-poll-bar';
                bar.setAttribute('role', 'presentation');
                const fill = document.createElement('span');
                fill.style.width = `${pct}%`;
                bar.append(fill);
                row.append(head, bar);
                view.append(row);
            });
        }
        const total = document.createElement('p');
        total.className = 'small text-white-50 mb-2';
        total.setAttribute('aria-live', 'polite');
        total.textContent = `${p.total} réponse${p.total > 1 ? 's' : ''}${canVote ? (isOrganizer() ? ' · touchez une réponse pour voter' : ' · résultats après votre réponse') : ''}`;
        view.append(total);
        if (isOrganizer() && !p.closed) {
            const close = button('Clore le sondage', 'btn-outline-secondary w-100', async () => {
                close.disabled = true;
                const r = await pollRequest({ action: 'close', poll: p.id });
                if (!r.ok) { close.disabled = false; toast(r.message); }
            });
            close.classList.remove('ms-1');
            view.append(close);
        }
    }

    async function vote(choice, btn) {
        $$('.zm-poll-choice').forEach((b) => { b.disabled = true; });
        const r = await pollRequest({ action: 'vote', poll: state.poll.id, choice });
        if (!r.ok) { toast(r.message); $$('.zm-poll-choice').forEach((b) => { b.disabled = false; }); return; }
        announce('Merci, votre réponse est enregistrée.');
        btn?.blur();
    }

    function pollOptionInput(value = '') {
        const box = $('[data-poll-options]');
        const n = box.children.length + 1;
        const row = document.createElement('div');
        row.className = 'zm-poll-option';
        const id = `zm-poll-option-${rid().slice(0, 8)}`;
        const label = document.createElement('label');
        label.className = 'visually-hidden';
        label.htmlFor = id;
        label.textContent = `Réponse ${n}`;
        const input = document.createElement('input');
        input.id = id;
        input.className = 'form-control form-control-sm';
        input.maxLength = 80;
        input.placeholder = `Réponse ${n}`;
        input.value = value;
        input.dataset.pollOption = '';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-sm btn-link text-white-50';
        remove.title = 'Retirer cette réponse';
        remove.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i><span class="visually-hidden">Retirer cette réponse</span>';
        remove.addEventListener('click', () => { row.remove(); refreshPollForm(); });
        row.append(label, input, remove);
        box.append(row);
        refreshPollForm();
        return input;
    }

    function refreshPollForm() {
        const rows = $$('[data-poll-options] .zm-poll-option');
        rows.forEach((row, i) => {
            row.querySelector('label').textContent = `Réponse ${i + 1}`;
            row.querySelector('input').placeholder = `Réponse ${i + 1}`;
            row.querySelector('button').hidden = rows.length <= 2;
        });
        const add = $('[data-poll-add]');
        if (add) add.hidden = rows.length >= 5;
    }

    async function createPoll(e) {
        e.preventDefault();
        const error = $('[data-poll-error]');
        const question = $('[data-poll-question]').value.trim();
        const options = $$('[data-poll-option]').map((i) => i.value.trim()).filter(Boolean);
        error.hidden = true;
        if (!question || options.length < 2) {
            error.textContent = 'Écrivez la question et au moins deux réponses.';
            error.hidden = false;
            return;
        }
        const submit = e.target.querySelector('button.btn-zm');
        submit.disabled = true;
        const r = await pollRequest({ action: 'create', question, options });
        submit.disabled = false;
        if (!r.ok) { error.textContent = r.message; error.hidden = false; return; }
        $('[data-poll-question]').value = '';
        $('[data-poll-options]').replaceChildren();
        pollOptionInput();
        pollOptionInput();
        toast('Sondage envoyé à tous les participants.');
    }

    /* ---------- Fichiers partagés ---------- */

    function sizeText(bytes) {
        if (bytes < 1024) return `${bytes} o`;
        if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} Ko`;
        return `${(bytes / 1024 / 1024).toFixed(1).replace('.', ',')} Mo`;
    }

    function participantHeaders() {
        return { Accept: 'application/json', 'X-Participant': state.me, 'X-Participant-Token': state.token };
    }

    async function loadFiles() {
        if (!cfg.files?.enabled || !state.me) return;
        const res = await fetch(cfg.endpoints.files, { headers: participantHeaders() }).catch(() => null);
        const data = res && res.ok ? await res.json().catch(() => null) : null;
        if (!data) return;
        state.files = new Map(data.files.map((f) => [f.id, f]));
        state.filesLoaded = true;
        renderFiles();
    }

    function fileStatus(text, error) {
        const el = $('[data-file-status]');
        el.textContent = text;
        el.classList.toggle('is-error', !!error);
    }

    function renderFiles() {
        const list = $('[data-files]');
        if (!list) return;
        const files = [...state.files.values()].reverse();
        $('[data-files-empty]').hidden = files.length > 0;
        list.replaceChildren(...files.map((f) => {
            const li = document.createElement('li');
            li.className = 'zm-file';
            const icon = document.createElement('span');
            icon.className = 'zm-file-icon';
            icon.innerHTML = '<i class="fa-solid fa-file" aria-hidden="true"></i>';
            const text = document.createElement('span');
            text.className = 'zm-file-text';
            const name = document.createElement('span');
            name.className = 'zm-file-name';
            name.textContent = f.name;
            name.title = f.name;
            const meta = document.createElement('span');
            meta.className = 'zm-file-meta';
            meta.textContent = `${sizeText(f.size)} · ${f.mine ? 'vous' : f.by} · ${clockText(f.at)}`;
            text.append(name, meta);
            li.append(icon, text, iconButton('fa-download', `Télécharger ${f.name}`, () => downloadFile(f)));
            if (f.mine || isOrganizer()) {
                li.append(iconButton('fa-trash-can', `Retirer ${f.name}`, async () => {
                    if (await ask({ title: `Retirer « ${f.name} » ?`, text: 'Le fichier disparaît pour tous les participants.', yes: 'Retirer le fichier' })) removeFile(f);
                }));
            }
            li.querySelectorAll('.btn-link').forEach((b) => b.classList.replace('text-white-50', 'text-secondary'));
            return li;
        }));
    }

    function uploadFile(file) {
        if (!file) return;
        const max = (cfg.files?.max_mb || 20) * 1024 * 1024;
        if (file.size > max) return fileStatus(`« ${file.name} » est trop lourd : ${cfg.files.max_mb} Mo au plus.`, true);
        if (file.size === 0) return fileStatus('Ce fichier est vide.', true);
        const progress = $('[data-file-progress]');
        const bar = progress.querySelector('.progress-bar');
        const pick = $('[data-file-pick]');
        pick.disabled = true;
        progress.hidden = false;
        bar.style.width = '0%';
        fileStatus(`Envoi de « ${file.name} »…`);
        const form = new FormData();
        form.append('file', file);
        const xhr = new XMLHttpRequest();
        xhr.open('POST', cfg.endpoints.files);
        for (const [k, v] of Object.entries(participantHeaders())) xhr.setRequestHeader(k, v);
        xhr.upload.addEventListener('progress', (e) => {
            if (!e.lengthComputable) return;
            const pct = Math.round((e.loaded / e.total) * 100);
            bar.style.width = `${pct}%`;
            progress.setAttribute('aria-valuenow', String(pct));
        });
        xhr.addEventListener('loadend', () => {
            pick.disabled = false;
            progress.hidden = true;
            let data = {};
            try { data = JSON.parse(xhr.responseText || '{}'); } catch (e) { /* réponse non JSON */ }
            if (xhr.status === 201 && data.file) {
                state.files.set(data.file.id, data.file);
                renderFiles();
                fileStatus(`« ${data.file.name} » est partagé avec les participants.`);
                return;
            }
            const message = data.errors?.file?.[0] || data.message
                || (xhr.status === 413 ? `Fichier trop lourd : ${cfg.files.max_mb} Mo au plus.` : xhr.status === 429 ? 'Trop d\'envois d\'un coup : patientez une minute.' : 'Envoi impossible : vérifiez votre connexion.');
            fileStatus(message, true);
        });
        xhr.send(form);
    }

    /** Téléchargement avec l'identification du participant (jamais de lien direct vers le fichier). */
    async function downloadFile(f) {
        fileStatus(`Téléchargement de « ${f.name} »…`);
        const res = await fetch(`${cfg.endpoints.files}/${encodeURIComponent(f.id)}`, { headers: participantHeaders() }).catch(() => null);
        if (!res || !res.ok) {
            if (res?.status === 404) { state.files.delete(f.id); renderFiles(); }
            return fileStatus(res?.status === 404 ? 'Ce fichier n\'est plus disponible.' : 'Téléchargement impossible : vérifiez votre connexion.', true);
        }
        const url = URL.createObjectURL(await res.blob());
        const a = document.createElement('a');
        a.href = url;
        a.download = f.name;
        a.rel = 'noopener';
        document.body.append(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 30000);
        fileStatus('');
    }

    async function removeFile(f) {
        const res = await fetch(`${cfg.endpoints.files}/${encodeURIComponent(f.id)}`, { method: 'DELETE', headers: participantHeaders() }).catch(() => null);
        if (!res || (!res.ok && res.status !== 404)) return fileStatus('Impossible de retirer ce fichier.', true);
        state.files.delete(f.id);
        renderFiles();
    }

    function receiveFile(payload) {
        if (payload.action === 'removed') {
            state.files.delete(payload.id);
        } else if (payload.action === 'added' && payload.id) {
            state.files.set(payload.id, { ...payload, mine: false });
            if (state.panel !== 'files') {
                const badge = $('[data-files-badge]');
                if (badge) { badge.hidden = false; badge.textContent = '•'; }
                toast(`${payload.by} partage « ${payload.name} ».`, { label: 'Voir', run: () => openPanel('files') });
            }
        }
        renderFiles();
    }

    /* ---------- Sous-titres et compte rendu ---------- */

    const SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
    const captions = {
        enabled: false,        // activés par l'organisateur
        consent: null,         // mon accord (vu par le serveur) : true, false ou null
        asking: false,
        show: localStorage.getItem('zm-captions-show') !== '0',
        rec: null,
        wanted: false,
        quickEnds: 0,
        startedAt: 0,
        unsupported: !SpeechRec,
        lines: [],
        interim: '',
    };

    /** État reçu à chaque échange : sous-titres activés ou non, et mon accord. */
    function syncCaptions(enabled, consent) {
        const changed = enabled !== captions.enabled;
        captions.enabled = enabled;
        if (!captions.asking) captions.consent = consent ?? null;
        if (changed) {
            if (enabled) {
                if (captions.unsupported) {
                    toast('L\'organisateur a activé les sous-titres. Sous-titres indisponibles dans ce navigateur : votre voix ne sera pas transcrite, mais vous pouvez lire ceux des autres.');
                } else if (captions.consent === null) {
                    askConsent();
                }
            } else {
                hideConsent();
                captions.lines = [];
                captions.interim = '';
                if (state.joinedAt && Date.now() - state.joinedAt > 3000) toast('Les sous-titres sont désactivés.');
            }
        }
        if (!enabled && captions.consent !== null) captions.consent = null;
        updateRecognition();
        refreshCaptionsUi();
    }

    let consentReturn = null;
    function askConsent() {
        if (captions.unsupported) return;
        const box = $('[data-consent]');
        if (!box.hidden) return;
        consentReturn = document.activeElement;
        box.hidden = false;
        ping();
        $('[data-consent-yes]').focus();
    }

    function hideConsent() {
        const box = $('[data-consent]');
        if (box.hidden) return;
        box.hidden = true;
        consentReturn?.focus?.();
        consentReturn = null;
    }

    async function answerConsent(yes) {
        hideConsent();
        captions.asking = true;
        const res = await api(cfg.endpoints.captions, { consent: yes }).catch(() => null);
        captions.asking = false;
        if (!res || !res.ok) {
            toast('Réponse non enregistrée : vérifiez votre connexion.');
            refreshCaptionsUi();
            return;
        }
        captions.consent = yes;
        toast(yes ? 'Merci. Votre voix est transcrite tant que votre micro est ouvert.' : 'Votre voix ne sera pas transcrite.');
        updateRecognition();
        refreshCaptionsUi();
    }

    /** Transcription de MON micro seulement : sous-titres activés, accord donné, micro ouvert. */
    function updateRecognition() {
        const want = !captions.unsupported && captions.enabled && captions.consent === true && state.view === 'call' && state.media.audio && !!audioTrack();
        captions.wanted = want;
        if (want && !captions.rec) startRecognition();
        if (!want && captions.rec) stopRecognition();
    }

    function startRecognition() {
        let rec;
        try {
            rec = new SpeechRec();
        } catch (e) {
            captions.unsupported = true;
            return;
        }
        rec.lang = 'fr-FR';
        rec.continuous = true;
        rec.interimResults = true;
        rec.maxAlternatives = 1;
        rec.onresult = (e) => {
            let interim = '';
            for (let i = e.resultIndex; i < e.results.length; i++) {
                const r = e.results[i];
                const text = (r[0]?.transcript || '').trim();
                if (!text) continue;
                if (r.isFinal) sendCaption(text); else interim += (interim ? ' ' : '') + text;
            }
            captions.interim = interim;
            renderCaptions();
        };
        rec.onerror = (e) => {
            if (e.error === 'not-allowed' || e.error === 'service-not-allowed' || e.error === 'language-not-supported') {
                captions.unsupported = true;
                captions.wanted = false;
                toast('Sous-titres indisponibles dans ce navigateur : votre voix ne sera pas transcrite.');
                refreshCaptionsUi();
            }
        };
        rec.onend = () => {
            if (captions.rec !== rec) return;
            captions.rec = null;
            captions.interim = '';
            // Arrêt après un silence : on relance, sauf arrêts en série (service injoignable).
            captions.quickEnds = Date.now() - captions.startedAt < 2000 ? captions.quickEnds + 1 : 0;
            if (captions.quickEnds >= 5) {
                captions.unsupported = true;
                toast('Sous-titres indisponibles dans ce navigateur pour le moment : votre voix n\'est pas transcrite.');
                refreshCaptionsUi();
                return;
            }
            if (captions.wanted) setTimeout(updateRecognition, 300 * (captions.quickEnds + 1));
        };
        captions.rec = rec;
        captions.startedAt = Date.now();
        try { rec.start(); } catch (e) { captions.rec = null; }
    }

    function stopRecognition() {
        const rec = captions.rec;
        captions.rec = null;
        captions.interim = '';
        if (rec) { rec.onend = null; rec.onresult = null; try { rec.abort(); } catch (e) { /* déjà arrêtée */ } }
        renderCaptions();
    }

    function sendCaption(text) {
        const line = text.slice(0, 500);
        state.outbox.push({ to: null, type: 'caption', payload: line });
        addCaption('Vous', line);
        kick(true);
    }

    function addCaption(name, text) {
        captions.lines.push({ name, text, at: Date.now() });
        captions.lines = captions.lines.slice(-3);
        renderCaptions();
        setTimeout(renderCaptions, 8100);
    }

    function renderCaptions() {
        const box = $('[data-captions]');
        const now = Date.now();
        captions.lines = captions.lines.filter((l) => now - l.at < 8000);
        const visible = captions.enabled && captions.show && state.view === 'call';
        box.hidden = !visible || (!captions.lines.length && !captions.interim);
        if (box.hidden) return;
        const rows = captions.lines.map((l) => {
            const p = document.createElement('p');
            p.className = 'zm-caption mb-0';
            const who = document.createElement('strong');
            who.textContent = l.name;
            p.append(who, document.createTextNode(l.text));
            return p;
        });
        if (captions.interim) {
            const p = document.createElement('p');
            p.className = 'zm-caption is-interim mb-0';
            p.setAttribute('aria-hidden', 'true');
            p.textContent = captions.interim;
            rows.push(p);
        }
        box.replaceChildren(...rows);
    }

    function setCaptionsShown(on) {
        captions.show = on;
        localStorage.setItem('zm-captions-show', on ? '1' : '0');
        refreshCaptionsUi();
    }

    function refreshCaptionsUi() {
        const toggle = $('[data-captions-toggle]');
        toggle.hidden = !captions.enabled;
        toggle.setAttribute('aria-pressed', String(captions.show));
        toggle.classList.toggle('is-active', captions.show);
        // Bouton à bascule : libellé fixe, état donné par aria-pressed.
        toggle.title = captions.show ? 'Afficher les sous-titres (activé)' : 'Afficher les sous-titres';
        const sw = $('[data-captions-switch]');
        if (sw && document.activeElement !== sw) sw.checked = captions.enabled;
        const show = $('[data-captions-show]');
        show.checked = captions.show;
        show.disabled = !captions.enabled;
        const status = $('[data-captions-status]');
        const change = $('[data-consent-change]');
        change.hidden = true;
        if (!captions.enabled) {
            status.textContent = 'Les sous-titres ne sont pas activés par l\'organisateur.';
        } else if (captions.unsupported) {
            status.textContent = 'Sous-titres indisponibles dans ce navigateur : votre voix n\'est pas transcrite. Vous voyez ceux des autres.';
        } else if (captions.consent === true) {
            status.textContent = state.media.audio ? 'Votre voix est transcrite (micro ouvert).' : 'Votre voix sera transcrite quand votre micro sera ouvert.';
            change.textContent = 'Ne plus transcrire ma voix';
            change.hidden = false;
        } else {
            status.textContent = captions.consent === false ? 'Votre voix n\'est pas transcrite (vous avez refusé).' : 'Votre accord est demandé pour transcrire votre voix.';
            change.textContent = 'Accepter la transcription de ma voix';
            change.hidden = false;
        }
        $$('.zm-tile').forEach((tile) => {
            const p = tile.dataset.id === state.me ? { captions: captions.consent } : state.people.get(tile.dataset.id);
            const cc = tile.querySelector('.zm-cc');
            if (cc) cc.hidden = !(captions.enabled && p?.captions === true);
        });
        renderCaptions();
    }

    /* ---------- Messages ---------- */

    function addMessage(name, text, mine, at) {
        const list = $('[data-messages]');
        const li = document.createElement('li');
        li.className = mine ? 'is-mine' : '';
        const head = document.createElement('div');
        head.className = 'zm-msg-head';
        head.textContent = `${mine ? 'Vous' : name} · ${new Date(at || Date.now()).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })}`;
        const body = document.createElement('div');
        body.className = 'zm-msg-body';
        // Liens cliquables, sans jamais interpréter de HTML.
        text.split(/(https?:\/\/[^\s<]+)/g).forEach((part, i) => {
            if (i % 2) {
                const a = document.createElement('a');
                a.href = part;
                a.textContent = part;
                a.target = '_blank';
                a.rel = 'noopener noreferrer';
                body.append(a);
            } else {
                body.append(document.createTextNode(part));
            }
        });
        li.append(head, body);
        list.append(li);
        list.scrollTop = list.scrollHeight;
        if (!mine && state.panel !== 'chat') {
            state.unread++;
            const badge = $('[data-unread]');
            badge.hidden = false;
            badge.textContent = String(state.unread);
            toast(`${name} : ${text.slice(0, 80)}`, { label: 'Lire', run: () => openPanel('chat') });
        }
    }

    const PANEL_TITLES = { chat: 'Messages', notes: 'Notes', people: 'Participants', settings: 'Réglages', poll: 'Sondage', files: 'Fichiers' };

    function openPanel(which) {
        const panel = $('[data-panel]');
        if (state.panel === 'notes' && which !== 'notes') saveNotes(true);
        if (state.panel === which) { closePanel(); return; }
        state.panel = which;
        panel.hidden = false;
        $('[data-panel-title]').textContent = PANEL_TITLES[which] || '';
        $$('[data-panel-body]').forEach((b) => { b.hidden = b.dataset.panelBody !== which; });
        if (which === 'chat') {
            state.unread = 0;
            $('[data-unread]').hidden = true;
            $('[data-chat-input]').focus();
        }
        if (which === 'notes') openNotes();
        if (which === 'poll') {
            $('[data-poll-badge]').hidden = true;
            renderPoll();
        }
        if (which === 'files') {
            const badge = $('[data-files-badge]');
            if (badge) badge.hidden = true;
            if (!state.filesLoaded) loadFiles(); else renderFiles();
        }
    }

    function closePanel() {
        if (state.panel === 'notes') saveNotes(true);
        $('[data-panel]').hidden = true;
        state.panel = null;
    }

    /* ---------- Notes de l'organisateur ---------- */

    const notes = { loaded: false, dirty: false, unsent: false, timer: null };

    /** Premier affichage : reprend les notes déjà prises (par vous ou un co-organisateur). */
    async function openNotes() {
        const area = $('[data-notes]');
        area.focus();
        if (notes.loaded) return;
        const res = await api(cfg.endpoints.notes, {}).catch(() => null);
        const data = res && res.ok ? await res.json().catch(() => null) : null;
        if (data && !notes.dirty) area.value = data.notes || '';
        notes.loaded = !!data;
        notesStatus(data?.saved_at ? `Enregistré à ${clockText(data.saved_at)}` : '');
    }

    function clockText(at) { return new Date(at || Date.now()).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }); }

    function notesStatus(text) { const el = $('[data-notes-status]'); if (el) el.textContent = text; }

    function notesChanged() {
        notes.dirty = true;
        notes.unsent = true;
        notesStatus('Enregistrement…');
        clearTimeout(notes.timer);
        notes.timer = setTimeout(() => saveNotes(false), 1200);
    }

    /** Enregistre les notes ; send : les envoyer aussi dans ZUKO (panneau fermé, départ). */
    async function saveNotes(send, keepalive) {
        const area = $('[data-notes]');
        if (!area || !state.me || !isOrganizer() || (!notes.dirty && !(send && notes.unsent))) return;
        clearTimeout(notes.timer);
        const text = area.value;
        notes.dirty = false;
        try {
            const res = await api(cfg.endpoints.notes, { notes: text, send: !!send }, keepalive ? { keepalive: true } : {});
            if (!res.ok) throw new Error(String(res.status));
            if (send) notes.unsent = false;
            notesStatus(`Enregistré à ${clockText()}`);
        } catch (e) {
            notes.dirty = true;
            notesStatus('Pas enregistré : nouvelle tentative dans un instant.');
            notes.timer = setTimeout(() => saveNotes(send), 5000);
        }
    }

    /* ---------- Échanges avec le serveur ---------- */

    function kick(soon) {
        state.busyUntil = Date.now() + 6000;
        if (state.syncing) return;
        clearTimeout(state.timer);
        state.timer = setTimeout(sync, soon ? 80 : 30);
    }

    function schedule() {
        clearTimeout(state.timer);
        if (!['waiting', 'call'].includes(state.view)) return;
        const busy = state.outbox.length > 0 || Date.now() < state.busyUntil;
        const delay = state.view === 'waiting' ? 2000 : busy ? 400 : (document.hidden ? 2500 : 1500);
        state.timer = setTimeout(sync, delay);
    }

    async function sync() {
        if (state.syncing || !state.me) return;
        state.syncing = true;
        const signals = state.outbox.splice(0, 60);
        try {
            const res = await api(cfg.endpoints.sync, { after: state.after, media: state.media, signals });
            if (res.status === 401 || res.status === 404) return end('gone');
            if (!res.ok) throw new Error(String(res.status));
            const data = await res.json();
            if (state.failures >= 3) toast('Connexion rétablie.');
            state.failures = 0;
            receive(data);
        } catch (e) {
            state.outbox.unshift(...signals);
            if (++state.failures === 3) toast('Connexion instable : nouvelle tentative…');
        } finally {
            state.syncing = false;
            schedule();
        }
    }

    function receive(data) {
        if (data.ended) return end(data.reason === 'ended' ? 'over' : state.view === 'waiting' ? 'refused' : 'removed');
        state.role = data.me.role;
        if (data.me.status === 'admitted' && state.view === 'waiting') enterCall();
        if (state.view !== 'call') return;
        syncPeople(data.participants || []);
        syncWaiting(data.waiting || []);
        const lobby = $('[data-lobby-switch]');
        if (lobby && document.activeElement !== lobby) lobby.checked = !!data.lobby;
        syncCaptions(!!data.captions, data.me.captions);
        window.ZukoOrga?.sync?.(data);
        for (const s of data.signals || []) {
            state.after = Math.max(state.after, s.id);
            if (hooks.signal.has(s.type)) { emitTo(hooks.signal.get(s.type), s); continue; }
            if (s.type === 'chat') { addMessage(s.name, s.payload, false, s.at); continue; }
            if (s.type === 'push') { try { showPush(JSON.parse(s.payload)); } catch (e) { /* illisible */ } continue; }
            if (s.type === 'action') { try { receiveZukoAction(JSON.parse(s.payload)); } catch (e) { /* illisible */ } continue; }
            if (s.type === 'reaction') { if (s.from) showReaction(s.from, s.payload, s.name || 'Quelqu\'un'); continue; }
            if (s.type === 'poll') { try { receivePoll(JSON.parse(s.payload)); } catch (e) { /* illisible */ } continue; }
            if (s.type === 'file') { try { receiveFile(JSON.parse(s.payload)); } catch (e) { /* illisible */ } continue; }
            if (s.type === 'caption') { if (captions.enabled) addCaption(s.name || '…', s.payload); continue; }
            if (s.type === 'lower') {
                if (state.media.hand) {
                    state.media.hand = false;
                    refreshLocalUi();
                    toast('L\'organisateur a baissé votre main.');
                }
                continue;
            }
            if (s.type === 'mute') {
                if (state.media.audio && audioTrack()) {
                    state.media.audio = false;
                    audioTrack().enabled = false;
                    refreshLocalUi();
                    toast('L\'organisateur a coupé votre micro. Réactivez-le quand vous voulez parler.');
                    updateRecognition();
                }
                continue;
            }
            if (!s.from) continue;
            let peer = state.peers.get(s.from);
            if (!peer) {
                state.people.set(s.from, { id: s.from, name: s.name || '…', role: 'guest', media: { audio: true, video: true, screen: false, hand: false } });
                peer = new Peer(s.from);
                state.peers.set(s.from, peer);
            }
            try { peer.handle(JSON.parse(s.payload)); } catch (e) { /* message illisible */ }
            state.busyUntil = Date.now() + 6000;
        }
        emit('sync', data);
    }

    /* ---------- Entrer, quitter ---------- */

    async function join(event) {
        event.preventDefault();
        const name = $('[data-name]').value.trim();
        const error = $('[data-join-error]');
        error.hidden = true;
        if (!name) {
            error.textContent = 'Indiquez votre nom pour que les autres vous reconnaissent.';
            error.hidden = false;
            $('[data-name]').focus();
            return;
        }
        localStorage.setItem('zm-name', name);
        const btn = $('[data-join-button]');
        btn.disabled = true;
        ctx();
        try {
            const res = await api(cfg.endpoints.join, { name, audio_only: state.audioOnly, audio: state.media.audio, video: state.media.video && !!cameraTrack() });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                error.textContent = data.message || (res.status === 419 ? 'La page a expiré : rechargez-la.' : 'Impossible de rejoindre la réunion pour le moment.');
                error.hidden = false;
                return;
            }
            state.me = data.id;
            state.token = data.token;
            state.role = data.role;
            state.after = data.after || 0;
            state.media.video = state.media.video && !!cameraTrack();
            if (data.status === 'waiting') {
                show('waiting');
                schedule();
            } else {
                enterCall();
            }
        } catch (e) {
            error.textContent = 'Connexion impossible. Vérifiez Internet, puis réessayez.';
            error.hidden = false;
        } finally {
            btn.disabled = false;
        }
    }

    function enterCall() {
        show('call');
        state.joinedAt = Date.now();
        meters.get('preview')?.source.disconnect();
        meters.delete('preview');
        localTile = createTile(state.me);
        localTile.classList.add('is-local');
        localTile.querySelector('video').muted = true;
        localTile.querySelector('.zm-tile-net').hidden = true;
        meter('local', state.local, localTile);
        refreshLocalUi();
        renderPeople();
        keepAwake();
        kick();
        loadPoll();
        emit('call');
        if (isOrganizer() && state.people.size === 0) {
            toast('Vous êtes seul pour l\'instant. Invitez les participants.', { label: 'Message d\'invitation', run: openInvite });
        }
    }

    /* hangup : bouton « Quitter » (la réunion se termine tout de suite si c'était le dernier présent) ;
       sans : onglet fermé ou rechargé (fin constatée par le serveur au bout de 2 minutes). */
    function leave(hangup) {
        if (!state.me) return Promise.resolve(null);
        return fetch(cfg.endpoints.leave, {
            method: 'POST', keepalive: true,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Participant': state.me, 'X-Participant-Token': state.token },
            body: JSON.stringify({ hangup: !!hangup }),
        }).catch(() => null);
    }

    /**
     * Fin de la réunion pour ce navigateur. reason : left (bouton « Quitter »), closed (l'organisateur a
     * terminé pour tous, ici), over (terminée par l'organisateur, vu des autres), refused, removed, gone.
     */
    async function end(reason, summary) {
        if (state.view === 'ended') return;
        const organizer = isOrganizer();
        emit('end', reason);
        if (reason !== 'closed') saveNotes(true, true);
        const leaving = reason === 'closed' ? Promise.resolve(null) : leave(reason === 'left');
        clearTimeout(state.timer);
        for (const peer of state.peers.values()) peer.close();
        state.peers.clear();
        state.people.clear();
        stopBlur();
        captions.wanted = false;
        stopRecognition();
        hideConsent();
        stopTracks(state.local);
        stopTracks(state.screen);
        window.ZukoOrga?.end?.(reason, { me: state.me, token: state.token, wasIn: !!state.joinedAt, organizer });
        state.me = null;
        state.wakeLock?.release().catch(() => {});
        const texts = {
            left: organizer ? ['Vous avez quitté la réunion', ''] : ['Merci, la réunion est terminée', 'À bientôt.'],
            closed: ['La réunion est terminée', 'Chacun a été prévenu.'],
            over: ['Merci, la réunion est terminée', 'L\'organisateur a terminé la réunion. À bientôt.'],
            refused: ['Vous n\'avez pas été admis', 'L\'organisateur n\'a pas accepté votre demande de participation.'],
            removed: ['Vous avez été retiré de la réunion', 'L\'organisateur vous a retiré de cette réunion.'],
            gone: ['La réunion est terminée', 'Cette réunion n\'est plus disponible.'],
        }[reason] || ['Vous avez quitté la réunion', ''];
        $('[data-ended-title]').textContent = texts[0];
        $('[data-ended-text]').textContent = texts[1];
        // Revenir : seulement après être parti soi-même, la réunion continue peut-être.
        $('[data-rejoin]').hidden = reason !== 'left';
        show('ended');
        $('[data-ended-title]').focus();

        if (organizer) {
            if (!summary) {
                const res = await leaving;
                summary = res && res.status === 200 ? (await res.json().catch(() => ({}))).summary : null;
            }
            renderSummary(summary);
            window.ZukoOrga?.summary?.(summary);
        }
    }

    /** Écran de fin de l'organisateur : durée et temps passé par chacun. */
    function renderSummary(summary) {
        const box = $('[data-summary]');
        if (!box || !summary) return;
        $('[data-summary-duration]').textContent = `Durée : ${durationText(summary.duration_seconds)}`;
        $('[data-summary-people]').replaceChildren(...(summary.participants || []).map((p) => {
            const li = document.createElement('li');
            const name = document.createElement('span');
            name.textContent = p.name;
            if (isOrganizer(p.role)) {
                const role = document.createElement('small');
                role.textContent = roleLabel(p.role);
                name.append(role);
            }
            const time = document.createElement('span');
            time.className = 'text-white-50';
            time.textContent = durationText(p.seconds);
            li.append(name, time);
            return li;
        }));
        box.hidden = false;
    }

    function durationText(seconds) {
        const s = Math.max(0, Number(seconds) || 0);
        if (s < 60) return 'moins d\'une minute';
        const minutes = Math.round(s / 60);
        if (minutes < 60) return `${minutes} min`;
        return `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`;
    }

    /** « Terminer pour tous » : chacun voit « la réunion est terminée ». */
    async function endForAll() {
        if (!await ask({ title: 'Terminer la réunion pour tous ?', text: 'Tous les participants quittent l\'appel. Vos notes sont enregistrées.', yes: 'Terminer pour tous' })) return;
        await saveNotes(true);
        const res = await api(cfg.endpoints.action, { action: 'end' }).catch(() => null);
        if (!res || !res.ok) return toast('Action impossible : vérifiez votre connexion.');
        const data = await res.json().catch(() => ({}));
        end('closed', data.summary || null);
    }

    async function keepAwake() {
        try { state.wakeLock = await navigator.wakeLock?.request('screen'); } catch (e) { /* refusé */ }
    }

    /* ---------- Message d'invitation ---------- */

    function whenText() {
        if (!cfg.startsAt) return '';
        const d = new Date(cfg.startsAt);
        if (Number.isNaN(d.getTime()) || d.getTime() < Date.now() - 3 * 3600 * 1000) return '';
        const day = new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' }).format(d);
        const hour = new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit' }).format(d).replace(':', ' h ');
        return ` le ${day} à ${hour}`;
    }

    function inviteMessage() {
        const other = window.ZukoOrga?.inviteMessage?.();
        if (other) return other;
        const me = ($('[data-name]').value || '').trim();
        const organizer = isOrganizer();
        const lines = [
            'Bonjour,',
            '',
            organizer
                ? `Je vous invite à la réunion en visio « ${cfg.title} »${whenText()}.`
                : `Vous êtes invité(e) à la réunion en visio « ${cfg.title} »${whenText()}${cfg.hostName ? `, organisée par ${cfg.hostName}` : ''}.`,
            '',
            'Pour la rejoindre, ouvrez ce lien :',
            cfg.url,
            '',
            'Rien à installer : le lien s\'ouvre dans votre navigateur (Chrome, Safari, Edge ou Firefox), sur ordinateur, tablette ou téléphone. Pensez à autoriser le micro et la caméra.',
        ];
        window.ZukoOrga?.inviteExtra?.(lines);
        if (me) lines.push('', 'À tout à l\'heure,', me);
        return lines.join('\n');
    }

    function refreshInviteLinks() {
        const text = $('[data-invite-text]').value;
        const subject = `Invitation : ${cfg.title}`;
        $('[data-invite-whatsapp]').href = `https://wa.me/?text=${encodeURIComponent(text)}`;
        // « sms:?&body= » fonctionne sur Android comme sur iPhone.
        $('[data-invite-sms]').href = `sms:?&body=${encodeURIComponent(text)}`;
        $('[data-invite-mail]').href = `mailto:?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(text)}`;
    }

    function openInvite() {
        const area = $('[data-invite-text]');
        // Le texte modifié reste tant que la page est ouverte.
        if (!area.dataset.edited) area.value = inviteMessage();
        refreshInviteLinks();
        closeInvite = openDialog($('[data-invite]'), { focus: $('[data-invite-copy]'), onClose: () => { closeInvite = null; } });
    }
    let closeInvite = null;

    async function copyInvite(what) {
        const area = $('[data-invite-text]');
        const ok = await copyText(what === 'link' ? cfg.url : area.value);
        if (ok) {
            toast(what === 'link' ? 'Lien copié.' : 'Message copié : collez-le dans un e-mail, un SMS ou WhatsApp.');
        } else {
            // Copie refusée par le navigateur : le texte est sélectionné, il suffit de le copier.
            area.focus();
            area.select();
            toast('Copie automatique impossible : le texte est sélectionné, copiez-le (appui long ou Ctrl+C).');
        }
    }

    /* ---------- Modules à part (tableau blanc, enregistrement) : petite API window.ZukoMeet ---------- */

    const hooks = { signal: new Map(), sync: [], call: [], end: [] };
    function emitTo(fn, ...args) { try { fn(...args); } catch (e) { console.warn('ZUKO Meet : module', e); } }
    function emit(kind, ...args) { hooks[kind].forEach((fn) => emitTo(fn, ...args)); }
    window.ZukoMeet = {
        cfg, toast, ask, openDialog, announce, ping, api,
        isOrganizer: () => isOrganizer(),
        me: () => state.me,
        view: () => state.view,
        myName: () => $('[data-name]').value.trim(),
        headers: () => participantHeaders(),
        /** Message à tous par les échanges réguliers (vérifié par le serveur selon son type). */
        send(type, payload) { state.outbox.push({ to: null, type, payload }); kick(); },
        localAudio: () => audioTrack(),
        localScreen: () => state.screen,
        grid: () => grid,
        onSignal(type, fn) { hooks.signal.set(type, fn); },
        onSync(fn) { hooks.sync.push(fn); },
        onCall(fn) { hooks.call.push(fn); },
        onEnd(fn) { hooks.end.push(fn); },
    };

    /* ---------- Accroches de zukomeet-appel.js (chargé avant ce fichier) ---------- */

    /** Appelle une fonction de zukomeet-appel.js si elle existe ; une erreur là-bas n'arrête jamais la réunion. */
    function hook(name, ...args) {
        try { return window.ZukoAppel?.[name]?.(...args); } catch (e) { console.warn('ZUKO Meet : accroche', name, e); return undefined; }
    }

    hook('init', {
        cfg, state, grid, toast, ask, openDialog, announce, ping, toggle, openPanel, closePanel, startPreview, applyQuality, localView, cameraTrack,
        setEffect: (on) => { setBlurPref(on); applyBlur(); },
        restartEffect: () => { stopBlur(); sendVideoToAll(); applyBlur(); },
    });

    /* ---------- Branchements ---------- */

    $('[data-join-form]').addEventListener('submit', join);
    $$('[data-toggle]').forEach((btn) => btn.addEventListener('click', () => toggle(btn.dataset.toggle)));
    $('[data-audio-only]').addEventListener('change', async (e) => {
        state.audioOnly = e.target.checked;
        state.media.video = !state.audioOnly;
        $$('.zm-prejoin [data-toggle="video"]').forEach((b) => { b.hidden = state.audioOnly; });
        await startPreview();
    });
    $$('[data-device]').forEach((select) => select.addEventListener('change', async () => {
        state.devices[select.dataset.device] = select.value;
        localStorage.setItem(select.dataset.device === 'audioinput' ? 'zm-mic' : 'zm-cam', select.value);
        await startPreview();
    }));
    $('[data-name]').addEventListener('input', () => updateLocalTile());
    $$('[data-blur]').forEach((b) => b.addEventListener('click', toggleBlur));
    $$('[data-blur-switch]').forEach((input) => input.addEventListener('change', () => { if (input.checked !== state.effects.blur) toggleBlur(); }));
    $$('[data-noise]').forEach((input) => input.addEventListener('change', () => setNoise(input.checked)));
    $$('[data-open-settings]').forEach((b) => b.addEventListener('click', () => openPanel('settings')));
    $$('[data-react]').forEach((b) => b.addEventListener('click', () => react(b.dataset.react)));
    $('[data-captions-toggle]').addEventListener('click', () => setCaptionsShown(!captions.show));
    $('[data-captions-show]').addEventListener('change', (e) => setCaptionsShown(e.target.checked));
    $('[data-captions-switch]')?.addEventListener('change', (e) => {
        hostAction('captions', null, e.target.checked);
        toast(e.target.checked ? 'Sous-titres activés : chaque participant donne d\'abord son accord.' : 'Sous-titres désactivés.');
    });
    $('[data-consent-yes]').addEventListener('click', () => answerConsent(true));
    $('[data-consent-no]').addEventListener('click', () => answerConsent(false));
    $('[data-consent-change]').addEventListener('click', () => (captions.consent === true ? answerConsent(false) : askConsent()));
    $('[data-consent]').addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { e.preventDefault(); hideConsent(); }
        if (e.key === 'Tab') {
            const items = [$('[data-consent-yes]'), $('[data-consent-no]')];
            const i = items.indexOf(document.activeElement);
            e.preventDefault();
            items[(i + (e.shiftKey ? items.length - 1 : 1)) % items.length].focus();
        }
    });
    $('[data-file-pick]')?.addEventListener('click', () => $('[data-file-input]').click());
    $('[data-file-input]')?.addEventListener('change', (e) => { uploadFile(e.target.files[0]); e.target.value = ''; });
    // Glisser-déposer un fichier sur le panneau « Fichiers ».
    const filesPanel = $('[data-panel-body="files"]');
    filesPanel?.addEventListener('dragover', (e) => { e.preventDefault(); });
    filesPanel?.addEventListener('drop', (e) => { e.preventDefault(); uploadFile(e.dataTransfer.files[0]); });
    if ($('[data-poll-form]')) {
        $('[data-poll-form]').addEventListener('submit', createPoll);
        $('[data-poll-add]').addEventListener('click', () => pollOptionInput().focus());
        pollOptionInput();
        pollOptionInput();
    }
    $$('[data-leave]').forEach((b) => b.addEventListener('click', () => end('left')));
    $('[data-rejoin]').addEventListener('click', () => location.reload());
    $('[data-end-all]')?.addEventListener('click', endForAll);
    $$('[data-open-panel]').forEach((b) => b.addEventListener('click', () => openPanel(b.dataset.openPanel)));
    $('[data-panel-close]').addEventListener('click', closePanel);
    $('[data-notes]')?.addEventListener('input', notesChanged);
    $('[data-invite-open]').addEventListener('click', openInvite);
    $('[data-invite-text]').addEventListener('input', (e) => { e.target.dataset.edited = '1'; refreshInviteLinks(); });
    $('[data-invite-copy]').addEventListener('click', () => copyInvite('message'));
    $('[data-invite-link]').addEventListener('click', () => copyInvite('link'));
    $('[data-invite-reset]').addEventListener('click', () => {
        const area = $('[data-invite-text]');
        delete area.dataset.edited;
        area.value = inviteMessage();
        refreshInviteLinks();
    });
    $('[data-invite-close]').addEventListener('click', () => closeInvite?.());
    if (navigator.share) {
        const share = $('[data-invite-share]');
        share.hidden = false;
        share.addEventListener('click', () => navigator.share({ title: `Invitation : ${cfg.title}`, text: $('[data-invite-text]').value }).catch(() => {}));
    }

    /* Plein écran : la présentation (ou la tuile en grand) si elle existe, sinon toute la réunion.
       iPhone : seule une vidéo peut passer en plein écran (lecteur du système). */
    function fullscreenTarget() {
        const tiles = $$('.zm-tile', grid);
        return tiles.find((t) => t.classList.contains('is-pinned')) || tiles.find((t) => t.classList.contains('is-screen')) || null;
    }
    const canFullscreen = !!document.fullscreenEnabled || !!document.webkitFullscreenEnabled;
    const fsButton = $('[data-fullscreen]');
    if (!canFullscreen && !('webkitEnterFullscreen' in document.createElement('video'))) fsButton.closest('li').hidden = true;
    fsButton.addEventListener('click', () => {
        const current = document.fullscreenElement || document.webkitFullscreenElement;
        if (current) {
            (document.exitFullscreen || document.webkitExitFullscreen)?.call(document)?.catch?.(() => {});
            return;
        }
        const tile = fullscreenTarget();
        if (!canFullscreen) {
            // iPhone : la vidéo en grand passe en plein écran dans le lecteur du système.
            const video = (tile || $('.zm-tile', grid))?.querySelector('video');
            if (video?.webkitEnterFullscreen) { try { video.webkitEnterFullscreen(); } catch (e) { toast('Plein écran indisponible sur cet appareil.'); } }
            return;
        }
        const el = tile || app;
        const req = el.requestFullscreen || el.webkitRequestFullscreen;
        Promise.resolve(req?.call(el)).catch(() => toast('Plein écran indisponible sur cet appareil.'));
    });
    // Libellé du menu à jour ; en sortant du plein écran, la présentation revient à sa taille.
    document.addEventListener('fullscreenchange', () => {
        const on = !!document.fullscreenElement;
        fsButton.lastChild.textContent = on ? 'Quitter le plein écran' : 'Plein écran';
        fsButton.querySelector('i').className = `fa-solid ${on ? 'fa-compress' : 'fa-expand'} me-2`;
        if (!on) $$('.zm-tile', grid).forEach(resetZoom);
    });
    $('[data-toggle-layout]').addEventListener('click', () => {
        const others = [...state.peers.keys()];
        pin(state.pinned ? null : (others[0] || null), true);
    });
    $('[data-chat-form]').addEventListener('submit', (e) => {
        e.preventDefault();
        const input = $('[data-chat-input]');
        const text = input.value.trim();
        if (!text) return;
        state.outbox.push({ to: null, type: 'chat', payload: text });
        addMessage('', text, true);
        input.value = '';
        kick(true);
    });
    if (cfg.isHost) renderActions(cfg.actions || []);
    $('[data-banner-close]')?.addEventListener('click', () => { $('[data-banner]').hidden = true; });
    $('[data-push-open]').addEventListener('click', () => setTimeout(hidePush, 300));
    $('[data-push-close]').addEventListener('click', hidePush);
    $('[data-push]').addEventListener('keydown', (e) => {
        if (e.key === 'Escape') hidePush();
        // Le focus reste dans la fenêtre : « Ouvrir » ↔ « Plus tard ».
        if (e.key === 'Tab') {
            const items = [$('[data-push-open]'), $('[data-push-close]')];
            const i = items.indexOf(document.activeElement);
            e.preventDefault();
            items[(i + (e.shiftKey ? items.length - 1 : 1)) % items.length].focus();
        }
    });
    $('[data-lobby-switch]')?.addEventListener('change', (e) => {
        hostAction('lobby', null, e.target.checked);
        toast(e.target.checked ? 'Salle d\'attente activée : vous ferez entrer chaque invité.' : 'Salle d\'attente désactivée : les invités entrent directement.');
    });
    document.addEventListener('keydown', (e) => {
        if (state.view !== 'call' || !(e.ctrlKey || e.metaKey)) return;
        if (e.key === 'd') { e.preventDefault(); toggle('audio'); }
        if (e.key === 'e') { e.preventDefault(); toggle('video'); }
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && state.view === 'call') { keepAwake(); kick(); }
    });
    window.addEventListener('pagehide', () => { saveNotes(true, true); leave(false); });
    navigator.mediaDevices?.addEventListener?.('devicechange', () => { if (state.view === 'prejoin') fillDevices(); });

    setInterval(() => {
        const clock = $('[data-clock]');
        if (clock) clock.textContent = new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
    }, 1000);

    if (!$('[data-name]').value) $('[data-name]').value = localStorage.getItem('zm-name') || '';
    const present = cfg.present || [];
    $('[data-present-hint]').textContent = present.length === 0 ? 'Personne n\'est encore là.'
        : present.length === 1 ? `${present[0]} est déjà là.`
            : `${present.slice(0, -1).join(', ')} et ${present[present.length - 1]} sont déjà là.`;
    if (!window.RTCPeerConnection) {
        const error = $('[data-join-error]');
        error.textContent = 'Ce navigateur ne permet pas les appels vidéo. Utilisez Chrome, Edge, Firefox ou Safari récents.';
        error.hidden = false;
        $('[data-join-button]').disabled = true;
    }
    // Fonctions de l'organisatrice (zukomeet-orga.js) : outils de la salle partagés.
    // (même objet que celui du tableau blanc et de l'enregistrement : on le complète, sans le remplacer.)
    Object.assign(window.ZukoMeet, { state, kick, isOrganizer });
    refreshLocalUi();
    startPreview();
})();
