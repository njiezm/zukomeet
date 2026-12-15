# Contrat ZUKO ↔ ZUKO Meet (v3)

Source unique des échanges entre ZUKO (`njiezm-brand-center`) et ZUKO Meet (`zukomeet`). Les deux côtés
l'implémentent à l'identique ; les tests de chaque côté simulent l'autre (`Http::fake`) avec exactement ces formes.

Secrets existants, inchangés : `ZUKOMEET_API_TOKEN` (jeton Bearer, **dans les deux sens**) et `ZUKOMEET_SHARED_KEY`
(liens de connexion unique, but `sso`). Aucun nouveau secret.

## 1. ZUKO → Meet : salles (`POST /api/v1/rooms`, existant, étendu)

Champs existants : `title`, `host_zuko_user_id`, `host_name`, `lobby`, `starts_at`, `external_ref`.
Champs ajoutés, tous facultatifs :

| Champ | Type | Rôle |
|---|---|---|
| `cohost_zuko_user_ids` | int[] (≤ 20) | Membres de l'équipe ZUKO qui entrent en co-organisateurs (droits d'organisateur, pas de salle d'attente) quand ils arrivent par connexion unique |
| `slug` | `[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])` | Salle personnelle permanente : servie aussi à `/p/{slug}` ; l'`url` renvoyée est alors `https://meet.zuko.fr/p/{slug}`. Unique : 409 `{"message": "…", "error": "slug_taken"}` si un autre organisateur l'a. Mots réservés refusés (422) : `api`, `p`, `test`, `connexion`, `deconnexion`, `reunions`, `rejoindre`, `hors-ligne`, `sante`, `admin` |
| `kind` | `appointment` \| `event` \| `personal` \| `instant` | Pour l'affichage et les évènements |
| `actions` | `[{label: string ≤ 40, url: https, icon?: string, push?: bool}]` (≤ 6) | Liens montrés à l'organisateur dans le menu de la salle et sur l'écran de fin ; `push: true` = l'organisateur peut l'afficher en grand chez les invités (ex. « Signer le devis ») |
| `events_url` | https | Où envoyer les évènements de cette salle (par défaut `ZUKO_URL` + `/api/zukomeet/v1/events`) |

Réponse inchangée + `slug`, `kind`, `cohost_zuko_user_ids`.

