/*
 * ZUKO Meet : outils de l'organisatrice et suites de la réunion (contrat ZUKO § 9).
 * Verrou de la réunion, « Couper tous les micros », fiche client, bilan de présence, prochain rendez-vous,
 * note de satisfaction, invitation en français ou en anglais avec l'agenda.
 *
 * Chargé après zukomeet.js, qui partage ses outils dans window.ZukoMeet et appelle window.ZukoOrga
 * (sync, end, summary, inviteMessage, inviteExtra). Jamais d'alert, confirm ou prompt : ask() et toast().
 * Tout le texte venu du serveur passe par textContent (jamais d'HTML injecté).
 */
(() => {
    'use strict';

    const meet = window.ZukoMeet;
    if (!meet) return;
    const { cfg, state, toast, ask, api, isOrganizer } = meet;
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const orga = { locked: !!cfg.locked, lockKnown: false, inviteLang: cfg.locale === 'en' ? 'en' : 'fr' };

    /* ---------- Image du client : logo illisible, masqué ---------- */

    $$('[data-client-logo]').forEach((img) => {
        const hide = () => { img.hidden = true; };
        img.addEventListener('error', hide);
        if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) hide();
    });

    /* ---------- Verrou de la réunion (visible par tous) ---------- */

    function showLock(locked) {
        const changed = orga.lockKnown && locked !== orga.locked;
        orga.locked = locked;
        orga.lockKnown = true;
        const badge = $('[data-lock-badge]');
        if (badge) badge.hidden = !locked;
        $$('[data-lock-toggle]').forEach((b) => {
            b.querySelector('i').className = `fa-solid ${locked ? 'fa-lock-open' : 'fa-lock'} me-${b.classList.contains('dropdown-item') ? 2 : 1}`;
            b.setAttribute('aria-pressed', locked ? 'true' : 'false');
        });
        $$('[data-lock-label]').forEach((l) => { l.textContent = locked ? 'Déverrouiller la réunion' : 'Verrouiller la réunion'; });
        if (changed) toast(locked ? 'La réunion est verrouillée : personne de nouveau ne peut entrer.' : 'La réunion est déverrouillée : les invités peuvent de nouveau entrer.');
    }

    async function toggleLock() {
        const want = !orga.locked;
        const res = await api(cfg.endpoints.action, { action: 'lock', value: want }).catch(() => null);
        if (!res || !res.ok) return toast('Action impossible : vérifiez votre connexion.');
        const data = await res.json().catch(() => ({}));
        orga.lockKnown = false; // pas de second message quand l'échange suivant confirme
        showLock(!!data.locked);
        toast(data.locked ? 'Réunion verrouillée : les présents restent, personne de nouveau n\'entre.' : 'Réunion déverrouillée.');
        meet.kick();
    }

    /* ---------- Couper tous les micros (sauf le sien) ---------- */

    async function muteAll() {
        const ok = await ask({
            title: 'Couper tous les micros ?',
            text: 'Le micro de chaque participant (sauf le vôtre) est coupé. Chacun peut le réactiver pour parler.',
            yes: 'Couper les micros',
            danger: false,
        });
        if (!ok) return;
        const res = await api(cfg.endpoints.action, { action: 'mute_all' }).catch(() => null);
        if (!res || !res.ok) return toast('Action impossible : vérifiez votre connexion.');
        const data = await res.json().catch(() => ({}));
        const n = Number(data.muted) || 0;
        toast(n === 0 ? 'Aucun micro ouvert à couper.' : n === 1 ? 'Un micro a été coupé.' : `${n} micros ont été coupés.`);
        meet.kick();
    }

    /* ---------- Fiche client (panneau des organisateurs) ---------- */

    $$('[data-open-panel="context"]').forEach((b) => b.addEventListener('click', () => {
        // zukomeet.js ouvre le panneau ; son titre vient d'ici.
        if (state.panel === 'context') $('[data-panel-title]').textContent = 'Fiche client';
    }));

    /* ---------- Bilan de présence dans le résumé de fin ---------- */

    const hour = (iso) => {
        const d = new Date(iso);
        return Number.isNaN(d.getTime()) ? '' : d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
    };

    function summary(data) {
        const box = $('[data-summary]');
        const rows = (data && data.attendance) || [];
        if (!box || !rows.length) return;
        $('[data-attendance]', box)?.remove();
        const wrap = document.createElement('div');
        wrap.dataset.attendance = '';
        wrap.className = 'mt-3';
        const title = document.createElement('h2');
        title.className = 'zm-summary-title';
        title.textContent = 'Arrivées et départs';
        const list = document.createElement('ul');
        list.className = 'zm-summary-people';
        for (const r of rows) {
            const li = document.createElement('li');
            const name = document.createElement('span');
            name.textContent = r.name;
            const time = document.createElement('span');
            time.className = 'text-white-50 text-nowrap';
            time.textContent = `${hour(r.joined_at)} → ${r.left_at ? hour(r.left_at) : 'encore là'}`;
            li.append(name, time);
            list.append(li);
        }
        wrap.append(title, list);
        box.append(wrap);
    }

    /* ---------- Fin côté invité : prochain rendez-vous, note ---------- */

    let rater = null; // { me, token } : la note part avec le jeton de ce passage dans la salle

    function end(reason, info) {
        if (!info || info.organizer || !info.wasIn || !['left', 'over'].includes(reason)) return;
        const next = $('[data-next-booking]');
        if (next) next.hidden = false;
        const form = $('[data-feedback-form]');
        if (form && info.me && info.token) {
            rater = { me: info.me, token: info.token };
            form.hidden = false;
        }
    }

    function paintStars() {
        const chosen = Number(($('[data-star]:checked') || {}).value || 0);
        $$('[data-stars] label').forEach((l, i) => l.classList.toggle('is-on', i < chosen));
    }

    async function sendFeedback(e) {
        e.preventDefault();
        const form = e.currentTarget;
        const error = $('[data-feedback-error]');
        const rating = Number(($('[data-star]:checked') || {}).value || 0);
        error.hidden = true;
        if (!rating) {
            error.textContent = 'Choisissez une note de 1 à 5 étoiles.';
            error.hidden = false;
            return;
        }
        if (!rater) return;
        const btn = $('[data-feedback-send]');
        btn.disabled = true;
        try {
            const res = await fetch(cfg.endpoints.feedback, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Participant': rater.me, 'X-Participant-Token': rater.token },
                body: JSON.stringify({ rating, comment: $('[data-feedback-comment]').value.trim() }),
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok || res.status === 409) {
                form.hidden = true;
                const done = $('[data-feedback-done]');
                done.hidden = false;
                if (res.status === 409) done.lastChild.textContent = data.message || 'Vous avez déjà donné votre note. Merci !';
                return;
            }
            error.textContent = data.message || 'Envoi impossible pour le moment. Réessayez.';
            error.hidden = false;
        } catch (err) {
            error.textContent = 'Connexion impossible. Vérifiez Internet, puis réessayez.';
            error.hidden = false;
        } finally {
            btn.disabled = false;
        }
    }

    /* ---------- Invitation : français ou anglais, agenda ---------- */

    function startDate() {
        const d = cfg.startsAt ? new Date(cfg.startsAt) : null;
        return d && !Number.isNaN(d.getTime()) && d.getTime() >= Date.now() - 3 * 3600 * 1000 ? d : null;
    }

    function endDate(start) {
        const e = cfg.endsAt ? new Date(cfg.endsAt) : null;
        return e && !Number.isNaN(e.getTime()) && e > start ? e : new Date(start.getTime() + 3600 * 1000);
    }

    const utc = (d) => d.toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');

    function googleUrl() {
        const start = cfg.startsAt ? new Date(cfg.startsAt) : null;
        if (!start || Number.isNaN(start.getTime())) return null;
        const details = orga.inviteLang === 'en' ? `Video meeting on ZUKO Meet. To join, open this link: ${cfg.url}` : `Réunion en visio ZUKO Meet. Pour la rejoindre, ouvrez ce lien : ${cfg.url}`;
        const q = new URLSearchParams({ action: 'TEMPLATE', text: cfg.title, dates: `${utc(start)}/${utc(endDate(start))}`, details, location: cfg.url });
        return `https://calendar.google.com/calendar/render?${q.toString()}`;
    }

    /** Ligne « agenda » du message français (zukomeet.js), juste après le lien de la réunion. */
    function inviteExtra(lines) {
        if (!cfg.icsUrl || !startDate()) return;
        const i = lines.indexOf(cfg.url);
        lines.splice(i < 0 ? lines.length : i + 1, 0, '', `Ajouter à votre agenda : ${cfg.icsUrl}`);
    }

    function whenTextEn() {
        const d = startDate();
        if (!d) return '';
        const day = new Intl.DateTimeFormat('en-GB', { weekday: 'long', day: 'numeric', month: 'long' }).format(d);
        const time = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit' }).format(d);
        return ` on ${day} at ${time}`;
    }

    /** Message en anglais ; null pour le français (texte de zukomeet.js). */
    function inviteMessage() {
        if (orga.inviteLang !== 'en') return null;
        const me = ($('[data-name]').value || '').trim();
        const lines = [
            'Hello,',
            '',
            isOrganizer()
                ? `I'd like to invite you to the video meeting "${cfg.title}"${whenTextEn()}.`
                : `You're invited to the video meeting "${cfg.title}"${whenTextEn()}${cfg.hostName ? `, hosted by ${cfg.hostName}` : ''}.`,
            '',
            'To join, open this link:',
            cfg.url,
        ];
        if (cfg.icsUrl && startDate()) lines.push('', `Add it to your calendar: ${cfg.icsUrl}`);
        lines.push('', 'Nothing to install: the link opens in your browser (Chrome, Safari, Edge or Firefox), on a computer, tablet or phone. Please allow access to your microphone and camera.');
        if (me) lines.push('', 'See you soon,', me);
        return lines.join('\n');
    }

    function refreshGoogle() {
        const link = $('[data-invite-google]');
        if (!link) return;
        const url = googleUrl();
        link.hidden = !url;
        if (url) link.href = url;
    }

    $$('[data-invite-lang]').forEach((input) => {
        input.checked = input.value === orga.inviteLang;
        input.addEventListener('change', () => {
            if (!input.checked) return;
            orga.inviteLang = input.value === 'en' ? 'en' : 'fr';
            // Régénère le texte dans la langue choisie (comme « Texte d'origine »).
            $('[data-invite-reset]')?.click();
            refreshGoogle();
        });
    });
    $('[data-invite-open]')?.addEventListener('click', refreshGoogle);
    refreshGoogle();

    /* ---------- Branchements ---------- */

    $$('[data-lock-toggle]').forEach((b) => b.addEventListener('click', toggleLock));
    $$('[data-mute-all]').forEach((b) => b.addEventListener('click', muteAll));
    $$('[data-star]').forEach((r) => r.addEventListener('change', paintStars));
    $('[data-feedback-form]')?.addEventListener('submit', sendFeedback);
    showLock(orga.locked);
    orga.lockKnown = false;

    window.ZukoOrga = {
        sync(data) { if (typeof data.locked === 'boolean') showLock(data.locked); },
        end,
        summary,
        inviteMessage,
        inviteExtra,
    };
})();
