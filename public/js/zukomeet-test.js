/*
 * ZUKO Meet : page « Tester mon matériel » (caméra, micro, haut-parleur, connexion).
 * Rien n'est enregistré : l'image et le son restent dans le navigateur.
 * Connexion : petit aller-retour avec le serveur, puis recherche des chemins possibles
 * vers les autres participants (candidats ICE) : « srflx » = connexion directe par Internet,
 * « relay » = relais TURN disponible (réseaux d'entreprise stricts).
 */
(() => {
    'use strict';

    const cfg = JSON.parse(document.getElementById('zm-test-config').textContent);
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

    const state = { stream: null, audioCtx: null, analyser: null, source: null, heardLevel: false, results: {} };

    const ICONS = {
        wait: 'fa-solid fa-circle-notch fa-spin text-secondary',
        ok: 'fa-solid fa-circle-check text-success',
        warn: 'fa-solid fa-triangle-exclamation text-warning',
        bad: 'fa-solid fa-circle-xmark text-danger',
    };

    /** Met à jour l'icône et le texte d'un bloc (ou d'une ligne de la connexion). */
    function setStatus(el, level, text) {
        const icon = $('[data-state-icon]', el);
        icon.replaceChildren();
        const i = document.createElement('i');
        i.className = ICONS[level];
        i.setAttribute('aria-hidden', 'true');
        icon.append(i);
        if (text !== undefined) $('[data-text]', el).textContent = text;
        el.dataset.level = level;
    }

    function record(key, level) {
        state.results[key] = level;
        renderSummary();
    }

    function renderSummary() {
        const keys = ['camera', 'mic', 'speaker', 'network'];
        if (keys.some((k) => !state.results[k] || state.results[k] === 'wait')) return;
        const box = $('[data-summary]');
        const bad = keys.filter((k) => state.results[k] === 'bad');
        const warn = keys.filter((k) => state.results[k] === 'warn');
        box.className = 'alert ' + (bad.length ? 'alert-danger' : warn.length ? 'alert-warning' : 'alert-success');
        box.textContent = bad.length ? 'Un point bloque : regardez les conseils en rouge ci-dessous.'
            : warn.length ? 'Vous pouvez participer. Un point mérite un coup d\'œil ci-dessous.'
                : 'Tout est prêt : vous pouvez participer à vos réunions.';
        box.hidden = false;
    }

    function mediaError(e) {
        if (!window.isSecureContext) return 'La caméra et le micro demandent une connexion sécurisée (https).';
        if (e && (e.name === 'NotAllowedError' || e.name === 'SecurityError')) return 'Accès refusé. Autorisez la caméra et le micro dans la barre d\'adresse (icône cadenas), puis rechargez la page.';
        if (e && e.name === 'NotReadableError') return 'Déjà utilisé par une autre application (Teams, Zoom…). Fermez-la, puis rechargez la page.';
        return null;
    }

    /* ---------- Caméra et micro ---------- */

    async function startDevices() {
        const camera = $('[data-check="camera"]');
        const mic = $('[data-check="mic"]');
        setStatus(camera, 'wait');
        setStatus(mic, 'wait');
        state.stream?.getTracks().forEach((t) => t.stop());
        state.stream = null;

        if (!navigator.mediaDevices?.getUserMedia) {
            const text = mediaError(null) || 'Ce navigateur ne permet pas les appels vidéo. Utilisez Chrome, Edge, Firefox ou Safari récents.';
            setStatus(camera, 'bad', text);
            setStatus(mic, 'bad', text);
            record('camera', 'bad');
            record('mic', 'bad');
            return;
        }

        const camId = $('[data-device="videoinput"]').value;
        const micId = $('[data-device="audioinput"]').value;
        const video = { deviceId: camId ? { exact: camId } : undefined, width: { ideal: 1280 }, height: { ideal: 720 } };
        // Même réglage que dans la salle (« Réduire le bruit », gardé dans ce navigateur).
        const noise = localStorage.getItem('zm-noise') !== '0';
        const audio = { deviceId: micId ? { exact: micId } : undefined, echoCancellation: true, noiseSuppression: noise, autoGainControl: noise };
        let error = null;
        for (const constraints of [{ audio, video }, { audio, video: false }, { audio: false, video }]) {
            try {
                state.stream = await navigator.mediaDevices.getUserMedia(constraints);
                break;
            } catch (e) {
                error = e;
                if (e.name === 'NotAllowedError' || e.name === 'SecurityError') break;
            }
        }

        const cam = state.stream?.getVideoTracks()[0];
        const preview = $('[data-camera]');
        preview.srcObject = cam ? state.stream : null;
        $('[data-camera-off]').hidden = !!cam;
        if (cam) {
            setStatus(camera, 'ok', 'Votre caméra fonctionne. Vérifiez que votre visage est bien éclairé.');
            record('camera', 'ok');
        } else {
            setStatus(camera, 'warn', mediaError(error) || 'Aucune caméra trouvée. Vous pourrez participer avec le son seulement.');
            record('camera', 'warn');
        }

        const track = state.stream?.getAudioTracks()[0];
        if (track) {
            setStatus(mic, 'wait', 'Parlez pour vérifier que le son passe.');
            state.heardLevel = false;
            watchMicrophone();
        } else {
            setStatus(mic, 'bad', mediaError(error) || 'Aucun micro trouvé. Branchez un casque ou un micro, puis rechargez la page.');
            record('mic', 'bad');
        }
        showPermissionHelp(!cam || !track ? error : null);
        await fillDevices();
        window.ZukoMateriel?.fillOutputs();
    }

    /** Accès refusé ou matériel occupé : bandeau « Comment autoriser ? » (aide selon le navigateur, puis « Réessayer »). */
    function showPermissionHelp(error) {
        const box = $('[data-permission]');
        const help = window.ZukoMateriel;
        const show = !!help && !!error && help.isPermissionError(error);
        box.hidden = !show;
        if (!show) return;
        $('[data-permission-text]').textContent = mediaError(error) || 'La caméra ou le micro sont bloqués.';
        $('[data-permission-help]').onclick = () => help.permissionHelp({ error, retry: startDevices });
    }

    async function fillDevices() {
        const list = await navigator.mediaDevices.enumerateDevices();
        for (const kind of ['audioinput', 'videoinput']) {
            const select = $(`[data-device="${kind}"]`);
            const track = kind === 'audioinput' ? state.stream?.getAudioTracks()[0] : state.stream?.getVideoTracks()[0];
            const current = track?.getSettings().deviceId || select.value;
            const devices = list.filter((d) => d.kind === kind && d.deviceId);
            select.replaceChildren(...devices.map((d, i) => {
                const o = new Option(d.label || (kind === 'audioinput' ? `Micro ${i + 1}` : `Caméra ${i + 1}`), d.deviceId);
                o.selected = d.deviceId === current;
                return o;
            }));
            select.disabled = devices.length < 2;
        }
    }

    function audioContext() {
        if (!state.audioCtx && window.AudioContext) state.audioCtx = new AudioContext();
        if (state.audioCtx?.state === 'suspended') state.audioCtx.resume().catch(() => {});
        return state.audioCtx;
    }

    function watchMicrophone() {
        const c = audioContext();
        if (!c) return;
        state.source?.disconnect();
        state.source = c.createMediaStreamSource(state.stream);
        state.analyser = c.createAnalyser();
        state.analyser.fftSize = 512;
        state.source.connect(state.analyser);
    }

    /** Vu-mètre : niveau du micro dix fois par seconde. */
    function drawMeter() {
        const meter = $('[data-meter]');
        if (state.analyser) {
            const data = new Uint8Array(state.analyser.fftSize);
            state.analyser.getByteTimeDomainData(data);
            let sum = 0;
            for (const v of data) sum += (v - 128) * (v - 128);
            const level = Math.min(1, Math.sqrt(sum / data.length) / 35);
            $('span', meter).style.transform = `scaleX(${level})`;
            meter.setAttribute('aria-valuenow', String(Math.round(level * 100)));
            if (level > 0.15 && !state.heardLevel) {
                state.heardLevel = true;
                setStatus($('[data-check="mic"]'), 'ok', 'Votre micro fonctionne : on vous entend.');
                record('mic', 'ok');
            }
        }
    }
    setInterval(drawMeter, 100);

    // Le navigateur ne laisse pas jouer de son avant un premier geste : le micro s'écoute dès le premier clic.
    document.addEventListener('pointerdown', () => audioContext(), { once: true });
    document.addEventListener('keydown', () => audioContext(), { once: true });

    /* ---------- Haut-parleur ---------- */

    /** Son de test sur la sortie choisie (zukomeet-materiel.js) ; sinon, mélodie jouée ici sur la sortie par défaut. */
    function playTestSound() {
        const box = $('[data-check="speaker"]');
        if (window.ZukoMateriel) {
            window.ZukoMateriel.playTest().then(() => {
                $('[data-heard]').hidden = false;
                setStatus(box, 'wait', 'Le son vient d\'être joué.');
            }).catch(playMelody);
            return;
        }
        playMelody();
    }

    /** Petite mélodie de trois notes, fabriquée dans le navigateur (aucun fichier à charger). */
    function playMelody() {
        const c = audioContext();
        const box = $('[data-check="speaker"]');
        if (!c) {
            setStatus(box, 'warn', 'Ce navigateur ne permet pas le son de test.');
            record('speaker', 'warn');
            return;
        }
        [523.25, 659.25, 783.99].forEach((freq, i) => {
            const o = c.createOscillator();
            const g = c.createGain();
            const start = c.currentTime + i * 0.28;
            o.type = 'sine';
            o.frequency.value = freq;
            g.gain.setValueAtTime(0.0001, start);
            g.gain.exponentialRampToValueAtTime(0.25, start + 0.03);
            g.gain.exponentialRampToValueAtTime(0.0001, start + 0.5);
            o.connect(g).connect(c.destination);
            o.start(start);
            o.stop(start + 0.55);
        });
        $('[data-heard]').hidden = false;
        setStatus(box, 'wait', 'Le son vient d\'être joué.');
    }

    function answerHeard(yes) {
        const box = $('[data-check="speaker"]');
        $('[data-heard]').hidden = true;
        if (yes) {
            setStatus(box, 'ok', 'Votre haut-parleur fonctionne.');
            record('speaker', 'ok');
        } else {
            setStatus(box, 'bad', 'Montez le volume, vérifiez le casque ou les écouteurs, puis réécoutez.');
            record('speaker', 'bad');
        }
        $('[data-play]').focus();
    }

    /* ---------- Connexion ---------- */

    async function checkServer() {
        const row = $('[data-net="server"]');
        setStatus(row, 'wait', 'Connexion à ZUKO Meet…');
        const started = performance.now();
        try {
            const res = await fetch(cfg.ping, { cache: 'no-store', credentials: 'same-origin' });
            if (!res.ok) throw new Error(String(res.status));
            const ms = Math.round(performance.now() - started);
            setStatus(row, ms < 800 ? 'ok' : 'warn', ms < 800 ? 'Connexion à ZUKO Meet : bonne.' : 'Connexion à ZUKO Meet : lente. L\'image pourra être moins nette.');
            return ms < 800 ? 'ok' : 'warn';
        } catch (e) {
            setStatus(row, 'bad', 'Impossible de joindre ZUKO Meet. Vérifiez votre connexion Internet.');
            return 'bad';
        }
    }

    /** Rassemble les chemins possibles (candidats ICE) pendant 8 secondes au plus. */
    function gatherCandidates() {
        return new Promise((resolve) => {
            const types = new Set();
            let pc;
            try {
                pc = new RTCPeerConnection({ iceServers: cfg.iceServers });
            } catch (e) {
                resolve(null);
                return;
            }
            const done = () => { clearTimeout(timer); try { pc.close(); } catch (e) { /* déjà fermée */ } resolve(types); };
            const timer = setTimeout(done, 8000);
            pc.addEventListener('icecandidate', (e) => {
                if (!e.candidate) { done(); return; }
                const type = e.candidate.type || (/ typ (\w+)/.exec(e.candidate.candidate) || [])[1];
                if (type) types.add(type);
            });
            pc.createDataChannel('test');
            pc.createOffer().then((offer) => pc.setLocalDescription(offer)).catch(done);
        });
    }

    async function checkNetwork() {
        const box = $('[data-check="network"]');
        const again = $('[data-network-again]');
        again.disabled = true;
        setStatus(box, 'wait');
        record('network', 'wait');
        $('[data-summary]').hidden = true;
        const direct = $('[data-net="direct"]');
        const relay = $('[data-net="relay"]');
        setStatus(direct, 'wait', 'Recherche d\'un chemin vers les autres participants…');
        setStatus(relay, 'wait', 'Recherche du relais…');

        const server = await checkServer();
        const types = window.RTCPeerConnection ? await gatherCandidates() : null;

        let directLevel;
        if (types === null) {
            directLevel = 'bad';
            setStatus(direct, 'bad', 'Ce navigateur ne permet pas les appels vidéo. Utilisez Chrome, Edge, Firefox ou Safari récents.');
        } else if (types.has('srflx')) {
            directLevel = 'ok';
            setStatus(direct, 'ok', 'Les appels peuvent passer directement par Internet.');
        } else {
            directLevel = 'warn';
            setStatus(direct, 'warn', 'Votre réseau limite les appels directs.');
        }

        const hasRelay = !!types && types.has('relay');
        if (hasRelay) {
            setStatus(relay, 'ok', 'Relais disponible : vos appels passeront aussi sur les réseaux d\'entreprise.');
        } else if (directLevel === 'ok') {
            setStatus(relay, 'warn', 'Pas de relais : sur certains réseaux d\'entreprise, l\'image pourrait ne pas passer.');
        } else {
            setStatus(relay, 'bad', 'Pas de relais : l\'appel risque de ne pas passer. Essayez un autre réseau (4G, wifi de la maison).');
        }

        const level = server === 'bad' || (directLevel !== 'ok' && !hasRelay) ? 'bad'
            : server === 'warn' || !hasRelay || directLevel !== 'ok' ? 'warn' : 'ok';
        setStatus(box, level);
        record('network', level);
        again.disabled = false;
    }

    /* ---------- Branchements ---------- */

    $$('[data-device]').forEach((select) => select.addEventListener('change', startDevices));
    const noiseSwitch = $('[data-noise]');
    noiseSwitch.checked = localStorage.getItem('zm-noise') !== '0';
    noiseSwitch.addEventListener('change', () => {
        localStorage.setItem('zm-noise', noiseSwitch.checked ? '1' : '0');
        startDevices();
    });
    $('[data-play]').addEventListener('click', playTestSound);
    // Choix de la sortie audio (gardé pour les réunions) : rejoue le son sur la nouvelle sortie.
    window.ZukoMateriel?.bindSpeakers({ onChange: () => { if (!$('[data-heard]').hidden) playTestSound(); } });
    $('[data-heard-yes]').addEventListener('click', () => answerHeard(true));
    $('[data-heard-no]').addEventListener('click', () => answerHeard(false));
    $('[data-network-again]').addEventListener('click', checkNetwork);
    window.addEventListener('pagehide', () => state.stream?.getTracks().forEach((t) => t.stop()));

    setStatus($('[data-check="speaker"]'), 'wait');
    startDevices();
    checkNetwork();
})();