`external_ref` : `zuko-rdv-{id}` (rendez-vous), `zuko-event-{id}` (événement d'agenda), `zuko-project-{id}` (projet),
`zuko-user-{id}-perso` (salle personnelle). Une même référence renvoie toujours la même salle (mise à jour des champs).

## 2. Meet → ZUKO : évènements (`POST {events_url}`)

En-têtes : `Authorization: Bearer ZUKOMEET_API_TOKEN`, `Content-Type: application/json`,
`X-ZukoMeet-Event-Id: <uuid>` (idempotence : ZUKO ignore un identifiant déjà reçu).
Envoi pendant la requête qui le déclenche, délai 3 s ; en cas d'échec, mis en file (table) et renvoyé par
`schedule:run` (toutes les minutes, 10 essais, délai croissant). Seules les salles avec un `external_ref` commençant
par `zuko-` envoient des évènements.

```json
{
  "id": "uuid",
  "event": "participant.waiting",
  "at": "2027-01-12T15:02:11-04:00",
  "room": {"code": "abc-defg-hij", "external_ref": "zuko-rdv-42", "kind": "appointment", "host_zuko_user_id": 7},
  "participant": {"id": 123, "name": "Client Visio", "role": "guest", "zuko_user_id": null},
  "data": {}
}
```

`participant.role` : `host` | `cohost` | `guest`.

| `event` | Quand | `data` |
|---|---|---|
| `participant.waiting` | Un invité arrive en salle d'attente | `{}` |
| `participant.joined` | Quelqu'un entre (admis ou salle sans attente) | `{}` |
| `participant.left` | Il quitte, ou sa présence expire | `{"seconds": 1820}` (temps passé dans la réunion) |
| `room.ended` | Plus personne depuis 2 min (détecté au départ du dernier, ou par `schedule:run`) | `{"started_at": iso, "ended_at": iso, "duration_seconds": int, "participants": [{"name", "role", "zuko_user_id", "seconds"}], "guests_joined": int}` |
| `notes.saved` | L'organisateur enregistre ses notes (aussi envoyé à la fin si modifiées) | `{"notes": "texte brut ≤ 20 000", "author": "Léa Martin"}` |
| `transcript.saved` | Fin d'une réunion où les sous-titres ont été activés et où au moins une personne a accepté d'être transcrite | Voir section 7 (v3) |

Réponse attendue de ZUKO : `200 {"ok": true}` (ou `{"ok": true, "duplicate": true}`). Toute autre réponse = nouvel essai.

## 3. Meet : santé (`GET /api/v1/health`, jeton Bearer)

```json
{"ok": true, "app": "zukomeet", "version": "<git court ou date>", "time": iso,
 "db": true, "scheduler_last_run_at": iso|null, "backup_last_at": iso|null, "backup_age_hours": float|null,
 "turn": "metered"|"static"|"none", "outbox_pending": int, "rooms_active": int}
```

`ok` vaut false si la base ne répond pas, si le planificateur n'a pas tourné depuis 10 min, ou si la dernière
sauvegarde a plus de 36 h. ZUKO l'interroge comme il surveille ZukoMail (alerte e-mail après 3 échecs).

## 4. ZUKO → Meet : connexion unique (existant)

`GET /connexion/zuko?uid&name&email&room&expires&nonce&signature`, `room` = code **ou** `p/{slug}`.

## 5. ZukoMail → ZUKO : lien de visio (nouveau, API ZukoMail existante de ZUKO, jeton `ZUKO_API_TOKEN`)

`POST /api/zukomail/v1/users/{zukoUser}/visio` `{"mode": "personal"|"instant", "title"?: string}` →
`200 {"url": "https://meet.zuko.fr/…", "kind": "personal"|"instant"}` ; `409 {"error": "meet_disabled"}` si ZUKO Meet
n'est pas configuré ; `404` utilisateur inconnu.

## 6. ZUKO → ZukoMail : non lus (nouveau, API interne de ZukoMail, jeton `ZUKOMAIL_API_TOKEN`)

`GET /api/v1/mailboxes/{id}/summary?zuko_user_id=` → `200 {"unread": int, "recent": [{"from": "Nom <a@b>",
"subject": "…", "at": iso, "url": "https://mail.zuko.fr/…"}]}` (≤ 5 messages non lus les plus récents de la boîte
de réception ; jamais le corps du message). 404 si la boîte n'appartient pas à cet utilisateur.

## 7. v3 : compte rendu (`transcript.saved`)

L'organisateur (ou un co-organisateur) active « Sous-titres et compte rendu » dans « Réglages ». Chaque personne
présente doit alors accepter ou refuser **pour elle-même** ; sans accord, sa voix n'est jamais transcrite. La
reconnaissance vocale est faite par le navigateur de chacun (Web Speech API, en français ; Chrome et Edge l'envoient à
un service de Google), seulement pour son propre micro et seulement quand il est ouvert. Meet ne fait aucun résumé :
**c'est ZUKO qui fait le résumé** à partir de ce texte.

```json
"data": {
  "language": "fr",
  "source": "browser",
  "segments": [
    {"at": "2027-01-12T19:03:41+00:00", "speaker": "Léa Martin", "role": "host", "zuko_user_id": 7, "text": "Bonjour, merci d'être là."},
    {"at": "2027-01-12T19:03:47+00:00", "speaker": "Client Visio", "role": "guest", "zuko_user_id": null, "text": "Très bien, je vous écoute."}
  ],
  "truncated": false,
  "consented": [{"name": "Léa Martin", "role": "host", "zuko_user_id": 7}, {"name": "Client Visio", "role": "guest", "zuko_user_id": null}],
  "declined": 0
}
```

- Compatible v2 : `language` et `segments[].at|speaker|role|text` gardent leur forme ; les autres champs sont ajoutés.
- `segments` : phrases finales dans l'ordre où le serveur les a reçues ; `at` en UTC ; une phrase ≤ 500 caractères ;
  total (textes + noms) ≤ 200 000 caractères, au-delà la suite est coupée et `truncated` vaut `true`.
- `consented` : personnes qui ont accepté (une fois par personne, comme dans `room.ended`) ; `declined` : nombre de
  refus. Une personne qui n'a pas répondu ne compte ni dans l'un ni dans l'autre.
- `participant` vaut `null` pour cet évènement.
- Envoi : à la fin de la réunion (mêmes déclencheurs que `room.ended`, juste après lui). Couper les sous-titres
  pendant la réunion remet les accords à zéro ; les phrases déjà reçues restent dans le compte rendu.
- Conservation côté Meet : les phrases sont gardées en base le temps de la réunion, puis effacées dès l'envoi. La
  copie dans la file d'envoi est vidée (`segments: []`, `consented: []`, `redacted: true`) dès que ZUKO a répondu
  `200`, et au plus tard après 7 jours (`zukomeet:transcriptions`, chaque heure) même si ZUKO n'a jamais répondu.
- Salles qui ne sont pas liées à ZUKO : les sous-titres s'affichent, mais rien n'est gardé ni envoyé.

## 8. v3 : ZUKO → Meet : lien proposé pendant la réunion (`POST /api/v1/rooms/{external_ref}/actions`, jeton Bearer)

Pour afficher « Signer le devis » chez le client **pendant** l'appel, sans attendre l'organisateur.

```json
{"label": "Signer le devis D00012", "url": "https://zuko.fr/devis/12/signer", "icon": "file-signature", "push": true}
```

Même forme qu'une action v2 (`label` ≤ 40 caractères, `icon` facultatif `[a-z0-9-]`, `push` facultatif, **vrai par
défaut**). `url` : https seulement, sur l'hôte exact de `ZUKO_URL` (même port, sans identifiants dans l'adresse ;
majuscules ignorées) ; tout autre domaine, sous-domaine compris, est refusé.

