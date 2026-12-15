/*
 * ZUKO Meet : outils communs à la salle et à la page « Tester mon matériel ».
 *
 * 1. Haut-parleur : son de test court fabriqué dans le navigateur (WebAudio, aucun fichier),
 *    joué sur la sortie choisie ; choix de la sortie (setSinkId) quand le navigateur le permet,
 *    gardé dans ce navigateur (clé « zm-speaker ») et appliqué aux vidéos des participants.
 * 2. Caméra ou micro refusés : fenêtre d'aide adaptée au navigateur et à l'appareil
 *    (où toucher pour autoriser), puis « Réessayer ».
 *
 * Rien n'est envoyé au serveur.
 * Usage : ZukoMateriel.bindSpeakers(), ZukoMateriel.playTest(), ZukoMateriel.applyOutput(video),
 *         ZukoMateriel.permissionHelp({ error, retry }), ZukoMateriel.isPermissionError(error).
 */
(() => {
    'use strict';

    const KEY = 'zm-speaker';
    const canChooseOutput = typeof HTMLMediaElement !== 'undefined' && 'setSinkId' in HTMLMediaElement.prototype;

    function store(key, value) {
        try {
            if (value) localStorage.setItem(key, value); else localStorage.removeItem(key);
        } catch (e) { /* stockage refusé (navigation privée) */ }
    }

    function outputId() {
        try { return localStorage.getItem(KEY) || ''; } catch (e) { return ''; }
    }

    /* ---------- Son de test ---------- */

    const RATE = 44100;
    const NOTES = [523.25, 659.25, 783.99]; // do, mi, sol
    const LENGTH = 1.15; // secondes

    /** Trois notes douces, calculées sans WebAudio (navigateurs très anciens). */
    function synthesize() {
        const out = new Float32Array(Math.ceil(RATE * LENGTH));
        NOTES.forEach((freq, n) => {
            const start = Math.round(n * 0.28 * RATE);
            const len = Math.round(0.5 * RATE);
            for (let i = 0; i < len && start + i < out.length; i++) {
                const t = i / RATE;
                const env = t < 0.03 ? t / 0.03 : Math.exp(-(t - 0.03) * 9);
                out[start + i] += Math.sin(2 * Math.PI * freq * t) * env * 0.25;
            }
        });
        return out;
    }

    /** Les mêmes trois notes rendues par WebAudio (OfflineAudioContext). */
    function render() {
        const Offline = window.OfflineAudioContext || window.webkitOfflineAudioContext;
        if (!Offline) return Promise.resolve(synthesize());
        return new Promise((resolve) => {
            let c;
            try {
                c = new Offline(1, Math.ceil(RATE * LENGTH), RATE);
            } catch (e) {
                resolve(synthesize());
                return;
            }
            NOTES.forEach((freq, i) => {
                const o = c.createOscillator();
                const g = c.createGain();
                const start = i * 0.28;
                o.type = 'sine';
                o.frequency.value = freq;
                g.gain.setValueAtTime(0.0001, start);
                g.gain.exponentialRampToValueAtTime(0.25, start + 0.03);
                g.gain.exponentialRampToValueAtTime(0.0001, start + 0.5);
                o.connect(g);
                g.connect(c.destination);
                o.start(start);
                o.stop(start + 0.55);
            });
            const done = (buffer) => resolve(buffer ? buffer.getChannelData(0) : synthesize());
            c.oncomplete = (e) => done(e.renderedBuffer);
            try {
                const p = c.startRendering();
                if (p && typeof p.then === 'function') p.then(done, () => resolve(synthesize()));
            } catch (e) {
                resolve(synthesize());
            }
        });
    }

    /** Fichier WAV (16 bits, mono) en mémoire : peut être joué sur la sortie audio choisie. */
    function wav(samples) {
        const buffer = new ArrayBuffer(44 + samples.length * 2);
        const v = new DataView(buffer);
        const text = (offset, s) => { for (let i = 0; i < s.length; i++) v.setUint8(offset + i, s.charCodeAt(i)); };
        text(0, 'RIFF');
        v.setUint32(4, 36 + samples.length * 2, true);
        text(8, 'WAVE');
        text(12, 'fmt ');
        v.setUint32(16, 16, true);
        v.setUint16(20, 1, true);
        v.setUint16(22, 1, true);
        v.setUint32(24, RATE, true);
        v.setUint32(28, RATE * 2, true);
        v.setUint16(32, 2, true);
        v.setUint16(34, 16, true);
        text(36, 'data');
        v.setUint32(40, samples.length * 2, true);
        for (let i = 0; i < samples.length; i++) {
            const s = Math.max(-1, Math.min(1, samples[i]));
            v.setInt16(44 + i * 2, s < 0 ? s * 0x8000 : s * 0x7fff, true);
        }
        return URL.createObjectURL(new Blob([buffer], { type: 'audio/wav' }));
    }

    // Préparé tout de suite : au clic, le son part sans attendre (Safari exige un geste récent).
    let chime = null;
    const chimeReady = render().then((samples) => { chime = wav(samples); return chime; }).catch(() => null);

    /** Joue le son de test sur la sortie choisie (ou celle par défaut). */
    async function playTest(sinkId = outputId()) {
        const url = chime || await chimeReady;
        if (!url) throw new Error('Son indisponible');
        const audio = new Audio(url);
        if (sinkId && canChooseOutput) {
            try { await audio.setSinkId(sinkId); } catch (e) { /* sortie débranchée : celle par défaut */ }
        }
        await audio.play();
    }

    /* ---------- Choix de la sortie audio ---------- */

    async function outputs() {
        if (!canChooseOutput || !navigator.mediaDevices?.enumerateDevices) return [];
        try {
            return (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'audiooutput' && d.deviceId);
        } catch (e) {
            return [];
        }
    }

    /** Remplit les listes [data-speaker] ; masque leur bloc [data-speaker-wrap] s'il n'y a rien à choisir. */
    async function fillOutputs(root = document) {
        const selects = Array.from(root.querySelectorAll('[data-speaker]'));
        if (!selects.length) return;
        const list = await outputs();
        const saved = outputId();
        const known = list.some((d) => d.deviceId === saved);
        for (const select of selects) {
            const wrap = select.closest('[data-speaker-wrap]') || select;
            wrap.hidden = list.length < 2;
            select.replaceChildren(...list.map((d, i) => {
                const o = new Option(d.label || `Haut-parleur ${i + 1}`, d.deviceId);
                o.selected = known ? d.deviceId === saved : d.deviceId === 'default' || i === 0;
                return o;
            }));
        }
    }

    /** Applique la sortie choisie à une vidéo ou un son (participants de la réunion). */
    function applyOutput(el) {
        if (!canChooseOutput || !el || typeof el.setSinkId !== 'function') return;
        const id = outputId();
        if ((el.sinkId || '') === id) return;
        el.setSinkId(id).catch(() => { /* sortie débranchée : on garde l'actuelle */ });
    }

    /**
     * Branche les listes [data-speaker] et les boutons [data-speaker-test] de la page.
     * onChange(id) : appelé quand la sortie change ; onPlayed(ok) : après le son de test.
     */
    function bindSpeakers({ onChange, onPlayed } = {}) {
        document.querySelectorAll('[data-speaker]').forEach((select) => select.addEventListener('change', () => {
            store(KEY, select.value);
            document.querySelectorAll('[data-speaker]').forEach((other) => { if (other !== select) other.value = select.value; });
            onChange?.(select.value);
        }));
        document.querySelectorAll('[data-speaker-test]').forEach((btn) => btn.addEventListener('click', async () => {
            btn.disabled = true;
            let ok = true;
            try { await playTest(); } catch (e) { ok = false; }
            setTimeout(() => { btn.disabled = false; }, 900);
            onPlayed?.(ok, btn);
        }));
        fillOutputs();
        navigator.mediaDevices?.addEventListener?.('devicechange', () => fillOutputs());
    }

    /* ---------- Caméra ou micro refusés : aide selon le navigateur ---------- */

    function isPermissionError(e) {
        return !window.isSecureContext || !!(e && ['NotAllowedError', 'SecurityError', 'PermissionDeniedError', 'NotReadableError', 'TrackStartError'].includes(e.name));
    }

    function platform() {
        const ua = navigator.userAgent || '';
        const ios = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
        const android = /Android/.test(ua);
        const firefox = /Firefox|FxiOS/.test(ua);
        const edge = /Edg(e|A|iOS)?\//.test(ua);
        const chrome = /Chrome|CriOS|Chromium/.test(ua) && !edge;
        const safari = /Safari/.test(ua) && !chrome && !edge && !firefox && !/CriOS|FxiOS|EdgiOS/.test(ua);
        const mac = /Macintosh/.test(ua) && !ios;
        const windows = /Windows/.test(ua);
        return { ios, android, firefox, edge, chrome, safari, mac, windows };
    }

    /** Étapes à suivre pour autoriser la caméra et le micro, selon l'appareil. */
    function steps(kind) {
        const p = platform();
        const host = location.host;
        if (kind === 'insecure') {
            return {
                title: 'Connexion non sécurisée',
                intro: 'Les navigateurs ne donnent la caméra et le micro qu\'aux pages sécurisées (adresse en https).',
                steps: ['Ouvrez le lien de la réunion tel qu\'il vous a été envoyé (son adresse commence par « https »).'],
                system: '',
            };
        }
        if (kind === 'busy') {
            return {
                title: 'Caméra ou micro déjà utilisés',
                intro: 'Une autre application garde la caméra ou le micro.',
                steps: [
                    'Fermez les autres applications d\'appel (Teams, Zoom, WhatsApp, Skype…) et les autres onglets de visio.',
                    'Si vous utilisez un casque ou une caméra externe, débranchez-le puis rebranchez-le.',
                    'Touchez « Réessayer ».',
                ],
                system: '',
            };
        }
        let list;
        let system = '';
        if (p.ios && p.safari) {
            list = [
                'Touchez « aA » (ou l\'icône de réglages) à gauche de l\'adresse, en haut ou en bas de l\'écran.',
                'Touchez « Réglages du site web ».',
                'Pour « Caméra » et « Micro », choisissez « Autoriser ».',
                'Revenez ici et touchez « Réessayer ».',
            ];
            system = `Toujours bloqué ? Ouvrez l'app Réglages, puis Apps › Safari › Caméra et Micro : choisissez « Demander » ou « Autoriser ».`;
        } else if (p.ios) {
            const app = p.firefox ? 'Firefox' : p.edge ? 'Edge' : 'Chrome';
            list = [
                `Ouvrez l'app Réglages de l'iPhone ou de l'iPad, puis Apps › ${app}.`,
                'Activez « Caméra » et « Micro ».',
                `Revenez dans ${app} et touchez « Réessayer ».`,
            ];
        } else if (p.android && p.firefox) {
            list = [
                'Touchez le cadenas à gauche de l\'adresse.',
                'Pour la caméra et le micro, choisissez « Autorisé ».',
                'Touchez « Réessayer ».',
            ];
            system = 'Toujours bloqué ? Paramètres du téléphone › Applications › Firefox › Autorisations : autorisez la caméra et le micro.';
        } else if (p.android) {
            const app = p.edge ? 'Edge' : /SamsungBrowser/.test(navigator.userAgent) ? 'Samsung Internet' : 'Chrome';
            list = [
                'Touchez l\'icône à gauche de l\'adresse (réglages ou cadenas).',
                'Touchez « Autorisations », puis activez « Caméra » et « Micro ».',
                'Touchez « Réessayer ».',
            ];
            system = `Toujours bloqué ? Paramètres du téléphone › Applications › ${app} › Autorisations : autorisez l'appareil photo et le micro.`;
        } else if (p.firefox) {
            list = [
                'Cliquez sur l\'icône de caméra ou de micro barrée, à gauche de l\'adresse.',
                'Cliquez sur la croix à côté de « Bloqué temporairement » (ou « Bloqué »).',
                'Cliquez sur « Réessayer », puis sur « Autoriser » quand Firefox le demande.',
            ];
        } else if (p.safari && p.mac) {
            list = [
                `Dans le menu Safari (en haut à gauche), choisissez « Réglages pour ${host} ».`,
                'Pour « Caméra » et « Micro », choisissez « Autoriser ».',
                'Cliquez sur « Réessayer ».',
            ];
        } else {
            const app = p.edge ? 'Edge' : 'Chrome';
            list = [
                'Cliquez sur l\'icône à gauche de l\'adresse (réglages du site ou cadenas), ou sur la caméra barrée à droite de l\'adresse.',
                'Activez « Caméra » et « Micro » (ou choisissez « Autoriser »).',
                `Cliquez sur « Réessayer ». Si rien ne change, rechargez la page.`,
            ];
            system = p.windows ? `Toujours bloqué ? Paramètres de Windows › Confidentialité et sécurité › Caméra, puis Microphone : autorisez l'accès, y compris « aux applications de bureau » (${app}).` : '';
        }
        if (p.mac && !p.ios && !system) {
            system = 'Toujours bloqué ? Réglages Système › Confidentialité et sécurité › Caméra, puis Micro : cochez votre navigateur, puis relancez-le.';
        }
        return {
            title: 'Autoriser la caméra et le micro',
            intro: 'Votre navigateur a bloqué l\'accès. Voici où l\'autoriser :',
            steps: list,
            system,
        };
    }

    let helpBox = null;
    let closeHelp = null;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    /** Fenêtre d'aide (modèle .zm-push des fenêtres ZUKO) : Échap ou clic à côté la ferment. */
    function permissionHelp({ error, retry } = {}) {
        closeHelp?.();
        const kind = !window.isSecureContext ? 'insecure' : error && ['NotReadableError', 'TrackStartError'].includes(error.name) ? 'busy' : 'denied';
        const help = steps(kind);
        if (!helpBox) {
            helpBox = el('div', 'zm-push');
            helpBox.dataset.permissionHelp = '';
            helpBox.setAttribute('role', 'dialog');
            helpBox.setAttribute('aria-modal', 'true');
            helpBox.setAttribute('aria-labelledby', 'zm-help-title');
            helpBox.hidden = true;
            // Dans la salle : à l'intérieur de l'application (visible aussi en plein écran).
            (document.getElementById('zm-app') || document.body).append(helpBox);
        }
        const card = el('div', 'zm-push-card zm-help-card');
        const head = el('div', 'd-flex justify-content-between align-items-start gap-2 mb-2');
        const title = el('h2', 'h4 mb-0');
        title.id = 'zm-help-title';
        const icon = el('i', `fa-solid ${kind === 'busy' ? 'fa-plug-circle-exclamation' : kind === 'insecure' ? 'fa-lock-open' : 'fa-video-slash'} me-2`);
        icon.setAttribute('aria-hidden', 'true');
        title.append(icon, document.createTextNode(help.title));
        const x = el('button', 'zm-banner-close');
        x.type = 'button';
        x.title = 'Fermer';
        x.setAttribute('aria-label', 'Fermer');
        x.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
        head.append(title, x);
        const ol = el('ol', 'zm-help-steps');
        help.steps.forEach((s) => ol.append(el('li', '', s)));
        card.append(head, el('p', 'mb-2', help.intro), ol);
        if (help.system) card.append(el('p', 'small text-secondary mb-3', help.system));
        const actions = el('div', 'd-flex gap-2 justify-content-end flex-wrap');
        const reload = el('button', 'btn btn-outline-secondary', 'Recharger la page');
        reload.type = 'button';
        reload.addEventListener('click', () => location.reload());
        actions.append(reload);
        let again = null;
        if (retry && kind !== 'insecure') {
            again = el('button', 'btn btn-zm', 'Réessayer');
            again.type = 'button';
            again.addEventListener('click', () => { closeHelp?.(); retry(); });
            actions.append(again);
        }
        card.append(actions);
        helpBox.replaceChildren(card);

        const back = document.activeElement;
        helpBox.hidden = false;
        const onKey = (e) => {
            if (e.key === 'Escape') { e.preventDefault(); closeHelp?.(); return; }
            if (e.key !== 'Tab') return;
            const items = [...helpBox.querySelectorAll('button')].filter((b) => !b.disabled && b.offsetParent !== null);
            const first = items[0];
            const last = items[items.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        };
        const onBackdrop = (e) => { if (e.target === helpBox) closeHelp?.(); };
        const watchers = [];
        closeHelp = () => {
            helpBox.hidden = true;
            helpBox.removeEventListener('keydown', onKey);
            helpBox.removeEventListener('click', onBackdrop);
            watchers.forEach((w) => { w.onchange = null; });
            closeHelp = null;
            back?.focus?.();
        };
        x.addEventListener('click', () => closeHelp?.());
        helpBox.addEventListener('keydown', onKey);
        helpBox.addEventListener('click', onBackdrop);
        (again || reload).focus();

        // Autorisation donnée pendant que la fenêtre est ouverte : on réessaie tout seul.
        if (retry && kind === 'denied' && navigator.permissions?.query) {
            ['camera', 'microphone'].forEach((name) => {
                navigator.permissions.query({ name }).then((status) => {
                    if (!closeHelp) return;
                    watchers.push(status);
                    status.onchange = () => {
                        if (status.state === 'granted' && closeHelp) { closeHelp(); retry(); }
                    };
                }).catch(() => { /* permission inconnue de ce navigateur */ });
            });
        }
        return closeHelp;
    }

    window.ZukoMateriel = { canChooseOutput, outputId, playTest, fillOutputs, applyOutput, bindSpeakers, isPermissionError, permissionHelp, platform };
})();
