/*
 * ZUKO Meet : tableau blanc partagé (crayon, gomme, texte), affiché à la place de la mosaïque.
 *
 * Coordonnées entières de 0 à 10000 relatives au tableau, toujours au format 4:3 : chacun voit le même dessin,
 * quelle que soit la taille de son écran ; l'épaisseur est en millièmes de la largeur. Un trait part par
 * morceaux (part 0, 1, 2…) avec les échanges réguliers (message « board », window.ZukoMeet.send) ; le serveur
 * les vérifie, les garde pour les nouveaux arrivants (GET …/tableau) et les rediffuse aux autres.
 * Souris, doigt et stylet : événements « pointer », sans défilement de la page sur le tableau (touch-action).
 */
(() => {
    'use strict';

    const Z = window.ZukoMeet;
    if (!Z) return;
    const cfg = Z.cfg;

    const SCALE = 10000;
    const RATIO = 4 / 3;
    const COLORS = [['#003366', 'Bleu'], ['#ffc700', 'Jaune'], ['#d93025', 'Rouge'], ['#111111', 'Noir']];
    const SIZES = [[3, 'Trait fin'], [6, 'Trait moyen'], [12, 'Trait épais']];
    const ERASER = 4;          // la gomme est 4 fois plus large que le trait choisi
    const FLUSH_MS = 400;      // envoi des morceaux pendant qu'on dessine
    const MAX_VALUES = 400;    // valeurs (x, y…) par morceau : 200 points
    const MAX_PARTS = 20;      // morceaux par message
    const MAX_CHARS = 60000;   // taille d'un message (le serveur refuse au-delà de 65 000)
    const MIN_STEP = 10;       // distance minimale entre deux points gardés, sur 10 000
    const TEXT_MAX = 200;

    const b = {
        el: null, canvas: null, ctx: null, status: null, area: null,
        open: false,
        loaded: false,
        loading: false,
        after: 0,           // dernier message déjà compris dans le dessin chargé
        buffer: [],         // messages reçus avant le chargement
        strokes: [],        // morceaux de traits, dans l'ordre
        keys: new Set(),    // « id:part » déjà connus
        mine: [],           // mes traits (annuler), du plus ancien au plus récent
        tool: 'pen',
        color: COLORS[0][0],
        size: SIZES[1][0],
        current: null,      // trait en cours
        pending: [],        // morceaux à envoyer
        timer: null,
        full: false,
        textAt: null,
        closeText: null,
        retry: 0,
    };

    const $ = (sel, root = document) => root.querySelector(sel);
    const clamp = (v) => Math.max(0, Math.min(SCALE, Math.round(v)));
    const keyOf = (s) => `${s.id}:${s.part}`;

    function newId() {
        const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        const bytes = new Uint8Array(12);
        (window.crypto || {}).getRandomValues ? crypto.getRandomValues(bytes) : bytes.forEach((_, i) => { bytes[i] = Math.random() * 256; });
        return Array.from(bytes, (n) => chars[n % chars.length]).join('');
    }

    /* ---------- Construction du tableau ---------- */

    function button(icon, label, run, cls = '') {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `zm-board-btn ${cls}`.trim();
        btn.title = label;
        btn.setAttribute('aria-label', label);
        if (icon) {
            const i = document.createElement('i');
            i.className = `fa-solid fa-${icon}`;
            i.setAttribute('aria-hidden', 'true');
            btn.append(i);
        }
        btn.addEventListener('click', run);
        return btn;
    }

    function group(label, items) {
        const g = document.createElement('div');
        g.className = 'zm-board-group';
        g.setAttribute('role', 'group');
        g.setAttribute('aria-label', label);
        g.append(...items);
        return g;
    }

    function build() {
        if (b.el) return;
        const el = document.createElement('section');
        el.className = 'zm-board';
        el.dataset.board = '';
        el.hidden = true;
        el.setAttribute('aria-label', 'Tableau blanc');

        const tools = document.createElement('div');
        tools.className = 'zm-board-tools';
        tools.setAttribute('role', 'toolbar');
        tools.setAttribute('aria-label', 'Outils du tableau blanc');

        const toolButtons = [
            button('pen', 'Crayon', () => setTool('pen')),
            button('eraser', 'Gomme', () => setTool('eraser')),
            button('font', 'Texte : touchez le tableau pour écrire', () => setTool('text')),
        ];
        toolButtons.forEach((btn, i) => { btn.dataset.tool = ['pen', 'eraser', 'text'][i]; });

        const swatches = COLORS.map(([color, name]) => {
            const btn = button(null, `Couleur : ${name}`, () => { b.color = color; if (b.tool === 'eraser') b.tool = 'pen'; refreshTools(); }, 'zm-board-swatch');
            btn.style.setProperty('--zm-swatch', color);
            btn.dataset.color = color;
            return btn;
        });
        const sizes = SIZES.map(([size, name]) => {
            const btn = button(null, name, () => { b.size = size; refreshTools(); }, 'zm-board-size');
            const dot = document.createElement('span');
            dot.style.setProperty('--zm-dot', `${4 + size}px`);
            btn.append(dot);
            btn.dataset.size = String(size);
            return btn;
        });

        const undo = button('rotate-left', 'Annuler mon dernier trait (Ctrl+Z)', undoMine);
        undo.dataset.boardUndo = '';
        const actions = [undo];
        if (Z.isOrganizer()) actions.push(button('trash-can', 'Tout effacer', clearAll));
        actions.push(button('download', 'Enregistrer en image', savePng));
        actions.push(button('xmark', 'Fermer le tableau blanc', closeBoard, 'zm-board-close'));

        tools.append(
            group('Outil', toolButtons),
            group('Couleur', swatches),
            group('Épaisseur', sizes),
            group('Actions', actions),
        );

        const area = document.createElement('div');
        area.className = 'zm-board-area';
        const canvas = document.createElement('canvas');
        canvas.className = 'zm-board-canvas';
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label', 'Tableau blanc partagé : dessinez à la souris, au doigt ou au stylet');
        area.append(canvas);

        const status = document.createElement('p');
        status.className = 'zm-board-status';
        status.setAttribute('aria-live', 'polite');

        el.append(tools, area, status);
        Z.grid().before(el);

        b.el = el;
        b.canvas = canvas;
        b.ctx = canvas.getContext('2d');
        b.area = area;
        b.status = status;

        canvas.addEventListener('pointerdown', down);
        canvas.addEventListener('pointermove', move);
        canvas.addEventListener('pointerup', up);
        canvas.addEventListener('pointercancel', up);
        canvas.addEventListener('lostpointercapture', up);
        // Pas de menu « appui long » ni de sélection sur le tableau.
        canvas.addEventListener('contextmenu', (e) => e.preventDefault());

        if (window.ResizeObserver) new ResizeObserver(() => { if (b.open) resize(); }).observe(area);
        else window.addEventListener('resize', () => { if (b.open) resize(); });

        buildTextDialog();
        refreshTools();
    }

    function buildTextDialog() {
        const box = document.createElement('div');
        box.className = 'zm-push';
        box.dataset.boardText = '';
        box.hidden = true;
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-labelledby', 'zm-board-text-title');
        box.innerHTML = `
            <form class="zm-push-card zm-board-text-card" novalidate>
                <h2 class="h5 mb-3" id="zm-board-text-title"><i class="fa-solid fa-font me-2" aria-hidden="true"></i>Écrire sur le tableau</h2>
                <label for="zm-board-text" class="form-label">Texte</label>
                <input id="zm-board-text" class="form-control mb-3" maxlength="${TEXT_MAX}" autocomplete="off">
                <div class="d-flex gap-2 justify-content-center flex-wrap">
                    <button type="button" class="btn btn-outline-secondary" data-board-text-cancel>Annuler</button>
                    <button class="btn btn-zm">Placer le texte</button>
                </div>
            </form>`;
        box.querySelector('form').addEventListener('submit', (e) => {
            e.preventDefault();
            const text = box.querySelector('input').value.replace(/\s+/g, ' ').trim().slice(0, TEXT_MAX);
            const at = b.textAt;
            b.closeText?.();
            if (text && at) addText(at, text);
        });
        box.querySelector('[data-board-text-cancel]').addEventListener('click', () => b.closeText?.());
        document.getElementById('zm-app').append(box);
    }

    function setTool(tool) {
        b.tool = tool;
        refreshTools();
    }

    function refreshTools() {
        if (!b.el) return;
        b.el.querySelectorAll('[data-tool]').forEach((btn) => btn.setAttribute('aria-pressed', String(btn.dataset.tool === b.tool)));
        b.el.querySelectorAll('[data-color]').forEach((btn) => btn.setAttribute('aria-pressed', String(btn.dataset.color === b.color && b.tool !== 'eraser')));
        b.el.querySelectorAll('[data-size]').forEach((btn) => btn.setAttribute('aria-pressed', String(Number(btn.dataset.size) === b.size)));
        b.el.querySelector('[data-board-undo]').disabled = b.mine.length === 0;
        b.canvas.dataset.tool = b.tool;
    }

    function setStatus(text) {
        if (b.status) b.status.textContent = text || '';
    }

    /* ---------- Ouvrir, fermer ---------- */

    function menuLabel() {
        document.querySelectorAll('[data-board-open]').forEach((btn) => {
            const label = btn.querySelector('[data-board-label]');
            if (label) label.textContent = b.open ? 'Fermer le tableau blanc' : 'Tableau blanc';
            btn.setAttribute('aria-pressed', String(b.open));
        });
    }

    /** announce : prévenir les autres (ouverture depuis le menu, pas depuis le bouton « Voir »). */
    function openBoard(announce) {
        if (Z.view() !== 'call') return;
        build();
        if (!b.open) {
            b.open = true;
            b.el.hidden = false;
            b.el.closest('.zm-stage')?.classList.add('has-board');
            resize();
            menuLabel();
        }
        if (!b.loaded) load();
        if (announce) Z.send('board', JSON.stringify({ op: 'open' }));
        b.canvas.focus?.();
    }

    function closeBoard() {
        if (!b.open) return;
        finishStroke();
        b.open = false;
        b.el.hidden = true;
        b.el.closest('.zm-stage')?.classList.remove('has-board');
        menuLabel();
    }

    /** Dessin actuel du serveur ; les messages reçus entre-temps sont rejoués s'ils sont plus récents. */
    async function load() {
        if (b.loading || b.loaded || !Z.me()) return;
        b.loading = true;
        setStatus('Chargement du tableau…');
        let data = null;
        try {
            const res = await fetch(cfg.endpoints.board, { headers: Z.headers(), credentials: 'same-origin' });
            data = res.ok ? await res.json() : null;
        } catch (e) { data = null; }
        b.loading = false;
        if (!data || !Array.isArray(data.strokes)) {
            setStatus('Tableau indisponible pour le moment : nouvelle tentative…');
            if (b.retry++ < 5) setTimeout(load, 3000 * b.retry);
            return;
        }
        b.retry = 0;
        b.loaded = true;
        b.after = Number(data.after) || 0;
        b.strokes = [];
        b.keys.clear();
        data.strokes.forEach((s) => addStroke(s, false));
        const buffered = b.buffer.splice(0);
        buffered.forEach((s) => receive(s));
        setStatus('');
        redraw();
    }

    /* ---------- Dessin ---------- */

    function resize() {
        if (!b.canvas) return;
        const r = b.area.getBoundingClientRect();
        if (r.width < 10 || r.height < 10) return;
        let w = r.width;
        let h = w / RATIO;
        if (h > r.height) { h = r.height; w = h * RATIO; }
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        b.canvas.style.width = `${Math.floor(w)}px`;
        b.canvas.style.height = `${Math.floor(h)}px`;
        const pw = Math.round(Math.floor(w) * dpr);
        const ph = Math.round(Math.floor(h) * dpr);
        if (b.canvas.width !== pw || b.canvas.height !== ph) {
            b.canvas.width = pw;
            b.canvas.height = ph;
        }
        redraw();
    }

    /** Un morceau de trait sur un canevas de W × H pixels. */
    function paint(ctx, s, W, H) {
        const p = s.points;
        const X = (i) => (p[i] / SCALE) * W;
        const Y = (i) => (p[i + 1] / SCALE) * H;
        if (s.kind === 'text') {
            ctx.globalCompositeOperation = 'source-over';
            ctx.fillStyle = s.color;
            ctx.font = `700 ${Math.max(8, ((s.width * 3 + 10) / 1000) * W)}px "Nunito Sans", system-ui, sans-serif`;
            ctx.textBaseline = 'middle';
            ctx.fillText(s.text, X(0), Y(0));
            return;
        }
        const eraser = s.kind === 'eraser';
        ctx.globalCompositeOperation = eraser ? 'destination-out' : 'source-over';
        ctx.strokeStyle = eraser ? '#000' : s.color;
        ctx.fillStyle = ctx.strokeStyle;
        ctx.lineWidth = Math.max(1, (s.width / 1000) * W);
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.beginPath();
        if (p.length === 2) {
            ctx.arc(X(0), Y(0), ctx.lineWidth / 2, 0, Math.PI * 2);
            ctx.fill();
            return;
        }
        ctx.moveTo(X(0), Y(0));
        // Courbe lissée : chaque point sert de point de contrôle vers le milieu du suivant.
        for (let i = 2; i < p.length - 2; i += 2) {
            ctx.quadraticCurveTo(X(i), Y(i), (X(i) + X(i + 2)) / 2, (Y(i) + Y(i + 2)) / 2);
        }
        ctx.lineTo(X(p.length - 2), Y(p.length - 2));
        ctx.stroke();
    }

    function redraw() {
        if (!b.open || !b.ctx) return;
        const { width: W, height: H } = b.canvas;
        b.ctx.globalCompositeOperation = 'source-over';
        b.ctx.clearRect(0, 0, W, H);
        for (const s of b.strokes) paint(b.ctx, s, W, H);
        if (b.current) paint(b.ctx, b.current, W, H);
        b.ctx.globalCompositeOperation = 'source-over';
    }

    function addStroke(s, draw = true) {
        const key = keyOf(s);
        if (b.keys.has(key)) return false;
        b.keys.add(key);
        b.strokes.push(s);
        if (draw && b.open && b.ctx) {
            paint(b.ctx, s, b.canvas.width, b.canvas.height);
            b.ctx.globalCompositeOperation = 'source-over';
        }
        return true;
    }

    function removeStroke(id) {
        const before = b.strokes.length;
        b.strokes = b.strokes.filter((s) => s.id !== id);
        b.keys = new Set(b.strokes.map(keyOf));
        return b.strokes.length !== before;
    }

    function pointFrom(e) {
        const r = b.canvas.getBoundingClientRect();
        return [clamp(((e.clientX - r.left) / r.width) * SCALE), clamp(((e.clientY - r.top) / r.height) * SCALE)];
    }

    function down(e) {
        if (!b.open || b.current) return;
        if (e.pointerType === 'mouse' && e.button !== 0) return;
        e.preventDefault();
        if (!b.loaded) { setStatus('Chargement du tableau…'); load(); return; }
        const at = pointFrom(e);
        if (b.tool === 'text') { askText(at); return; }
        if (b.full) { Z.toast('Le tableau est plein : un organisateur peut tout effacer.'); return; }
        try { b.canvas.setPointerCapture(e.pointerId); } catch (err) { /* pointeur déjà relâché */ }
        const eraser = b.tool === 'eraser';
        b.current = {
            id: newId(), part: 0, kind: eraser ? 'eraser' : 'pen', width: eraser ? b.size * ERASER : b.size,
            points: at.slice(), pointerId: e.pointerId, start: 0,
        };
        if (!eraser) b.current.color = b.color;
        paint(b.ctx, b.current, b.canvas.width, b.canvas.height);
        b.ctx.globalCompositeOperation = 'source-over';
        clearInterval(b.timer);
        b.timer = setInterval(() => { cutPart(); flush(); }, FLUSH_MS);
    }

    function move(e) {
        const c = b.current;
        if (!c || e.pointerId !== c.pointerId) return;
        e.preventDefault();
        const events = typeof e.getCoalescedEvents === 'function' ? e.getCoalescedEvents() : [];
        for (const ev of (events.length ? events : [e])) {
            const [x, y] = pointFrom(ev);
            const n = c.points.length;
            const lx = c.points[n - 2];
            const ly = c.points[n - 1];
            if (Math.hypot(x - lx, y - ly) < MIN_STEP) continue;
            c.points.push(x, y);
            // Tracé immédiat en segments droits ; le tableau est redessiné lissé à la fin du trait.
            const ctx = b.ctx;
            const W = b.canvas.width;
            const H = b.canvas.height;
            ctx.globalCompositeOperation = c.kind === 'eraser' ? 'destination-out' : 'source-over';
            ctx.strokeStyle = c.kind === 'eraser' ? '#000' : c.color;
            ctx.lineWidth = Math.max(1, (c.width / 1000) * W);
            ctx.lineCap = 'round';
            ctx.beginPath();
            ctx.moveTo((lx / SCALE) * W, (ly / SCALE) * H);
            ctx.lineTo((x / SCALE) * W, (y / SCALE) * H);
            ctx.stroke();
            ctx.globalCompositeOperation = 'source-over';
            if (c.points.length - c.start >= MAX_VALUES) cutPart();
        }
    }

    function up(e) {
        if (!b.current || (e && e.pointerId !== b.current.pointerId)) return;
        finishStroke();
        redraw();
    }

    /** Morceau prêt à partir : les points depuis le dernier envoi (le dernier point envoyé est repris, le trait reste continu). */
    function cutPart() {
        const c = b.current;
        if (!c) return;
        const points = c.points.slice(c.start);
        if (points.length < 2 || (c.part > 0 && points.length < 4)) return;
        const part = { id: c.id, part: c.part, kind: c.kind, width: c.width, points };
        if (c.color) part.color = c.color;
        addStroke(part, false);
        b.pending.push(part);
        c.part += 1;
        c.start = c.points.length - 2;
    }

    function finishStroke() {
        const c = b.current;
        if (!c) return;
        cutPart();
        b.current = null;
        clearInterval(b.timer);
        b.timer = null;
        if (c.part > 0) b.mine.push(c.id);
        flush();
        refreshTools();
    }

    /** Envoie les morceaux en attente, par messages de taille raisonnable. */
    function flush() {
        while (b.pending.length) {
            const batch = [];
            let size = 30;
            while (b.pending.length && batch.length < MAX_PARTS) {
                const next = JSON.stringify(b.pending[0]).length + 1;
                if (batch.length && size + next > MAX_CHARS) break;
                batch.push(b.pending.shift());
                size += next;
            }
            Z.send('board', JSON.stringify({ op: 'add', strokes: batch }));
        }
    }

    function askText(at) {
        const box = $('[data-board-text]');
        const input = box.querySelector('input');
        input.value = '';
        b.textAt = at;
        b.closeText = Z.openDialog(box, { focus: input, onClose: () => { b.closeText = null; b.textAt = null; } });
    }

    function addText(at, text) {
        if (b.full) { Z.toast('Le tableau est plein : un organisateur peut tout effacer.'); return; }
        const s = { id: newId(), part: 0, kind: 'text', color: b.color, width: b.size, points: at, text };
        addStroke(s);
        b.mine.push(s.id);
        b.pending.push(s);
        flush();
        refreshTools();
    }

    function undoMine() {
        if (b.current) return;
        const id = b.mine.pop();
        if (!id) return;
        removeStroke(id);
        Z.send('board', JSON.stringify({ op: 'undo', id }));
        redraw();
        refreshTools();
        Z.announce('Dernier trait annulé.');
    }

    async function clearAll() {
        if (!Z.isOrganizer()) return;
        if (!await Z.ask({ title: 'Tout effacer ?', text: 'Le tableau blanc est effacé pour tous les participants.', yes: 'Tout effacer' })) return;
        finishStroke();
        b.strokes = [];
        b.keys.clear();
        b.mine = [];
        b.full = false;
        Z.send('board', JSON.stringify({ op: 'clear' }));
        redraw();
        refreshTools();
        Z.toast('Tableau effacé pour tous.');
    }

    /** Image PNG du tableau (fond blanc), enregistrée sur cet appareil. */
    function savePng() {
        const W = 1600;
        const H = Math.round(W / RATIO);
        const layer = document.createElement('canvas');
        layer.width = W;
        layer.height = H;
        const lctx = layer.getContext('2d');
        for (const s of b.strokes) paint(lctx, s, W, H);
        const out = document.createElement('canvas');
        out.width = W;
        out.height = H;
        const octx = out.getContext('2d');
        octx.fillStyle = '#ffffff';
        octx.fillRect(0, 0, W, H);
        octx.drawImage(layer, 0, 0);
        const d = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        const name = `tableau-blanc-${cfg.code || 'reunion'}-${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}-${pad(d.getHours())}${pad(d.getMinutes())}.png`;
        out.toBlob((blob) => {
            if (!blob) { Z.toast('Image impossible à créer sur cet appareil.'); return; }
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = name;
            document.body.append(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 30000);
            Z.toast('Image du tableau enregistrée sur cet appareil.');
        }, 'image/png');
    }

    /* ---------- Messages des autres ---------- */

    function receive(s) {
        if (!b.loaded) {
            if (b.buffer.length < 2000) b.buffer.push(s);
            return;
        }
        if (s.id <= b.after) return;
        let msg;
        try { msg = JSON.parse(s.payload); } catch (e) { return; }
        if (!msg || typeof msg !== 'object') return;
        if (msg.op === 'add' && Array.isArray(msg.strokes)) {
            msg.strokes.forEach((part) => addStroke(part, true));
        } else if (msg.op === 'undo') {
            if (removeStroke(msg.id)) redraw();
        } else if (msg.op === 'clear') {
            finishStroke();
            b.strokes = [];
            b.keys.clear();
            b.mine = [];
            b.full = false;
            redraw();
            refreshTools();
            if (b.open) Z.toast(`${s.name || 'Un organisateur'} a effacé le tableau.`);
        } else if (msg.op === 'open' && !b.open) {
            Z.toast(`${s.name || 'Quelqu\'un'} a ouvert le tableau blanc.`, { label: 'Voir', run: () => openBoard(false) });
        }
    }

    /** Réponse de chaque échange : traits refusés par le serveur (tableau plein, trop rapide…). */
    function onSync(data) {
        const report = data && data.board;
        if (!report || !Array.isArray(report.refused)) return;
        let changed = false;
        for (const id of report.refused) {
            if (removeStroke(id)) changed = true;
            b.mine = b.mine.filter((m) => m !== id);
            // Les morceaux déjà acceptés de ce trait sont retirés aussi, chez tous.
            Z.send('board', JSON.stringify({ op: 'undo', id }));
        }
        if (changed) redraw();
        refreshTools();
        if (report.reason === 'full') {
            b.full = true;
            Z.toast('Le tableau est plein : un organisateur peut tout effacer.');
        } else if (report.reason === 'rate') {
            Z.toast('Vous dessinez très vite : une partie du trait n\'a pas été gardée.');
        } else if (report.reason === 'invalid' && report.refused.length) {
            Z.toast('Une partie du dessin n\'a pas pu être envoyée.');
        }
    }

    /* ---------- Branchements ---------- */

    Z.onSignal('board', receive);
    Z.onSync(onSync);
    Z.onCall(() => load());
    Z.onEnd(() => {
        finishStroke();
        closeBoard();
        b.closeText?.();
    });
    document.querySelectorAll('[data-board-open]').forEach((btn) => btn.addEventListener('click', () => (b.open ? closeBoard() : openBoard(true))));
    document.addEventListener('keydown', (e) => {
        if (!b.open || !(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 'z' || e.shiftKey) return;
        if (e.target.closest && e.target.closest('input, textarea, [contenteditable="true"]')) return;
        e.preventDefault();
        undoMine();
    });
})();