| Réponse | Quand |
|---|---|
| `200 {"ok": true, "action": {label, url, icon, push}, "pushed": bool, "present": int, "guests": int}` | Lien enregistré. `pushed: true` = envoyé aux invités présents ; `present` = personnes dans la réunion (organisateurs compris), `guests` = invités parmi elles |
| `404 {"message": "…", "error": "room_not_found"}` | Aucune salle avec cet `external_ref` |
| `409 {"message": "…", "error": "no_guest", "present": int, "guests": 0}` | `push: true` mais aucun invité dans la réunion (salle vide, pas commencée, ou seulement l'équipe). **Rien n'est changé** ; ZUKO peut réessayer plus tard |
| `422 {"message": "…", "errors": {…}}` | Libellé vide ou trop long, `url` en http, hors du domaine de ZUKO, icône invalide |
| `401` / `429` | Jeton absent ou faux / plus de 20 appels par minute pour la même salle |

Effets :

- Le lien rejoint les `actions` de la salle (même `url` : remplacé et placé en dernier ; au plus 6, les plus anciens
  partent). Il apparaît tout de suite dans le menu « Dans ZUKO » de l'organisateur et sur son écran de fin
  (« Et maintenant ? »). Un `POST /api/v1/rooms` ultérieur avec `actions` remplace toute la liste, comme en v2.
- `push: true` : chaque invité **présent dans la réunion** (pas en salle d'attente, pas ceux qui arrivent après) le
  voit au prochain échange de son navigateur (1 à 3 secondes ; mesuré 0,8 s en local) : fenêtre « L'organisateur vous
  propose : Signer le devis D00012 » avec « Ouvrir » (nouvel onglet) et « Plus tard », puis un bandeau qui reste en haut
  de la réunion. L'organisateur et les co-organisateurs présents voient un bandeau « Envoyé par ZUKO à l'invité : … ».
  L'organisateur peut le remontrer avec « Montrer aux invités ».
- `push: false` : seulement ajouté au menu des organisateurs (message « Nouveau lien de ZUKO dans le menu ») ; jamais
  envoyé aux navigateurs des invités. Accepté même salle vide (`200`, `pushed: false`).

## Précisions côté Meet

Choix faits par ZUKO Meet là où le contrat laisse une marge. Ils ne changent aucune forme d'échange ci-dessus.

1. **Salle personnelle** (`slug` présent ou `kind: personal`) : la salle d'attente est **toujours** active pour les
   invités, quel que soit `lobby` (la réponse renvoie `"lobby": true`). L'organisateur ne peut pas la couper (interrupteur
   remplacé par une explication). L'organisateur et les co-organisateurs entrent sans attendre.
2. **`slug` déjà pris par le même organisateur** sur une autre salle : l'adresse passe à la salle de la requête (l'autre
   la perd). `409 slug_taken` seulement si un autre organisateur l'a. Sans `external_ref`, une requête avec le slug d'une
   salle du même organisateur met à jour cette salle.
