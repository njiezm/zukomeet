/*
 * ZUKO Meet : enregistrement de la réunion, sur l'ordinateur de l'organisateur seulement.
 *
 * Rien n'est envoyé au serveur : l'image de la réunion est composée sur un canevas (vidéos des tuiles, ou la
 * présentation en grand, ou le tableau blanc s'il est ouvert), le son de tous est mélangé (AudioContext : micro
 * local + flux reçus), MediaRecorder en fait un fichier webm ou mp4 téléchargé à l'arrêt.
 * Transparence : accord demandé avant de commencer ; le serveur garde seulement qui enregistre (bandeau rouge
 * chez tous, nouveaux arrivants compris), remis à zéro à l'arrêt, au départ ou à la fermeture de l'onglet.
 * Arrêt automatique (avec téléchargement) au-delà de 1,5 Go ou de 3 heures.
 */
(() => {
    'use strict';

    const Z = window.ZukoMeet;
    if (!Z) return;
    const cfg = Z.cfg;

    const MAX_BYTES = 1.5 * 1024 * 1024 * 1024;
    const MAX_MS = 3 * 3600 * 1000;
    const W = 1280;
    const H = 720;
    const FPS = 25;
    const TYPES = [
        ['video/webm;codecs=vp8,opus', 'webm'],
        ['video/webm;codecs=vp9,opus', 'webm'],
        ['video/webm', 'webm'],
        ['video/mp4;codecs=avc1.42E01E,mp4a.40.2', 'mp4'],
        ['video/mp4', 'mp4'],
    ];

    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    const supported = !!(window.MediaRecorder && window.HTMLCanvasElement && HTMLCanvasElement.prototype.captureStream && AudioCtx);
    // Ordinateur seulement : souris ou pavé tactile, pas un téléphone ni une tablette (iPad se dit « Macintosh »).
    const desktop = !!window.matchMedia && matchMedia('(pointer: fine)').matches
        && !/Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent)
        && !(/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);

    const rec = {
        active: false,
        stopping: false,
        recorder: null,
        stream: null,
        chunks: [],
        bytes: 0,
        startedAt: 0,
        canvas: null,
        ctx: null,
        audio: null,
        dest: null,
        sources: new Map(),
        stopTicker: null,
        ticks: 0,
        type: null,
        ext: 'webm',
        lastAssert: 0,
        reason: '',
    };
    let shown = null;   // état affiché : { by, participant, since } ou null
    let banner = null;

    const pad = (n) => String(n).padStart(2, '0');

    function clock(ms) {
        const s = Math.max(0, Math.floor(ms / 1000));
        return `${Math.floor(s / 3600)}:${pad(Math.floor((s % 3600) / 60))}:${pad(s % 60)}`;
    }

    function size(bytes) {
        if (bytes >= 1024 ** 3) return `${(bytes / 1024 ** 3).toFixed(2).replace('.', ',')} Go`;
        return `${Math.round(bytes / 1024 / 1024)} Mo`;
    }

    function pickType() {
        for (const [type, ext] of TYPES) {
            try { if (MediaRecorder.isTypeSupported(type)) return [type, ext]; } catch (e) { /* type inconnu */ }
        }
        return null;
    }

    /* ---------- Bandeau « Enregistrement en cours » (tous) ---------- */

    function buildBanner() {
        if (banner) return banner;
        const stage = document.querySelector('.zm-call .zm-stage');
        if (!stage) return null;
        banner = document.createElement('div');
        banner.className = 'zm-rec-banner';
        banner.setAttribute('role', 'status');
        banner.hidden = true;
        banner.innerHTML = '<span class="zm-rec-dot" aria-hidden="true"></span><span class="zm-rec-text" data-rec-text></span>'
            + '<span class="zm-rec-meta" data-rec-meta hidden></span>'
            + '<button type="button" class="btn btn-sm btn-light zm-rec-stop" data-rec-stop hidden><i class="fa-solid fa-stop me-1" aria-hidden="true"></i>Arrêter</button>';
        banner.querySelector('[data-rec-stop]').addEventListener('click', () => stop('manual'));
        stage.before(banner);
        return banner;
    }

    function render() {
        const el = buildBanner();
        if (!el) return;
        const mine = rec.active;
        const on = mine || !!shown;
        el.hidden = !on;
        el.querySelector('[data-rec-text]').textContent = mine ? 'Vous enregistrez la réunion' : on ? `Enregistrement en cours par ${shown.by}` : '';
        el.querySelector('[data-rec-meta]').hidden = !mine;
        el.querySelector('[data-rec-stop]').hidden = !mine;
        if (mine) el.querySelector('[data-rec-meta]').textContent = `${clock(Date.now() - rec.startedAt)} · ${size(rec.bytes)}`;
        document.querySelectorAll('[data-record-open]').forEach((btn) => {
            const label = btn.querySelector('[data-record-label]');
            if (label) label.textContent = mine ? 'Arrêter l\'enregistrement' : 'Enregistrer la réunion';
            btn.setAttribute('aria-pressed', String(mine));
        });
    }

    /** Menu « Enregistrer » : organisateurs, sur un ordinateur dont le navigateur sait enregistrer. */
    function refreshMenu() {
        document.querySelectorAll('[data-record-item]').forEach((li) => { li.hidden = !(supported && desktop && Z.isOrganizer()); });
    }

    /** Avant d'entrer : la personne sait que la réunion est enregistrée. */
    function prejoinNotice() {
        if (!cfg.recording || !cfg.recording.by) return;
        const button = document.querySelector('[data-join-button]');
        if (!button) return;
        const p = document.createElement('p');
        p.className = 'alert alert-danger small zm-rec-notice';
        p.setAttribute('role', 'status');
        const dot = document.createElement('span');
        dot.className = 'zm-rec-dot me-2';
        dot.setAttribute('aria-hidden', 'true');
        p.append(dot, document.createTextNode(`Cette réunion est en cours d'enregistrement par ${cfg.recording.by}.`));
        button.before(p);
    }

    /* ---------- Échanges : état diffusé par le serveur ---------- */

    function onSync(data) {
        const state = data && data.recording && typeof data.recording.by === 'string' ? data.recording : null;
        const me = Z.me();
        const before = shown;
        shown = state && state.participant !== me ? state : null;
        if (shown && (!before || before.participant !== shown.participant)) {
            Z.toast(`Enregistrement en cours par ${shown.by}.`);
            Z.announce(`La réunion est enregistrée par ${shown.by}.`);
        } else if (!shown && before) {
            Z.toast('L\'enregistrement est terminé.');
        }
        // J'enregistre mais le serveur ne l'affiche plus (coupure réseau) : on le lui redit, sinon on arrête.
        if (rec.active && !rec.stopping && (!state || state.participant !== me) && Date.now() - rec.lastAssert > 5000) {
            rec.lastAssert = Date.now();
            announceStart().then((r) => {
                if (!r.ok && r.status === 409 && rec.active) {
                    stop('conflict');
                    Z.toast(r.message);
                }
            });
        }
        render();
    }

    async function announceStart() {
        const res = await Z.api(cfg.endpoints.recording, { action: 'start' }).catch(() => null);
        const data = res ? await res.json().catch(() => ({})) : {};
        return { ok: !!res && res.ok, status: res ? res.status : 0, message: data.message || 'Enregistrement impossible : vérifiez votre connexion.' };
    }

    function announceStop() {
        return Z.api(cfg.endpoints.recording, { action: 'stop' }, { keepalive: true }).catch(() => null);
    }

    /* ---------- Démarrer, arrêter ---------- */

    async function start() {
        if (rec.active) { stop('manual'); return; }
        if (!supported || !desktop || !Z.isOrganizer() || Z.view() !== 'call') return;
        if (shown) { Z.toast(`${shown.by} enregistre déjà la réunion.`); return; }
        const ok = await Z.ask({
            title: 'Enregistrer la réunion ?',
            text: 'Demandez d\'abord l\'accord de chaque participant. Pendant l\'enregistrement, tous voient un bandeau rouge « Enregistrement en cours ». '
                + 'La vidéo reste sur cet ordinateur : rien n\'est envoyé à ZUKO Meet. Elle se télécharge à l\'arrêt (au plus 3 heures).',
            yes: 'J\'ai leur accord : enregistrer',
            danger: false,
        });
        if (!ok || rec.active || Z.view() !== 'call') return;
        const picked = pickType();
        if (!picked) { Z.toast('Ce navigateur ne sait pas enregistrer la réunion. Essayez Chrome, Edge ou Firefox récents.'); return; }

        // Le bandeau s'affiche chez tous avant que l'enregistrement commence.
        const r = await announceStart();
        if (!r.ok) { Z.toast(r.message); return; }
        try {
            setup(picked);
        } catch (e) {
            console.warn('ZUKO Meet : enregistrement impossible', e);
            cleanup();
            announceStop();
            Z.toast('L\'enregistrement n\'a pas pu démarrer sur cet ordinateur.');
            render();
            return;
        }
        Z.toast('Enregistrement démarré : tous les participants voient le bandeau.');
        render();
    }

    function setup([type, ext]) {
        rec.canvas = document.createElement('canvas');
        rec.canvas.width = W;
        rec.canvas.height = H;
        rec.ctx = rec.canvas.getContext('2d');
        frame();
        rec.audio = new AudioCtx();
        if (rec.audio.state === 'suspended') rec.audio.resume().catch(() => {});
        rec.dest = rec.audio.createMediaStreamDestination();
        // Une source silencieuse garde la piste audio vivante même seul et micro coupé.
        const silence = rec.audio.createConstantSource ? rec.audio.createConstantSource() : null;
        if (silence) {
            const g = rec.audio.createGain();
            g.gain.value = 0;
            silence.connect(g).connect(rec.dest);
            silence.start();
        }
        refreshAudio();
        rec.stream = new MediaStream([...rec.canvas.captureStream(FPS).getVideoTracks(), ...rec.dest.stream.getAudioTracks()]);
        rec.type = type;
        rec.ext = ext;
        rec.chunks = [];
        rec.bytes = 0;
        rec.recorder = new MediaRecorder(rec.stream, { mimeType: type, videoBitsPerSecond: 1200000, audioBitsPerSecond: 128000 });
        rec.recorder.addEventListener('dataavailable', (e) => {
            if (!e.data || !e.data.size) return;
            rec.chunks.push(e.data);
            rec.bytes += e.data.size;
            if (rec.bytes >= MAX_BYTES && !rec.stopping) {
                stop('size');
                Z.toast('Enregistrement arrêté : le fichier atteint 1,5 Go. Il est téléchargé ; relancez un enregistrement si besoin.');
            }
        });
        rec.recorder.addEventListener('stop', save);
        rec.recorder.addEventListener('error', () => { if (!rec.stopping) stop('error'); });
        rec.recorder.start(1000);
        rec.active = true;
        rec.stopping = false;
        rec.startedAt = Date.now();
        rec.lastAssert = Date.now();
        rec.ticks = 0;
        rec.stopTicker = ticker(tick, Math.round(1000 / FPS));
    }

    /**
     * Minuterie qui continue quand l'onglet est en arrière-plan (les minuteries de la page y sont ralenties,
     * pas celles d'un « worker ») ; à défaut, setInterval.
     */
    function ticker(fn, ms) {
        try {
            const url = URL.createObjectURL(new Blob([`setInterval(function(){postMessage(0)},${ms});`], { type: 'text/javascript' }));
            const worker = new Worker(url);
            worker.onmessage = fn;
            return () => { worker.terminate(); URL.revokeObjectURL(url); };
        } catch (e) {
            const id = setInterval(fn, ms);
            return () => clearInterval(id);
        }
    }

    function tick() {
        if (!rec.active) return;
        frame();
        if (++rec.ticks % FPS !== 0) return;
        // Une fois par seconde : nouveaux arrivants (son), durée et taille, limites.
        refreshAudio();
        render();
        if (Date.now() - rec.startedAt >= MAX_MS && !rec.stopping) {
            stop('time');
            Z.toast('Enregistrement arrêté au bout de 3 heures. Il est téléchargé ; relancez un enregistrement si besoin.');
        }
    }

    /** stop : reason manual (bouton), end (fin de réunion pour ce navigateur), size, time, conflict, error. */
    function stop(reason) {
        if (!rec.active || rec.stopping) return;
        rec.stopping = true;
        rec.reason = reason;
        rec.stopTicker?.();
        rec.stopTicker = null;
        announceStop();
        try {
            if (rec.recorder && rec.recorder.state !== 'inactive') rec.recorder.stop();
            else save();
        } catch (e) {
            save();
        }
    }

    /** Fichier assemblé et téléchargé sur cet ordinateur. */
    function save() {
        const chunks = rec.chunks;
        const type = (rec.type || 'video/webm').split(';')[0];
        const ext = rec.ext;
        cleanup();
        render();
        if (!chunks.length) { Z.toast('L\'enregistrement est vide : rien à télécharger.'); return; }
        const blob = new Blob(chunks, { type });
        const d = new Date();
        const name = `reunion-${cfg.code || 'zuko-meet'}-${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}-${pad(d.getHours())}${pad(d.getMinutes())}.${ext}`;
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = name;
        document.body.append(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 120000);
        if (rec.reason === 'manual' || rec.reason === 'end') Z.toast(`Enregistrement terminé : « ${name} » est dans vos téléchargements.`);
    }

    function cleanup() {
        rec.stopTicker?.();
        rec.stopTicker = null;
        rec.stream?.getTracks().forEach((t) => t.stop());
        for (const node of rec.sources.values()) { try { node.disconnect(); } catch (e) { /* déjà débranché */ } }
        rec.sources.clear();
        rec.audio?.close().catch(() => {});
        Object.assign(rec, { active: false, stopping: false, recorder: null, stream: null, chunks: [], bytes: 0, audio: null, dest: null, canvas: null, ctx: null });
    }

    /* ---------- Son : micro local + chaque participant ---------- */

    function refreshAudio() {
        if (!rec.audio || !rec.dest) return;
        const tracks = [];
        const mic = Z.localAudio();
        if (mic && mic.readyState === 'live') tracks.push(mic);
        Z.grid().querySelectorAll('.zm-tile:not(.is-local) video').forEach((video) => {
            const s = video.srcObject;
            if (s && s.getAudioTracks) s.getAudioTracks().forEach((t) => { if (t.readyState === 'live') tracks.push(t); });
        });
        const ids = new Set(tracks.map((t) => t.id));
        for (const [id, node] of rec.sources) {
            if (!ids.has(id)) { try { node.disconnect(); } catch (e) { /* déjà débranché */ } rec.sources.delete(id); }
        }
        for (const t of tracks) {
            if (rec.sources.has(t.id)) continue;
            try {
                const node = rec.audio.createMediaStreamSource(new MediaStream([t]));
                node.connect(rec.dest);
                rec.sources.set(t.id, node);
            } catch (e) { /* piste sans son */ }
        }
    }

    /* ---------- Image : mosaïque, présentation ou tableau blanc ---------- */

    function frame() {
        const c = rec.ctx;
        if (!c) return;
        c.fillStyle = '#0f1b2d';
        c.fillRect(0, 0, W, H);
        const board = document.querySelector('[data-board]:not([hidden]) canvas');
        const tiles = [...Z.grid().querySelectorAll('.zm-tile')];
        const presenter = tiles.find((t) => t.classList.contains('is-screen'))
            || (Z.localScreen() ? tiles.find((t) => t.classList.contains('is-local')) : null);
        if (board && board.width) {
            // Tableau blanc ouvert ici : il passe en grand, sur fond blanc.
            const [x, y, w, h] = fit(board.width, board.height, 0, 0, W, H, 'contain');
            c.fillStyle = '#ffffff';
            c.fillRect(x, y, w, h);
            c.drawImage(board, x, y, w, h);
            return;
        }
        if (presenter) {
            drawTile(presenter, 0, 0, W, H, 'contain');
            return;
        }
        const n = Math.max(1, tiles.length);
        const cols = Math.ceil(Math.sqrt(n));
        const rows = Math.ceil(n / cols);
        const gap = 8;
        const cw = (W - gap * (cols + 1)) / cols;
        const ch = (H - gap * (rows + 1)) / rows;
        tiles.forEach((tile, i) => {
            const row = Math.floor(i / cols);
            // Dernière ligne incomplète : centrée.
            const inRow = row === rows - 1 ? n - row * cols : cols;
            const offset = (W - (inRow * cw + (inRow + 1) * gap)) / 2;
            drawTile(tile, offset + gap + (i % cols) * (cw + gap), gap + row * (ch + gap), cw, ch, 'cover');
        });
    }

    function fit(sw, sh, x, y, w, h, mode) {
        const scale = mode === 'cover' ? Math.max(w / sw, h / sh) : Math.min(w / sw, h / sh);
        const dw = sw * scale;
        const dh = sh * scale;
        return [x + (w - dw) / 2, y + (h - dh) / 2, dw, dh];
    }

    function drawTile(tile, x, y, w, h, mode) {
        const c = rec.ctx;
        const video = tile.querySelector('video');
        c.save();
        c.beginPath();
        if (c.roundRect) c.roundRect(x, y, w, h, 12); else c.rect(x, y, w, h);
        c.clip();
        c.fillStyle = '#18263b';
        c.fillRect(x, y, w, h);
        const hasVideo = !tile.classList.contains('no-video') && video && video.readyState >= 2 && video.videoWidth > 0;
        if (hasVideo) {
            try { c.drawImage(video, ...fit(video.videoWidth, video.videoHeight, x, y, w, h, mode)); } catch (e) { /* image pas prête */ }
        } else {
            const initials = tile.querySelector('.zm-tile-avatar span')?.textContent || '';
            const r = Math.min(w, h) * 0.17;
            c.fillStyle = tile.style.getPropertyValue('--zm-avatar') || '#22344f';
            c.beginPath();
            c.arc(x + w / 2, y + h / 2, r, 0, Math.PI * 2);
            c.fill();
            c.fillStyle = '#ffffff';
            c.font = `800 ${Math.round(r * 0.8)}px "Nunito Sans", system-ui, sans-serif`;
            c.textAlign = 'center';
            c.textBaseline = 'middle';
            c.fillText(initials, x + w / 2, y + h / 2);
        }
        const name = tile.querySelector('.zm-tile-name span')?.textContent || '';
        if (name) {
            const fs = Math.max(12, Math.min(20, Math.round(h / 18)));
            c.font = `700 ${fs}px "Nunito Sans", system-ui, sans-serif`;
            c.textAlign = 'left';
            c.textBaseline = 'middle';
            const tw = Math.min(c.measureText(name).width, w - 40);
            c.fillStyle = 'rgba(0, 0, 0, .55)';
            c.fillRect(x + 10, y + h - fs - 22, tw + 20, fs + 12);
            c.fillStyle = '#ffffff';
            c.fillText(name, x + 20, y + h - fs / 2 - 16, w - 40);
        }
        c.restore();
    }

    /* ---------- Branchements ---------- */

    prejoinNotice();
    refreshMenu();
    document.querySelectorAll('[data-record-open]').forEach((btn) => btn.addEventListener('click', start));
    Z.onSync(onSync);
    Z.onCall(() => { refreshMenu(); buildBanner(); render(); });
    // Quitter, être retiré, réunion terminée : l'enregistrement s'arrête et se télécharge.
    Z.onEnd(() => {
        stop('end');
        shown = null;
        if (banner) banner.hidden = true;
    });
    // Onglet fermé ou rechargé : le fichier serait perdu, le navigateur demande confirmation.
    window.addEventListener('beforeunload', (e) => {
        if (!rec.active) return;
        e.preventDefault();
        e.returnValue = '';
    });
    window.addEventListener('pagehide', () => { if (rec.active) announceStop(); });
})();