3. **Mise à jour par `external_ref`** : les champs v2 (`cohost_zuko_user_ids`, `slug`, `kind`, `actions`,
   `events_url`) ne changent que s'ils sont envoyés ; les champs v1 gardent leur comportement (absent = vide, `lobby`
   absent = `true`).
4. **Santé** : toujours HTTP 200 quand l'application répond ; l'état est dans `ok`. `ok` est aussi `false` tant que le
   planificateur n'a jamais tourné ou qu'aucune sauvegarde n'existe (`null`). `time` et les dates sont en UTC.
5. **`participant.id`** : identifiant interne (entier) de ce passage dans la salle ; une page rechargée donne un
   nouveau participant (nouvel `id`).
6. **`participant.left`** : aussi pour un invité refusé, retiré, ou qui quitte la salle d'attente (`seconds: 0` s'il
   n'est jamais entré). Présence expirée = **2 minutes** sans nouvelles (même seuil que la fin de réunion). Une personne
   donnée pour partie qui revient produit un nouveau `participant.joined` (ou `participant.waiting`).
7. **`room.ended`** : envoyé tout de suite quand le dernier présent clique « Quitter », ou quand l'organisateur (ou un
   co-organisateur) utilise « Terminer pour tous » ; sinon par le planificateur, 2 minutes après le dernier signe de vie
   (onglet fermé, page rechargée : laisse le temps de revenir). `ended_at` = dernier signe de vie. Dans `participants`,
   une personne revenue plusieurs fois compte une fois (même `zuko_user_id`, ou même rôle et même nom), avec son temps
   total ; les personnes jamais entrées n'y sont pas. `guests_joined` = nombre de ces lignes avec le rôle `guest`. La
   salle reste réutilisable : une nouvelle arrivée commence une nouvelle réunion.
8. **`notes.saved`** : une note par salle, partagée entre l'organisateur et les co-organisateurs (`author` = dernière
   personne qui l'a modifiée). L'enregistrement automatique n'envoie rien ; l'envoi a lieu à la fermeture du panneau
   « Notes », au départ de l'organisateur, et après `room.ended` si les notes ont changé depuis le dernier envoi. Jamais
   de notes vides, jamais deux fois le même texte.
9. **Nouveaux essais** : 1, 2, 5, 10, 20, 30, 60, 120 et 240 minutes après chaque échec ; après 10 essais, l'évènement
   est abandonné (journalisé) et ne compte plus dans `outbox_pending`. Même `id` et même `X-ZukoMeet-Event-Id` à chaque
   essai.
10. **`actions` avec `push: true`** : l'organisateur choisit « Montrer aux invités » (ou ZUKO l'envoie lui-même,
    section 8) ; le lien s'affiche chez les personnes présentes à ce moment (pas chez celles qui arrivent après). Les
    autres liens ne sont jamais envoyés aux navigateurs des invités. `icon` : nom d'icône Font Awesome (« solid ») sans
    préfixe, ex. `file-invoice`.
11. **`transcript.saved`** : envoyé une fois, juste après `room.ended`, seulement si au moins une phrase a été
    transcrite ; format et règles en section 7.
